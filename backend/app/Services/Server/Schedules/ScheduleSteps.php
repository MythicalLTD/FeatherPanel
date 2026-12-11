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

use App\SubuserPermissions;

/**
 * Catalog of programmable schedule steps (Schedules 2.0) and validation of their JSON payloads.
 *
 * Classic task actions (power, command, backup, ...) are not handled here and keep their plain payloads.
 */
final class ScheduleSteps
{
    public const SET_VARIABLE = 'set_variable';
    public const IF = 'if';
    public const ELSE_IF = 'else_if';
    public const ELSE = 'else';
    public const END_IF = 'end_if';
    public const WAIT_FOR_STATE = 'wait_for_state';
    public const WAIT_FOR_CONSOLE_LINE = 'wait_for_console_line';
    public const HTTP_REQUEST = 'http_request';
    public const FILE_WRITE = 'file_write';
    public const FILE_COPY = 'file_copy';
    public const FILE_DELETE = 'file_delete';
    public const FILE_COMPRESS = 'file_compress';
    public const FILE_PULL = 'file_pull';
    public const FILE_PATCH = 'file_patch';
    public const UPDATE_STARTUP_VARIABLE = 'update_startup_variable';

    public const PROGRAMMABLE = [
        self::SET_VARIABLE,
        self::IF,
        self::ELSE_IF,
        self::ELSE,
        self::END_IF,
        self::WAIT_FOR_STATE,
        self::WAIT_FOR_CONSOLE_LINE,
        self::HTTP_REQUEST,
        self::FILE_WRITE,
        self::FILE_COPY,
        self::FILE_DELETE,
        self::FILE_COMPRESS,
        self::FILE_PULL,
        self::FILE_PATCH,
        self::UPDATE_STARTUP_VARIABLE,
    ];

    public const CONTROL_FLOW = [self::IF, self::ELSE_IF, self::ELSE, self::END_IF];

    public const SERVER_STATES = ['running', 'offline', 'starting', 'stopping'];

    /** Built-in read-only variables, filled in when a run starts. */
    public const BUILTIN_VARIABLES = ['server_name', 'server_uuid', 'schedule_name', 'now', 'timestamp', 'date', 'time'];

    public const MAX_WAIT_SECONDS = 600;
    public const MAX_HTTP_TIMEOUT = 30;
    public const MAX_CONTENT_BYTES = 1048576;
    public const HTTP_METHODS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'];
    public const ARCHIVE_EXTENSIONS = ['tar.gz', 'zip', 'tar.bz2', 'tar.xz', 'tgz'];

    public static function isProgrammable(string $action): bool
    {
        return in_array($action, self::PROGRAMMABLE, true);
    }

    public static function isControlFlow(string $action): bool
    {
        return in_array($action, self::CONTROL_FLOW, true);
    }

    public static function isValidVariableName(string $name): bool
    {
        return preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/', $name) === 1;
    }

    /**
     * Subuser permissions a programmable step needs (in addition to schedule.update).
     *
     * @return list<string>
     */
    public static function requiredPermissions(string $action): array
    {
        return match ($action) {
            self::WAIT_FOR_CONSOLE_LINE => [SubuserPermissions::CONTROL_CONSOLE],
            self::FILE_WRITE => [SubuserPermissions::FILE_CREATE, SubuserPermissions::FILE_UPDATE],
            self::FILE_PATCH => [SubuserPermissions::FILE_READ_CONTENT, SubuserPermissions::FILE_UPDATE],
            self::FILE_COPY, self::FILE_PULL => [SubuserPermissions::FILE_CREATE],
            self::FILE_DELETE => [SubuserPermissions::FILE_DELETE],
            self::FILE_COMPRESS => [SubuserPermissions::FILE_ARCHIVE],
            self::UPDATE_STARTUP_VARIABLE => [SubuserPermissions::STARTUP_UPDATE],
            default => [],
        };
    }

    /**
     * Decode a stored payload (never throws).
     *
     * @return array<string, mixed>
     */
    public static function decode(string $payload): array
    {
        if (trim($payload) === '') {
            return [];
        }
        $data = json_decode($payload, true);

        return is_array($data) ? $data : [];
    }

