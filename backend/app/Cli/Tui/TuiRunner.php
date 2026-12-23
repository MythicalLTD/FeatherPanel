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

namespace App\Cli\Tui;

use PhpTui\Term\Actions;
use PhpTui\Term\Terminal;
use App\Cli\Support\Prompt;
use PhpTui\Term\ParseError;
use PhpTui\Tui\DisplayBuilder;
use App\Cli\Support\CliException;
use App\Cli\Tui\Sections\VdsSection;
use App\Cli\Tui\Sections\NodesSection;
use App\Cli\Tui\Sections\RolesSection;
use App\Cli\Tui\Sections\UsersSection;
use App\Cli\Tui\Sections\ServersSection;
use App\Cli\Tui\Sections\OverviewSection;
use App\Cli\Tui\Sections\SettingsSection;
use App\Cli\Tui\Sections\WebspacesSection;
use PhpTui\Tui\Bridge\PhpTerm\PhpTermBackend;
use PhpTui\Term\EventProvider\SyncTtyEventProvider;
use PhpTui\Term\InformationProvider\SizeFromSttyProvider;

/**
 * Connects the TUI to the real terminal and always puts the terminal back.
 */
class TuiRunner
{
    private const POLL_MICROSECONDS = 100_000;

    /** Redraw this often without input, so a resized window is noticed. */
    private const REDRAW_SECONDS = 1.0;

    public static function run(string $section): void
    {
        if (!Prompt::isInteractive()) {
            throw new CliException('The full-screen UI needs a terminal');
        }
        if (!class_exists(Terminal::class)) {
            throw new CliException('The php-tui package is missing: run "composer install" in the backend folder');
        }
        // php-tui 0.2 still has implicitly nullable parameters, which PHP 8.4+ reports on screen.
        error_reporting(error_reporting() & ~E_DEPRECATED);

        $terminal = Terminal::new(
            infoProvider: SizeFromSttyProvider::new(),
            eventProvider: SyncTtyEventProvider::new(),
        );
        $tui = new Tui(self::sections(), DisplayBuilder::default(PhpTermBackend::new($terminal))->fullscreen()->build(), $section);

        $restored = false;
        $restore = static function () use ($terminal, &$restored): void {
            if ($restored) {
                return;
            }
            $restored = true;
            stream_set_blocking(STDIN, true);
            $terminal->disableRawMode();
            $terminal->execute(Actions::cursorShow(), Actions::alternateScreenDisable());
        };
        register_shutdown_function($restore);
        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            foreach ([SIGTERM, SIGHUP] as $signal) {
                pcntl_signal($signal, static fn () => exit(1));
            }
        }

        try {
            $terminal->execute(Actions::alternateScreenEnable(), Actions::cursorHide());
            $terminal->enableRawMode();
            self::loop($tui, $terminal);
        } finally {
            $restore();
        }
    }

    private static function loop(Tui $tui, Terminal $terminal): void
    {
        $tui->draw();
        $drawnAt = microtime(true);
        while ($tui->isRunning()) {
            $read = [STDIN];
            $write = $except = null;
            @stream_select($read, $write, $except, 0, self::POLL_MICROSECONDS);

            $dirty = false;
            while ($tui->isRunning() && ($key = self::nextKey($terminal)) !== null) {
                $tui->handle($key);
                $dirty = true;
            }
            if (feof(STDIN)) {
                return;
            }
            if ($tui->isRunning() && ($dirty || microtime(true) - $drawnAt >= self::REDRAW_SECONDS)) {
                $tui->draw();
                $drawnAt = microtime(true);
            }
        }
    }

    private static function nextKey(Terminal $terminal): ?Key
    {
        while (true) {
            try {
                $event = $terminal->events()->next();
            } catch (ParseError) {
                continue; // an escape sequence php-tui does not know
            }
            if ($event === null) {
                return null;
            }
            $key = Key::fromEvent($event);
            if ($key !== null) {
                return $key;
            }
        }
    }

    /** @return non-empty-list<Section> */
    private static function sections(): array
    {
        return [
            new OverviewSection(),
            new UsersSection(),
            new ServersSection(),
            new VdsSection(),
            new WebspacesSection(),
            new NodesSection(),
            new RolesSection(),
            new SettingsSection(),
        ];
    }
}
