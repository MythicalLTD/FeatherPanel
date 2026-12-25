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
use App\Cli\Tui\Section;
use App\Cli\Services\Inventory;
use App\Cli\Services\PanelHealth;

class OverviewSection extends Section
{
    public function id(): string
    {
        return 'overview';
    }

    public function title(): string
    {
        return 'Overview';
    }

    public function columns(): array
    {
        return ['Item' => 20, 'Value' => 0];
    }

    public function load(int $page, int $limit, string $search): array
    {
        $totals = Inventory::totals();
        $rows = [
            self::item('Users', (string) $totals['users'], 'users', 'text'),
            self::item('Banned users', (string) $totals['banned'], 'users', $totals['banned'] > 0 ? 'warning' : 'text'),
            self::item('Servers', (string) $totals['servers'], 'servers', 'text'),
            self::item('Suspended servers', (string) $totals['suspended'], 'servers', $totals['suspended'] > 0 ? 'warning' : 'text'),
            self::item('VDS', (string) $totals['vds'], 'vds', 'text'),
            self::item('Webspaces', (string) $totals['webspaces'], 'webspaces', 'text'),
            self::item('Nodes', "{$totals['game_nodes']} game, {$totals['vds_nodes']} VDS, {$totals['web_nodes']} web", 'nodes', 'text'),
            self::item('Roles', (string) $totals['roles'], 'roles', 'text'),
            self::item('Panel version', APP_VERSION . ' (' . APP_UPSTREAM . ')', '', 'text'),
            self::item('PHP version', PHP_VERSION, '', 'text'),
            self::item('Database', (string) \App\App::env('DATABASE_DATABASE', ''), '', 'text'),
        ];
        foreach (PanelHealth::checks() as $check) {
            $tone = ['ok' => 'success', 'warn' => 'warning'][$check['status']] ?? 'danger';
            $rows[] = self::item(ucfirst($check['check']) . ' health', $check['status'] . ': ' . $check['message'], '', $tone);
        }

        return ['rows' => array_slice($rows, ($page - 1) * $limit, $limit), 'total' => count($rows)];
    }

    public function cells(array $row): array
    {
        return [$row['label'], [$row['value'], $row['tone']]];
    }

    public function open(Tui $tui, array $row): void
    {
        if ($row['section'] !== '') {
            $tui->select($row['section']);
        }
    }

    public function isSearchable(): bool
    {
        return false;
    }

    /**
     * @param string $section section that Enter opens, or ''
     *
     * @return array<string, mixed>
     */
    private static function item(string $label, string $value, string $section, string $tone): array
    {
        return ['label' => $label, 'value' => $value, 'section' => $section, 'tone' => $tone];
    }
}
