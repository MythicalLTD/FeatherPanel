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
use App\Cli\Services\Inventory;
use App\Cli\Support\Subcommands;

class Info extends App implements CommandBuilder
{
    public static function execute(array $args): void
    {
        Subcommands::run(null, ['info', 'show', ...array_slice($args, 1)], ['show' => self::getDescription()], [
            'show' => self::show(...),
        ], [], ['json']);
    }

    public static function getDescription(): string
    {
        return 'Show versions, connections and totals [--json]';
    }

    public static function getSubCommands(): array
    {
        return [];
    }

    private static function show(Arguments $args): void
    {
        $app = \App\App::getInstance(true);
        $info = [
            'panel' => APP_VERSION . ' (' . APP_UPSTREAM . ')',
            'php' => PHP_VERSION,
            'database' => (string) \App\App::env('DATABASE_DATABASE', ''),
            'database_version' => (string) $app->getDatabase()->getPdo()->query('SELECT VERSION()')->fetchColumn(),
            'redis' => $app->isRedisEnabled() ? 'connected' : 'not connected',
            'disk_free_gb' => (int) floor((float) disk_free_space(APP_STORAGE_DIR) / 1024 ** 3),
        ] + Inventory::totals();

        $args->has('json') ? Output::json($info) : Output::details($info);
    }
}
