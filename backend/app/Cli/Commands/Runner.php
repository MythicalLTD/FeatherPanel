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
use App\Cli\Support\Subcommands;
use App\Cli\Services\PanelHealth;
use App\Cli\Support\CliException;

class Runner extends App implements CommandBuilder
{
    public static function execute(array $args): void
    {
        Subcommands::run(null, $args, self::getSubCommands(), ['status' => self::status(...)], default: 'status');
    }

    public static function getDescription(): string
    {
        return 'Check that the async runner is listening for mail and VDS tasks';
    }

    public static function getSubCommands(): array
    {
        return [
            'status' => 'Show who listens on the task channels, exit code 1 if nobody does',
        ];
    }

    private static function status(): void
    {
        $listeners = PanelHealth::runnerListeners() ?? throw new CliException('Redis is not connected');
        Output::table(['channel', 'listeners'], array_map(null, array_keys($listeners), array_values($listeners)));
        if (in_array(0, $listeners, true)) {
            throw new CliException('The async runner is not running or cannot reach Redis');
        }
    }
}
