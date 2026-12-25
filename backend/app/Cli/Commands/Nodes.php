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

namespace App\Cli\Commands;

use App\Cli\App;
use App\Cli\CommandBuilder;
use App\Cli\Support\Output;
use App\Cli\Support\Arguments;
use App\Cli\Services\NodeFleet;
use App\Cli\Support\Subcommands;
use App\Cli\Support\CliException;

class Nodes extends App implements CommandBuilder
{
    private const COLUMNS = ['id', 'name', 'location', 'address', 'software', 'workloads', 'maintenance'];

    public static function execute(array $args): void
    {
        Subcommands::run('nodes', $args, self::getSubCommands(), [
            'list' => self::list(...),
            'show' => self::show(...),
            'health' => self::health(...),
            'logs' => self::logs(...),
            'maintenance' => self::maintenance(...),
        ], ['search', 'type', 'file', 'lines'], ['json']);
    }

    public static function getDescription(): string
    {
        return 'Manage game, VDS and web hosting nodes: full-screen UI, or subcommands for scripts';
    }

    public static function getSubCommands(): array
    {
        return [
            'list' => 'List nodes of every type [--type=game|vds|web] [--search=text] [--json]',
            'show' => 'Show one node: nodes show <node> [--json]. A node is a name or an id such as game:1, vds:1 or web:1',
            'health' => 'Test nodes, exit code 1 if one is down: nodes health [node] [--type=game|vds|web] [--json]',
            'logs' => 'Read the log of a node: nodes logs <node> [--file=name] [--lines=100]',
            'maintenance' => 'Turn maintenance mode on or off (game and web nodes): nodes maintenance <node> <on|off>',
        ];
    }

    private static function list(Arguments $args): void
    {
        $rows = array_map(NodeFleet::describe(...), NodeFleet::all($args->get('type'), $args->get('search') ?? ''));
        if ($args->has('json')) {
            Output::json($rows);
        } elseif ($rows === []) {
            Output::line('No nodes found.');
        } else {
            Output::table(self::COLUMNS, array_map(
                static fn (array $row): array => array_map(static fn (string $column): mixed => $row[$column], self::COLUMNS),
                $rows
            ));
        }
    }

    private static function show(Arguments $args): void
    {
        $node = NodeFleet::describe(NodeFleet::find($args->requirePositional(0, 'node')));
        $args->has('json') ? Output::json($node) : Output::details($node);
    }

    private static function health(Arguments $args): void
    {
        $single = $args->positional(0) !== null;
        $reports = array_map(
            NodeFleet::health(...),
            $single ? [NodeFleet::find($args->requirePositional(0, 'node'))] : NodeFleet::all($args->get('type'))
        );
        if ($args->has('json')) {
            Output::json($single ? $reports[0] : $reports);
        } elseif ($reports === []) {
            Output::line('No nodes found.');
        } elseif ($single) {
            Output::details(array_diff_key($reports[0], ['checks' => true]));
            if ($reports[0]['checks'] !== []) {
                Output::line();
                Output::table(['check', 'status', 'message'], array_map(array_values(...), $reports[0]['checks']));
            }
        } else {
            Output::table(['id', 'name', 'status', 'version', 'ms', 'details'], array_map(static fn (array $report): array => [
                $report['id'], $report['name'], $report['status'], $report['version'], $report['latency_ms'], self::summary($report),
            ], $reports));
        }
        if (array_intersect(array_column($reports, 'status'), NodeFleet::DOWN) !== []) {
            exit(1);
        }
    }

    /** @param array{error: string|null, checks: list<array{name: string, status: string, message: string|null}>} $report */
    private static function summary(array $report): string
    {
        $failing = array_column(array_filter($report['checks'], static fn (array $check): bool => $check['status'] !== 'ok'), 'name');

        return $report['error'] ?? ($failing === [] ? '' : 'Failing: ' . implode(', ', $failing));
    }

    private static function logs(Arguments $args): void
    {
        $node = NodeFleet::find($args->requirePositional(0, 'node'));
        $lines = $args->int('lines', 100, 1, 500);
        $files = NodeFleet::logFiles($node);
        $file = $args->get('file') ?? (count($files) === 1 ? $files[0] : null);
        if ($file !== null && !in_array($file, $files, true)) {
            throw new CliException("No log file \"$file\" on this node" . ($files === [] ? '' : '. Available: ' . implode(', ', $files)));
        }
        if ($file === null && $files !== []) {
            Output::line('Choose one with --file:');
            Output::log($files);

            return;
        }
        Output::log(NodeFleet::logs($node, $file, $lines));
    }

    private static function maintenance(Arguments $args): void
    {
        $node = NodeFleet::find($args->requirePositional(0, 'node'));
        $state = $args->requirePositional(1, 'on|off');
        if (!in_array($state, ['on', 'off'], true)) {
            throw new CliException('Use "on" or "off"');
        }
        NodeFleet::setMaintenance($node, $state === 'on');
        Output::success("Maintenance mode is $state for {$node['node']['name']}");
    }
}
