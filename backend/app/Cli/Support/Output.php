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

use App\Cli\App;

/**
 * Plain, aligned output for the scriptable commands. Values come from the
 * database, so control characters are removed before they reach a terminal.
 */
class Output
{
    public static function clean(mixed $value): string
    {
        $text = match (true) {
            $value === null => '',
            is_bool($value) => $value ? 'true' : 'false',
            is_scalar($value) => (string) $value,
            default => (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        };
        $text = mb_scrub($text, 'UTF-8');

        return (string) preg_replace('/[\x{00}-\x{1F}\x{7F}-\x{9F}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]+/u', ' ', $text);
    }

    public static function truncate(string $text, int $width): string
    {
        return mb_strwidth($text) <= $width ? $text : mb_strimwidth($text, 0, max(1, $width), '…');
    }

    /**
     * @param list<string> $headers
     * @param list<list<mixed>> $rows
     */
    public static function table(array $headers, array $rows): void
    {
        $rows = array_map(static fn (array $row): array => array_map(
            static fn (mixed $cell): string => self::truncate(self::clean($cell), 60),
            $row
        ), $rows);

        $widths = array_map(mb_strwidth(...), $headers);
        foreach ($rows as $row) {
            foreach ($row as $i => $cell) {
                $widths[$i] = max($widths[$i] ?? 0, mb_strwidth($cell));
            }
        }

        self::line(self::style(self::row(array_map(mb_strtoupper(...), $headers), $widths), '1;36'));
        foreach ($rows as $row) {
            self::line(self::row($row, $widths));
        }
    }

    /** @param array<string, mixed> $values */
    public static function details(array $values): void
    {
        $width = max(array_map(mb_strwidth(...), array_keys($values)));
        foreach ($values as $label => $value) {
            self::line(self::style(self::pad($label, $width), '36') . '  ' . self::clean($value));
        }
    }

    public static function json(mixed $data): void
    {
        self::line((string) json_encode(
            $data,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
        ));
    }

    /**
     * Log or console text: keeps the lines, drops colour codes and anything else that could steer the terminal.
     *
     * @param list<string> $lines
     */
    public static function log(array $lines): void
    {
        if (implode('', $lines) === '') {
            self::line('No lines.');

            return;
        }
        foreach ($lines as $line) {
            self::line(rtrim(self::plain($line)));
        }
    }

    /** One line of log or console text without colour codes. */
    public static function plain(string $line): string
    {
        return self::clean((string) preg_replace('/\x1B\[[0-9;?]*[A-Za-z]/', '', $line));
    }

    public static function bytes(int | float $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        for ($i = 0; $bytes >= 1024 && $i < count($units) - 1; ++$i) {
            $bytes /= 1024;
        }

        return round($bytes, 1) . ' ' . $units[$i];
    }

    public static function success(string $message): void
    {
        self::line(self::style('✓ ', '32') . self::clean($message));
    }

    public static function error(string $message): void
    {
        fwrite(STDERR, self::style('✗ ', '31', STDERR) . self::clean($message) . PHP_EOL);
    }

    public static function warning(string $message): void
    {
        fwrite(STDERR, self::style('! ', '33', STDERR) . self::clean($message) . PHP_EOL);
    }

    public static function line(string $text = ''): void
    {
        echo $text . PHP_EOL;
    }

    /** @param resource $stream */
    public static function style(string $text, string $sgr, mixed $stream = STDOUT): string
    {
        return App::$isColorEnabled && getenv('NO_COLOR') === false && stream_isatty($stream)
            ? "\033[{$sgr}m{$text}\033[0m"
            : $text;
    }

    private static function pad(string $text, int $width): string
    {
        return $text . str_repeat(' ', max(0, $width - mb_strwidth($text)));
    }

    /**
     * @param list<string> $cells
     * @param array<int, int> $widths
     */
    private static function row(array $cells, array $widths): string
    {
        $padded = [];
        foreach ($cells as $i => $cell) {
            $padded[] = self::pad($cell, $widths[$i]);
        }

        return rtrim(implode('  ', $padded));
    }
}
