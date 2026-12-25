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
use App\Helpers\LogHelper;
use App\Cli\CommandBuilder;
use App\Cli\Support\Output;
use App\Cli\Support\Arguments;
use App\Cli\Support\Subcommands;
use App\Cli\Support\CliException;

class Logs extends App implements CommandBuilder
{
    private const TYPES = ['app', 'web', 'mail', 'runner'];

    public static function execute(array $args): void
    {
        // Without a subcommand it uploads: support instructions rely on plain "logs".
        Subcommands::run(null, $args, self::getSubCommands(), [
            'show' => self::show(...),
            'upload' => self::upload(...),
        ], ['lines', 'search'], [], 'upload', false);
    }

    public static function getDescription(): string
    {
        return 'Read the panel logs, or upload them to share with support';
    }

    public static function getSubCommands(): array
    {
        return [
            'show' => 'Print the end of a log: logs show [app|web|mail|runner] [--lines=100] [--search=text]',
            'upload' => 'Upload the app and web logs to MythicalSystems Paste, anyone with the link can read them (default)',
        ];
    }

    private static function show(Arguments $args): void
    {
        $type = $args->positional(0) ?? 'app';
        if (!in_array($type, self::TYPES, true)) {
            throw new CliException('The log must be one of: ' . implode(', ', self::TYPES));
        }
        $file = LogHelper::getLogFilePath($type);
        if (!is_file($file) || filesize($file) === 0) {
            Output::line("The $type log is empty.");

            return;
        }
        $lines = $args->int('lines', 100, 1, 10000);
        $search = $args->get('search');
        // A search looks further back than the lines it prints.
        $content = explode("\n", rtrim(LogHelper::readLastLines($file, $search === null ? $lines : 10000)));
        if ($search !== null) {
            $content = array_values(array_filter($content, static fn (string $line): bool => mb_stripos($line, $search) !== false));
        }
        Output::log(array_slice($content, -$lines));
    }

    private static function upload(): void
    {
        $failed = false;
        foreach (['web', 'app'] as $type) {
            $file = LogHelper::getLogFilePath($type);
            if (!is_file($file) || filesize($file) === 0) {
                Output::line("The $type log is empty.");
                continue;
            }
            $result = LogHelper::uploadPaste(LogHelper::readLastLines($file, 10000), "featherpanel-$type");
            if ($result['success']) {
                Output::success("$type log: " . $result['url']);
            } else {
                $failed = true;
                Output::error("$type log: " . ($result['error'] ?? 'Unknown error'));
            }
        }
        if ($failed) {
            throw new CliException('Not every log was uploaded');
        }
    }
}