    /**
     * Validate a payload and return it as canonical JSON for storage.
     *
     * @throws \InvalidArgumentException
     */
    public static function normalize(string $action, string $payload): string
    {
        $data = [];
        if (trim($payload) !== '') {
            try {
                $data = json_decode($payload, true, 32, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                throw new \InvalidArgumentException('The step payload must be valid JSON');
            }
            if (!is_array($data)) {
                throw new \InvalidArgumentException('The step payload must be a JSON object');
            }
        }

        $normalized = self::normalizeArray($action, $data);

        return $normalized === [] ? '{}' : (string) json_encode($normalized, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @param array<mixed> $p
     *
     * @throws \InvalidArgumentException
     *
     * @return array<string, mixed>
     */
    public static function normalizeArray(string $action, array $p): array
    {
        switch ($action) {
            case self::SET_VARIABLE:
                $name = self::str($p, 'name', 64, true);
                if (!self::isValidVariableName($name)) {
                    throw new \InvalidArgumentException('Variable names use letters, numbers and underscores and cannot start with a number');
                }
                if (in_array($name, self::BUILTIN_VARIABLES, true)) {
                    throw new \InvalidArgumentException('The variable name ' . $name . ' is reserved');
                }
                $mode = self::oneOf($p, 'mode', ['set', 'append', 'increment', 'decrement', 'regex_extract'], 'set');
                $out = ['name' => $name, 'mode' => $mode, 'value' => self::str($p, 'value', 4096)];
                if (in_array($mode, ['increment', 'decrement'], true) && $out['value'] !== '' && !is_numeric($out['value']) && !ScheduleInterpolator::hasPlaceholder($out['value'])) {
                    throw new \InvalidArgumentException('Increment and decrement need a number');
                }
                if ($mode === 'regex_extract') {
                    $out['pattern'] = self::regex($p, 'pattern');
                    $out['group'] = self::intRange($p, 'group', 0, 20, 1);
                }

                return $out;

            case self::IF:
            case self::ELSE_IF:
                return ['conditions' => ScheduleConditions::normalize($p['conditions'] ?? $p, true)];

            case self::ELSE:
            case self::END_IF:
                return [];

            case self::WAIT_FOR_STATE:
                return [
                    'state' => self::oneOf($p, 'state', self::SERVER_STATES, null),
                    'timeout' => self::intRange($p, 'timeout', 1, self::MAX_WAIT_SECONDS, 60),
                    'on_timeout' => self::oneOf($p, 'on_timeout', ['fail', 'continue'], 'fail'),
                ];

            case self::WAIT_FOR_CONSOLE_LINE:
                $mode = self::oneOf($p, 'mode', ['regex', 'contains'], 'contains');
                $pattern = $mode === 'regex' ? self::regex($p, 'pattern') : self::str($p, 'pattern', 1024, true);

                return [
                    'pattern' => $pattern,
                    'mode' => $mode,
                    'case_insensitive' => !empty($p['case_insensitive']),
                    'timeout' => self::intRange($p, 'timeout', 1, self::MAX_WAIT_SECONDS, 60),
                    'on_timeout' => self::oneOf($p, 'on_timeout', ['fail', 'continue'], 'fail'),
                    'include_recent' => !empty($p['include_recent']),
                ];

            case self::HTTP_REQUEST:
                $method = strtoupper(self::str($p, 'method', 10) ?: 'GET');
                if (!in_array($method, self::HTTP_METHODS, true)) {
                    throw new \InvalidArgumentException('Unsupported HTTP method');
                }
                $url = self::str($p, 'url', 2048, true);
                if (!ScheduleInterpolator::hasPlaceholder($url) && !preg_match('#^https?://[^\s/]+#i', $url)) {
                    throw new \InvalidArgumentException('The URL must start with http:// or https://');
                }
                $headers = [];
                $rawHeaders = $p['headers'] ?? [];
                if (!is_array($rawHeaders)) {
                    throw new \InvalidArgumentException('Headers must be a list');
                }
                foreach ($rawHeaders as $key => $header) {
                    $hName = is_array($header) ? (string) ($header['name'] ?? '') : (string) $key;
                    $hValue = is_array($header) ? (string) ($header['value'] ?? '') : (is_scalar($header) ? (string) $header : '');
                    $hName = trim($hName);
                    if ($hName === '') {
                        continue;
                    }
                    if (!preg_match('/^[A-Za-z0-9!#$%&\'*+.^_`|~-]{1,128}$/', $hName) || in_array(strtolower($hName), ['host', 'content-length', 'transfer-encoding', 'connection'], true)) {
                        throw new \InvalidArgumentException('Header not allowed: ' . $hName);
                    }
                    if (preg_match('/[\r\n]/', $hValue) || strlen($hValue) > 4096) {
                        throw new \InvalidArgumentException('Invalid value for header ' . $hName);
                    }
                    $headers[] = ['name' => $hName, 'value' => $hValue];
                    if (count($headers) > 20) {
                        throw new \InvalidArgumentException('At most 20 headers are allowed');
                    }
                }
                $bodyType = self::oneOf($p, 'body_type', ['none', 'json', 'text'], 'none');
                $body = self::str($p, 'body', 65536);
                if ($bodyType === 'json' && $body !== '' && !ScheduleInterpolator::hasPlaceholder($body)) {
                    json_decode($body);
                    if (json_last_error() !== JSON_ERROR_NONE) {
                        throw new \InvalidArgumentException('The JSON body is not valid JSON');
                    }
                }

                return [
                    'method' => $method,
                    'url' => $url,
                    'headers' => $headers,
                    'body_type' => $bodyType,
                    'body' => $bodyType === 'none' ? '' : $body,
                    'timeout' => self::intRange($p, 'timeout', 1, self::MAX_HTTP_TIMEOUT, 10),
                    'fail_on_error' => !array_key_exists('fail_on_error', $p) || !empty($p['fail_on_error']),
                ];

            case self::FILE_WRITE:
                return [
                    'path' => self::path($p, 'path'),
                    'content' => self::str($p, 'content', self::MAX_CONTENT_BYTES),
                    'mode' => self::oneOf($p, 'mode', ['overwrite', 'append'], 'overwrite'),
                ];

            case self::FILE_COPY:
                return [
                    'source' => self::path($p, 'source'),
                    'destination' => self::path($p, 'destination', false) ?: '',
                    'name' => self::str($p, 'name', 255),
                    'overwrite' => !empty($p['overwrite']),
                ];

            case self::FILE_DELETE:
                $paths = self::pathList($p, 'paths');

                return ['paths' => $paths, 'use_trash' => !array_key_exists('use_trash', $p) || !empty($p['use_trash'])];

            case self::FILE_COMPRESS:
                return [
                    'root' => self::path($p, 'root', false) ?: '/',
                    'files' => self::pathList($p, 'files'),
                    'name' => self::str($p, 'name', 255),
                    'extension' => self::oneOf($p, 'extension', self::ARCHIVE_EXTENSIONS, 'tar.gz'),
                ];

            case self::FILE_PULL:
                $url = self::str($p, 'url', 2048, true);
                if (!ScheduleInterpolator::hasPlaceholder($url) && !preg_match('#^https?://[^\s/]+#i', $url)) {
                    throw new \InvalidArgumentException('The URL must start with http:// or https://');
                }

                return [
                    'url' => $url,
                    'directory' => self::path($p, 'directory', false) ?: '/',
                    'file_name' => self::str($p, 'file_name', 255),
                ];

            case self::FILE_PATCH:
                $mode = self::oneOf($p, 'mode', ['replace', 'regex'], 'replace');

                return [
                    'path' => self::path($p, 'path'),
                    'mode' => $mode,
                    'search' => $mode === 'regex' ? self::regex($p, 'search') : self::str($p, 'search', 65536, true),
                    'replace' => self::str($p, 'replace', 65536),
                    'fail_if_unchanged' => !empty($p['fail_if_unchanged']),
                ];

            case self::UPDATE_STARTUP_VARIABLE:
                $variable = self::str($p, 'variable', 191, true);
                if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $variable)) {
                    throw new \InvalidArgumentException('Enter the environment variable name, for example SERVER_JARFILE');
                }

                return ['variable' => $variable, 'value' => self::str($p, 'value', 1024)];
        }

        throw new \InvalidArgumentException('Unknown step type: ' . $action);
    }

    public static function hasTraversal(string $path): bool
    {
        foreach (preg_split('#[\\\\/]+#', $path) ?: [] as $segment) {
            if ($segment === '..') {
                return true;
            }
        }

        return str_contains($path, "\0");
    }

    /**
     * Normalize a path for the daemon: forward slashes, a leading slash, no traversal.
     *
     * @throws \RuntimeException
     */
    public static function cleanPath(string $path): string
    {
        $path = trim(str_replace('\\', '/', $path));
        if (self::hasTraversal($path)) {
            throw new \RuntimeException('Paths cannot contain .. segments');
        }
        $path = '/' . ltrim((string) preg_replace('#/+#', '/', $path), '/');

        return $path === '/' ? '/' : rtrim($path, '/');
    }

    /**
     * @param array<mixed> $p
     */
    private static function str(array $p, string $key, int $max, bool $required = false): string
    {
        $value = $p[$key] ?? '';
        if (!is_scalar($value)) {
            throw new \InvalidArgumentException('Invalid value for ' . $key);
        }
        $value = (string) $value;
        if ($key !== 'content' && $key !== 'replace' && $key !== 'body' && $key !== 'value') {
            $value = trim($value);
        }
        if ($required && trim($value) === '') {
            throw new \InvalidArgumentException('Missing required field: ' . $key);
        }
        if (strlen($value) > $max) {
            throw new \InvalidArgumentException('The field ' . $key . ' is too long');
        }
        if (str_contains($value, "\0")) {
            throw new \InvalidArgumentException('Invalid characters in ' . $key);
        }

        return $value;
    }

    /**
     * @param array<mixed> $p
     * @param list<string> $allowed
     */
    private static function oneOf(array $p, string $key, array $allowed, ?string $default): string
    {
        $value = isset($p[$key]) && is_scalar($p[$key]) ? strtolower(trim((string) $p[$key])) : '';
        if ($value === '' && $default !== null) {
            return $default;
        }
        if (!in_array($value, $allowed, true)) {
            throw new \InvalidArgumentException('Invalid value for ' . $key);
        }

        return $value;
    }

    /**
     * @param array<mixed> $p
     */
    private static function intRange(array $p, string $key, int $min, int $max, int $default): int
    {
        if (!isset($p[$key]) || $p[$key] === '') {
            return $default;
        }
        if (!is_numeric($p[$key]) || (int) $p[$key] < $min || (int) $p[$key] > $max) {
            throw new \InvalidArgumentException('The field ' . $key . ' must be between ' . $min . ' and ' . $max);
        }

        return (int) $p[$key];
    }

    /**
     * @param array<mixed> $p
     */
    private static function regex(array $p, string $key): string
    {
        $pattern = self::str($p, $key, 1024, true);
        if (!ScheduleInterpolator::hasPlaceholder($pattern) && !ScheduleConditions::isValidRegex($pattern)) {
            throw new \InvalidArgumentException('Invalid regular expression in ' . $key);
        }

        return $pattern;
    }

    /**
     * @param array<mixed> $p
     */
    private static function path(array $p, string $key, bool $required = true): string
    {
        $path = self::str($p, $key, 4096, $required);
        if ($path === '') {
            return '';
        }
        if (!ScheduleInterpolator::hasPlaceholder($path) && self::hasTraversal($path)) {
            throw new \InvalidArgumentException('Paths cannot contain .. segments');
        }

        return $path;
    }

    /**
     * @param array<mixed> $p
     *
     * @return list<string>
     */
    private static function pathList(array $p, string $key): array
    {
        $raw = $p[$key] ?? [];
        if (is_string($raw)) {
            $raw = preg_split('/\r?\n/', $raw) ?: [];
        }
        if (!is_array($raw)) {
            throw new \InvalidArgumentException('Invalid value for ' . $key);
        }
        $paths = [];
        foreach ($raw as $item) {
            if (!is_scalar($item)) {
                continue;
            }
            $item = trim((string) $item);
            if ($item === '') {
                continue;
            }
            if (!ScheduleInterpolator::hasPlaceholder($item) && self::hasTraversal($item)) {
                throw new \InvalidArgumentException('Paths cannot contain .. segments');
            }
            $paths[] = mb_substr($item, 0, 4096);
        }
        if ($paths === []) {
            throw new \InvalidArgumentException('Add at least one path');
        }
        if (count($paths) > 100) {
            throw new \InvalidArgumentException('At most 100 paths are allowed');
        }

        return $paths;
    }
}
