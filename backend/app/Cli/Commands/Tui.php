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
use App\Cli\Support\Subcommands;

class Tui extends App implements CommandBuilder
{
    public static function execute(array $args): void
    {
        Subcommands::run('overview', array_slice($args, 0, 1), self::getSubCommands(), []);
    }

    public static function getDescription(): string
    {
        return 'Full-screen UI for users, servers, VDS, webspaces, nodes, roles and settings';
    }

    public static function getSubCommands(): array
    {
        return [];
    }
}
