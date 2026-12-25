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

/**
 * Line prompts for values that were not passed as options. Without a terminal
 * they fail instead of waiting for input that never comes.
 */
class Prompt
{
    public static function isInteractive(): bool
    {
        return stream_isatty(STDIN) && stream_isatty(STDOUT);
    }

    public static function ask(string $label, string $option, ?string $default = null): string
    {
        self::requireTerminal($option);
        echo Output::style($label, '36') . ($default !== null ? " [$default]" : '') . ': ';
        $value = trim(self::readLine());

        return $value === '' && $default !== null ? $default : $value;
    }

    public static function secret(string $label, string $option): string
    {
        self::requireTerminal($option);
        $saved = shell_exec('stty -g 2>/dev/null');
        if (!is_string($saved) || trim($saved) === '') {
            throw new CliException("The terminal cannot hide input. Use $option instead");
        }
        $restore = static fn () => shell_exec('stty ' . escapeshellarg(trim($saved)));
        register_shutdown_function($restore);

        echo Output::style($label, '36') . ': ';
        shell_exec('stty -echo');
        try {
            return rtrim(self::readLine(), "\r\n");
        } finally {
            $restore();
            echo PHP_EOL;
        }
    }

    public static function confirm(string $question, bool $assumeYes): void
    {
        if ($assumeYes) {
            return;
        }
        self::requireTerminal('--yes');
        echo $question . ' [y/N]: ';
        if (!in_array(strtolower(trim(self::readLine())), ['y', 'yes'], true)) {
            throw new CliException('Cancelled, nothing was changed');
        }
    }

    private static function requireTerminal(string $option): void
    {
        if (!self::isInteractive()) {
            throw new CliException("Not running in a terminal: pass $option");
        }
    }

    private static function readLine(): string
    {
        $line = fgets(STDIN);
        if ($line === false) {
            throw new CliException('Input closed, nothing was changed');
        }

        return $line;
    }
}
