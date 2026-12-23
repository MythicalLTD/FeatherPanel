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
use App\Cli\Services\PanelHealth;

class Health extends App implements CommandBuilder
{
    public static function execute(array $args): void
    {
        Subcommands::run(null, ['health', 'check', ...array_slice($args, 1)], ['check' => self::getDescription()], [
            'check' => self::check(...),
        ], [], ['json', 'no-nodes']);
    }

    public static function getDescription(): string
    {
        return 'Test the panel and every node: database, Redis, cron jobs, mail queue, disk, runner [--no-nodes] [--json], exit code 1 if something is down';
    }

    public static function getSubCommands(): array
    {
        return [];
    }

    private static function check(Arguments $args): void
    {
        $rows = PanelHealth::checks();
        foreach ($args->has('no-nodes') ? [] : NodeFleet::all() as $node) {
            $report = NodeFleet::health($node);
            $rows[] = [
                'check' => $report['id'] . ' ' . $report['name'],
                'status' => $report['status'],
                'message' => $report['error'] ?? '',
            ];
        }
        $down = array_intersect(array_column($rows, 'status'), ['down', ...NodeFleet::DOWN]);
        if ($args->has('json')) {
            Output::json(['ok' => $down === [], 'checks' => $rows]);
        } else {
            Output::table(['check', 'status', 'message'], array_map(array_values(...), $rows));
        }
        if ($down !== []) {
            exit(1);
        }
    }
}
