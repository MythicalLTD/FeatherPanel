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

namespace App\Mail;

/**
 * Fills `{placeholder}` tokens in mail templates.
 *
 * Accepted forms: `{name}`, `{ name }`, `{{name}}`, and `{{ name }}`.
 * Key matching is case-insensitive. Bodies are HTML, so every value is
 * HTML-encoded unless its key is listed in `$rawHtmlKeys` (only for
 * fragments the panel builds and encodes itself). Subjects are plain text
 * and are filled as-is. Replacement is a single pass, so a value that
 * contains `{other_key}` is never expanded again. Tokens whose key is not
 * in `$values` are left unchanged so typos stay visible; a provided null
 * or empty value is replaced with an empty string.
 */
final class MailTemplateRenderer
{
    /**
     * `{name}`, optional whitespace, or a Mustache-style double brace.
     */
    public const TOKEN_PATTERN = '/\{\{\s*(?P<double>[A-Za-z][A-Za-z0-9_]*)\s*\}\}|\{\s*(?P<single>[A-Za-z][A-Za-z0-9_]*)\s*\}/';

    public static function escape(mixed $value): string
    {
        return htmlspecialchars(self::stringify($value), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * @return list<string> unique placeholder keys, in first-seen order
     */
    public static function extractPlaceholders(string $template): array
    {
        if ($template === '') {
            return [];
        }

        if (!preg_match_all(self::TOKEN_PATTERN, $template, $matches, PREG_SET_ORDER)) {
            return [];
        }

        $seen = [];
        $keys = [];
        foreach ($matches as $match) {
            $key = self::tokenKey($match);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $keys[] = $key;
        }

        return $keys;
    }

    /**
     * @param array<string, mixed> $values
     *
     * @return array{placeholders: list<string>, unknown: list<string>, missing: list<string>}
     */
    public static function analyze(string $template, array $values, array $knownKeys = []): array
    {
        $placeholders = self::extractPlaceholders($template);
        $provided = [];
        foreach (array_keys($values) as $key) {
            $provided[strtolower((string) $key)] = true;
        }
        $known = $provided;
        foreach ($knownKeys as $key) {
            $known[strtolower((string) $key)] = true;
        }

        $unknown = [];
        $missing = [];
        foreach ($placeholders as $key) {
            if (!isset($known[$key])) {
                $unknown[] = $key;
            }
            if (!isset($provided[$key])) {
                $missing[] = $key;
            }
        }

        return [
            'placeholders' => $placeholders,
            'unknown' => $unknown,
            'missing' => $missing,
        ];
    }

    /**
     * @param array<string, mixed> $values
     * @param list<string> $rawHtmlKeys keys whose value is already safe HTML
     */
    public static function renderHtml(string $template, array $values, array $rawHtmlKeys = []): string
    {
        return self::replace($template, $values, $rawHtmlKeys, true);
    }

    /**
     * @param array<string, mixed> $values
     * @param list<string> $rawHtmlKeys keys holding HTML; tags are dropped and entities decoded for text
     */
    public static function renderText(string $template, array $values, array $rawHtmlKeys = []): string
    {
        return self::replace($template, $values, $rawHtmlKeys, false);
    }

    /**
     * @param array<string, mixed> $values
     * @param list<string> $rawHtmlKeys
     */
    private static function replace(string $template, array $values, array $rawHtmlKeys, bool $html): string
    {
        if ($template === '') {
            return '';
        }

        $raw = [];
        foreach ($rawHtmlKeys as $key) {
            $raw[strtolower((string) $key)] = true;
        }

        $lookup = [];
        foreach ($values as $key => $value) {
            $normalized = strtolower((string) $key);
            $text = self::stringify($value);
            if ($html) {
                $lookup[$normalized] = isset($raw[$normalized]) ? $text : self::escape($text);
            } else {
                if (isset($raw[$normalized])) {
                    $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                }
                $lookup[$normalized] = $text;
            }
        }

        $replaced = preg_replace_callback(self::TOKEN_PATTERN, static function (array $match) use ($lookup): string {
            $key = self::tokenKey($match);
            if (!array_key_exists($key, $lookup)) {
                return $match[0];
            }

            return $lookup[$key];
        }, $template);

        return is_string($replaced) ? $replaced : $template;
    }

    /**
     * @param array<int|string, string> $match
     */
    private static function tokenKey(array $match): string
    {
        foreach (['double', 'single', 1, 2] as $index) {
            if (isset($match[$index]) && $match[$index] !== '') {
                return strtolower($match[$index]);
            }
        }

        return '';
    }

    private static function stringify(mixed $value): string
    {
        if ($value === null || is_array($value) || is_object($value) && !method_exists($value, '__toString')) {
            return '';
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        return (string) $value;
    }
}
