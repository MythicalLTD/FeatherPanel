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

namespace App\Cli\Support;

use App\Cli\Tui\TuiRunner;
use App\Telemetry\SentryTelemetry;

/**
 * Shared entry point of the management commands: boots the database, opens the
 * TUI when there is no subcommand, and turns problems into a message on stderr
 * and exit code 1.
 */
class Subcommands
{
    /**
     * @param string|null $section TUI section to open without a subcommand, null when there is none
     * @param array<int, string> $args raw arguments, starting with the command name
     * @param array<string, string> $help subcommand => description
     * @param array<string, callable(Arguments): void> $handlers
     * @param list<string> $valueOptions
     * @param list<string> $flags
     * @param string|null $default subcommand that runs when none is given
     * @param bool $needsPanel connect to the database first; off for commands that work without it
     */
    public static function run(
        ?string $section,
        array $args,
        array $help,
        array $handlers,
        array $valueOptions = [],
        array $flags = [],
        ?string $default = null,
        bool $needsPanel = true,
    ): void {
        $command = lcfirst((string) ($args[0] ?? ''));
        $sub = $args[1] ?? null;
        if ($default !== null && ($sub === null || (str_starts_with($sub, '--') && $sub !== '--help'))) {
            $args = [$command, $default, ...array_slice($args, 1)];
            $sub = $default;
        }

        try {
            if ($sub === null && $section !== null && ($handlers === [] || Prompt::isInteractive())) {
                self::boot();
                TuiRunner::run($section);

                return;
            }
            if ($sub === null || in_array($sub, ['help', '--help', '-h'], true)) {
                self::help($command, $help, $section !== null);

                return;
            }
            if (!isset($handlers[$sub])) {
                throw new CliException("Unknown subcommand \"$sub\". Run \"$command help\" to list them");
            }
            $arguments = Arguments::parse(array_slice($args, 2), $valueOptions, [...$flags, 'help']);
            if ($arguments->has('help')) {
                self::help($command, array_intersect_key($help, [$sub => true]));

                return;
            }
            if ($needsPanel) {
                self::boot();
            }
            $handlers[$sub]($arguments);
        } catch (CliException $e) {
            Output::error($e->getMessage());
            exit(1);
        } catch (\PDOException $e) {
            Output::error('Database error: ' . $e->getMessage());
            exit(1);
        } catch (\Throwable $e) {
            SentryTelemetry::captureException($e);
            Output::error($e->getMessage());
            exit(1);
        }
    }

    public static function boot(): void
    {
        if (!file_exists(APP_STORAGE_DIR . 'config/.env')) {
            throw new CliException('The panel is not set up yet (storage/config/.env is missing). Run "php cli setup" first');
        }
        // Cron boot: database and Redis (cache invalidation, reload notices), no plugins or routes.
        new \App\App(false, true);
    }

    /** @param array<string, string> $help */
    public static function help(string $command, array $help, bool $hasTui = false): void
    {
        $width = max([0, ...array_map(mb_strwidth(...), array_keys($help))]);
        foreach ($help as $sub => $description) {
            Output::line('  ' . Output::style("$command " . str_pad($sub, $width), '36') . '  ' . $description);
        }
        if ($hasTui) {
            Output::line();
            Output::line("Run \"$command\" without a subcommand to open the full-screen UI.");
        }
    }
}
