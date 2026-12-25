<?php

/*
 * This file is part of FeatherPanel.
 *
 * Copyright (C) 2025 MythicalSystems Studios
 * Copyright (C) 2025 FeatherPanel Contributors
 * Copyright (C) 2025 Cassian Gherman (aka NaysKutzu)
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published
 * by the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * See the LICENSE file or <https://www.gnu.org/licenses/>.
 */

namespace App\Cli\Tui\Sections;

use App\Cli\Tui\Tui;
use App\Cli\Tui\Action;
use App\Cli\Tui\Section;
use App\Cli\Tui\Modals\Field;
use App\Cli\Services\NodeFleet;
use App\Cli\Tui\Modals\LogModal;
use App\Cli\Tui\Modals\FormModal;
use App\Cli\Tui\Modals\InfoModal;

class NodesSection extends Section
{
    /** @var array<string, string> node id => status of the last test in this session */
    private array $tested = [];

    public function id(): string
    {
        return 'nodes';
    }

    public function title(): string
    {
        return 'Nodes';
    }

    public function columns(): array
    {
        return ['ID' => 9, 'Name' => 16, 'Address' => 0, 'Load' => 5, 'Health' => 12, 'Maint.' => 6];
    }

    public function load(int $page, int $limit, string $search): array
    {
        $nodes = NodeFleet::all(null, $search);

        return [
            'rows' => array_map(NodeFleet::describe(...), array_slice($nodes, ($page - 1) * $limit, $limit)),
            'total' => count($nodes),
        ];
    }

    public function cells(array $row): array
    {
        $health = $this->tested[$row['id']] ?? 'not tested';

        return [
            $row['id'],
            $row['name'],
            $row['address'],
            (string) $row['workloads'],
            [$health, match ($health) {
                'healthy', 'online' => 'success',
                'degraded' => 'warning',
                'not tested' => 'muted',
                default => 'danger',
            }],
            $row['maintenance'] === true ? ['on', 'warning'] : ['-', 'muted'],
        ];
    }

    public function open(Tui $tui, array $row): void
    {
        $tui->open(new InfoModal((string) $row['name'], $row));
    }

    public function actions(?array $row): array
    {
        if ($row === null) {
            return [];
        }
        $actions = [
            new Action('h', 'test', $this->test(...)),
            new Action('a', 'test all', $this->testAll(...)),
            new Action('l', 'logs', self::logs(...)),
        ];
        if ($row['maintenance'] !== null) {
            $on = !$row['maintenance'];
            $actions[] = new Action('m', 'maintenance ' . ($on ? 'on' : 'off'), static function (Tui $tui, array $row) use ($on): void {
                $tui->attempt(static function () use ($row, $on): string {
                    NodeFleet::setMaintenance(NodeFleet::find((string) $row['id']), $on);

                    return 'Maintenance mode is ' . ($on ? 'on' : 'off') . " for {$row['name']}";
                });
            });
        }

        return $actions;
    }

    /** @param array<string, mixed> $row */
    private function test(Tui $tui, array $row): void
    {
        $report = NodeFleet::health(NodeFleet::find((string) $row['id']));
        $this->tested[$report['id']] = $report['status'];
        $values = array_diff_key($report, ['checks' => true, 'id' => true, 'name' => true]);
        foreach ($report['checks'] as $check) {
            $values[$check['name']] = $check['status'] . ($check['message'] === null ? '' : ': ' . $check['message']);
        }
        $tui->open(new InfoModal('Test of ' . $row['name'], $values));
    }

    private function testAll(Tui $tui): void
    {
        $down = 0;
        foreach (NodeFleet::all() as $node) {
            $report = NodeFleet::health($node);
            $this->tested[$report['id']] = $report['status'];
            $down += in_array($report['status'], NodeFleet::DOWN, true) ? 1 : 0;
        }
        $tui->notify($down === 0 ? 'Every node answers' : "$down node(s) down, press h on one for details", $down > 0);
    }

    /** @param array<string, mixed> $row */
    private static function logs(Tui $tui, array $row): void
    {
        $node = NodeFleet::find((string) $row['id']);
        $files = NodeFleet::logFiles($node);
        if (count($files) <= 1) {
            $tui->open(new LogModal((string) $row['name'], NodeFleet::logs($node, $files[0] ?? null, 200)));

            return;
        }
        $tui->open(new FormModal('Logs of ' . $row['name'], [
            Field::choice('file', 'File', array_combine($files, $files), $files[0]),
        ], static function (array $values) use ($tui, $node, $row): string {
            $tui->open(new LogModal($row['name'] . ' · ' . $values['file'], NodeFleet::logs($node, $values['file'], 200)));

            return '';
        }));
    }
}
