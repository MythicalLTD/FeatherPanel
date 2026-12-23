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
use App\Cli\Support\Prompt;
use App\Cli\Support\Arguments;
use App\Cli\Support\Subcommands;
use App\Cli\Support\CliException;
use App\Cli\Services\SettingManager;

class Settings extends App implements CommandBuilder
{
    public static function execute(array $args): void
    {
        Subcommands::run('settings', $args, self::getSubCommands(), [
            'list' => self::list(...),
            'get' => self::get(...),
            'set' => self::set(...),
        ], ['search', 'file'], ['json']);
    }

    public static function getDescription(): string
    {
        return 'Change panel settings: full-screen UI, or subcommands for scripts';
    }

    public static function getSubCommands(): array
    {
        return [
            'list' => 'List settings, secrets masked [--search=text] [--json]',
            'get' => 'Show one setting: settings get <key> [--json]',
            'set' => 'Change a setting: settings set <key> <value>, or --file=path for long values. Secrets are asked for when the value is left out',
        ];
    }

    private static function list(Arguments $args): void
    {
        $rows = SettingManager::all($args->get('search') ?? '');
        if ($args->has('json')) {
            Output::json($rows);

            return;
        }
        if ($rows === []) {
            Output::line('No settings found.');

            return;
        }
        Output::table(['key', 'category', 'value'], array_map(
            static fn (array $row): array => [$row['key'], $row['category'], $row['value']],
            $rows
        ));
    }

    private static function get(Arguments $args): void
    {
        $setting = SettingManager::get($args->requirePositional(0, 'key'));
        $args->has('json') ? Output::json($setting) : Output::line(Output::clean($setting['value']));
    }

    private static function set(Arguments $args): void
    {
        $setting = SettingManager::get($args->requirePositional(0, 'key'));
        $file = $args->get('file');
        if ($file !== null) {
            $value = is_file($file) ? file_get_contents($file) : false;
            if ($value === false) {
                throw new CliException("Cannot read $file");
            }
        } elseif ($args->positional(1) !== null) {
            $value = $args->rest(1);
        } elseif ($setting['sensitive']) {
            $value = Prompt::secret($setting['key'], 'the value or --file');
        } else {
            throw new CliException('Missing <value>');
        }
        SettingManager::set($setting['key'], $value);
        Output::success("Saved {$setting['key']}");
    }
}
