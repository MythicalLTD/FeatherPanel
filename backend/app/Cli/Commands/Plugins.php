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
use App\Plugins\PluginIsolation;

class Plugins extends App implements CommandBuilder
{
    public static function execute(array $args): void
    {
        $cli = App::getInstance();
        $tokens = self::tokens($args);
        $sub = $tokens[0] ?? '';

        if ($sub === 'safe-mode' || $sub === 'safemode') {
            self::safeMode($cli, $tokens[1] ?? '');

            return;
        }

        $cli->send('&7Usage:');
        $cli->send('&b  php cli plugins:safe-mode on');
        $cli->send('&b  php cli plugins:safe-mode off');
        $cli->send('&b  php cli plugins:safe-mode');
        $cli->send('&7Safe mode starts the panel with all plugins skipped so you can recover from a broken addon.');
    }

    public static function getDescription(): string
    {
        return 'Plugin tools, including safe mode to start the panel with plugins skipped';
    }

    public static function getSubCommands(): array
    {
        return [
            'safe-mode' => 'Turn plugin safe mode on or off, or show its status',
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

    private static function safeMode(App $cli, string $mode): void
    {
        $mode = strtolower(trim($mode));
        if ($mode === 'on' || $mode === '1' || $mode === 'true' || $mode === 'enable') {
            if (!PluginIsolation::setSafeMode(true)) {
                $cli->send('&cCould not enable plugin safe mode.');

                return;
            }
            $cli->send('&aPlugin safe mode is on. The panel will start with all plugins skipped.');

            return;
        }
        if ($mode === 'off' || $mode === '0' || $mode === 'false' || $mode === 'disable') {
            if (!PluginIsolation::setSafeMode(false)) {
                $cli->send('&cCould not disable plugin safe mode.');

                return;
            }
            $cli->send('&aPlugin safe mode is off. Installed plugins will load again.');

            return;
        }
        if ($mode !== '' && $mode !== 'status') {
            $cli->send('&cUnknown safe-mode argument. Use on, off, or omit it to see the current status.');

            return;
        }

        $state = PluginIsolation::isSafeMode() ? 'on' : 'off';
        $cli->send('&7Plugin safe mode is &b' . $state . '&7.');
    }
}
