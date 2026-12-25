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
use App\Cli\Support\CliException;

class Cron extends App implements CommandBuilder
{
    public static function execute(array $args): void
    {
        Subcommands::run(null, ['cron', 'run', ...array_slice($args, 1)], ['run' => self::getDescription()], ['run' => self::runJobs(...)]);
    }

    public static function getDescription(): string
    {
        return 'Run all scheduled cron jobs now, or only the ones you name: cron [job...]';
    }

    public static function getSubCommands(): array
    {
        return [];
    }

    private static function runJobs(\App\Cli\Support\Arguments $args): void
    {
        $jobs = array_map(static fn (string $file): string => basename($file, '.php'), glob(APP_CRON_DIR . 'php/*.php') ?: []);
        $only = array_filter(explode(' ', $args->rest(0)));
        $unknown = array_diff($only, $jobs);
        if ($unknown !== []) {
            throw new CliException('Unknown cron job ' . implode(', ', $unknown) . '. Available: ' . implode(', ', $jobs));
        }

        // Same as the cron runner: jobs store UTC times.
        date_default_timezone_set('UTC');
        $failed = 0;
        foreach ($only === [] ? $jobs : $only as $job) {
            $class = "App\\Cron\\$job";
            $startedAt = microtime(true);
            try {
                if (!method_exists($class, 'run')) {
                    throw new CliException('The file does not contain a cron job');
                }
                (new $class())->run();
                Output::success(sprintf('%s (%d ms)', $job, 1000 * (microtime(true) - $startedAt)));
            } catch (\Throwable $e) {
                ++$failed;
                Output::error("$job: " . $e->getMessage());
            }
        }
        if ($failed > 0) {
            throw new CliException("$failed cron job(s) failed");
        }
    }
}
