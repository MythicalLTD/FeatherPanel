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
use App\Plugins\PluginHealth;
use App\Plugins\PluginHelper;
use App\Cli\Support\Arguments;
use App\Cli\Support\Subcommands;
use App\Plugins\PluginIsolation;
use App\Cli\Support\CliException;

class Plugins extends App implements CommandBuilder
{
    public static function execute(array $args): void
    {
        Subcommands::run(null, ['plugins', ...self::tokens($args), ...self::options($args)], self::getSubCommands(), [
            'list' => self::list(...),
            'safe-mode' => self::safeMode(...),
            'safemode' => self::safeMode(...),
        ], [], ['json'], needsPanel: false);
    }

    public static function getDescription(): string
    {
        return 'List plugins, or start the panel without them when one is broken';
    }

    public static function getSubCommands(): array
    {
        return [
            'list' => 'List installed plugins and their last problem [--json]',
            'safe-mode' => 'Skip all plugins so a broken one can be fixed: plugins safe-mode [on|off], without a value it shows the state',
        ];
    }

    /**
     * @param array<int, mixed> $args
     *
     * @return list<string>
     */
    private static function tokens(array $args): array
    {
        $out = [];
        foreach ($args as $arg) {
            if (!is_string($arg) || $arg === '' || str_starts_with($arg, '--')) {
                continue;
            }
            if (strtolower($arg) === 'plugins') {
                continue;
            }
            if (str_starts_with(strtolower($arg), 'plugins:')) {
                $arg = substr($arg, strlen('plugins:'));
            }
            $out[] = $arg;
        }

        return array_values($out);
    }

    /**
     * @param array<int, mixed> $args
     *
     * @return list<string>
     */
    private static function options(array $args): array
    {
        return array_values(array_filter($args, static fn (mixed $arg): bool => is_string($arg) && str_starts_with($arg, '--')));
    }

    private static function list(Arguments $args): void
    {
        $rows = [];
        foreach (glob(APP_ADDONS_DIR . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
            $id = basename($dir);
            $config = PluginHelper::getPluginConfig($id);
            $state = PluginHealth::readState($id);
            $rows[] = [
                'id' => $id,
                'name' => $config['plugin']['name'] ?? null,
                'version' => $config['plugin']['version'] ?? null,
                'state' => $state['autoDisabled'] ? 'disabled after errors' : 'enabled',
                'last_error' => is_array($state['lastError']) ? ($state['lastError']['message'] ?? null) : $state['lastError'],
            ];
        }
        if ($args->has('json')) {
            Output::json($rows);
        } elseif ($rows === []) {
            Output::line('No plugins installed.');
        } else {
            Output::table(array_keys($rows[0]), array_map(array_values(...), $rows));
        }
        if (PluginIsolation::isSafeMode()) {
            Output::warning('Safe mode is on: no plugin is loaded');
        }
    }

    private static function safeMode(Arguments $args): void
    {
        $mode = strtolower(trim($args->positional(0) ?? 'status'));
        if ($mode === 'status') {
            Output::line('Plugin safe mode is ' . (PluginIsolation::isSafeMode() ? 'on' : 'off') . '.');

            return;
        }
        $on = match ($mode) {
            'on', '1', 'true', 'enable' => true,
            'off', '0', 'false', 'disable' => false,
            default => throw new CliException('Use "on" or "off", or nothing to see the current state'),
        };
        if (!PluginIsolation::setSafeMode($on)) {
            throw new CliException('Could not change plugin safe mode');
        }
        Output::success($on
            ? 'Plugin safe mode is on: the panel starts without plugins'
            : 'Plugin safe mode is off: plugins load again');
    }
}
