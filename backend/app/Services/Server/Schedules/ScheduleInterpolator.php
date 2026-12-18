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

namespace App\Services\Server\Schedules;

/**
 * Replaces {{name}} placeholders in step payload values with schedule variables.
 */
final class ScheduleInterpolator
{
    public const PATTERN = '/\{\{\s*([A-Za-z_][A-Za-z0-9_]{0,63})\s*\}\}/';

    /**
     * @param array<string, string> $vars
     * @param bool $keepUnknown leave placeholders without a value untouched (used for classic command tasks)
     */
    public static function render(string $template, array $vars, bool $keepUnknown = false): string
    {
        if (!str_contains($template, '{{')) {
            return $template;
        }

        return (string) preg_replace_callback(self::PATTERN, static function (array $m) use ($vars, $keepUnknown): string {
            if (array_key_exists($m[1], $vars)) {
                return (string) $vars[$m[1]];
            }

            return $keepUnknown ? $m[0] : '';
        }, $template);
    }

    /**
     * Interpolate every string in a nested array.
     *
     * @param array<mixed> $data
     * @param array<string, string> $vars
     *
     * @return array<mixed>
     */
    public static function renderArray(array $data, array $vars): array
    {
        foreach ($data as $key => $value) {
            if (is_string($value)) {
                $data[$key] = self::render($value, $vars);
            } elseif (is_array($value)) {
                $data[$key] = self::renderArray($value, $vars);
            }
        }

        return $data;
    }

    public static function hasPlaceholder(string $value): bool
    {
        return preg_match(self::PATTERN, $value) === 1;
    }
}
