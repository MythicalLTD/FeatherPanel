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
use App\Chat\WebPlate;
use App\Cli\CommandBuilder;
use App\Cli\Support\Output;
use App\Cli\Support\Subcommands;

class SeedWebPlates extends App implements CommandBuilder
{
    public static function execute(array $args): void
    {
        Subcommands::run(null, ['seedWebPlates', 'run', ...array_slice($args, 1)], ['run' => self::getDescription()], [
            'run' => static function (): void {
                $result = WebPlate::seedSystemDefaults();
                Output::success("{$result['created']} created, {$result['updated']} updated, {$result['skipped']} skipped");
            },
        ]);
    }

    public static function getDescription(): string
    {
        return 'Create or refresh the bundled WebPlate templates (static, PHP, Node, Python). Change the author of a template to keep your own version';
    }

    public static function getSubCommands(): array
    {
        return [];
    }
}
