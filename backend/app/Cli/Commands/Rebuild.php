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
use App\Chat\Database;
use App\Cli\CommandBuilder;
use App\Cli\Support\Output;
use App\Cli\Support\Prompt;
use App\Cli\Support\Subcommands;
use App\Cli\Support\CliException;

class Rebuild extends App implements CommandBuilder
{
    public static function execute(array $args): void
    {
        Subcommands::run(null, ['rebuild', 'run', ...array_slice($args, 1)], ['run' => self::getDescription()], ['run' => self::rebuild(...)]);
    }

    public static function getDescription(): string
    {
        return 'Delete ALL data by dropping every table, then run migrate to start over. Asks for the database name first';
    }

    public static function getSubCommands(): array
    {
        return [];
    }

    private static function rebuild(): void
    {
        $name = (string) \App\App::env('DATABASE_DATABASE', '');
        Output::warning("This permanently deletes every table in the database \"$name\".");
        // On purpose without a --yes option: nothing should wipe a panel unattended.
        if (Prompt::ask('Type the database name to continue', 'the answer in a terminal, there is no option for it') !== $name) {
            throw new CliException('Cancelled, nothing was changed');
        }

        $pdo = Database::getPdoConnection();
        $pdo->exec('SET foreign_key_checks = 0');
        $tables = $pdo->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN);
        foreach ($tables as $table) {
            $pdo->exec('DROP TABLE `' . str_replace('`', '``', (string) $table) . '`');
        }
        $pdo->exec('SET foreign_key_checks = 1');
        Output::success('Dropped ' . count($tables) . ' tables. Run "migrate" to create an empty panel');
    }
}
