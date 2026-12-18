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

namespace App\Plugins;

/**
 * Per-plugin health, last error, and log tail used by Admin → Plugins.
 */
class PluginHealth
{
    /**
     * Failures older than this do not count toward automatically stopping an addon.
     */
    public const FAILURE_COUNT_WINDOW_SECONDS = 3600;

    private static ?string $logDir = null;

    public static function setLogDir(?string $dir): void
    {
        self::$logDir = $dir;
    }

    public static function logDir(): string
    {
        if (self::$logDir !== null) {
            return self::$logDir;
        }

        return dirname(__DIR__, 2) . '/storage/logs/plugins';
    }

    /**
     * @return array<string, mixed> The updated health state
     */
    public static function record(string $identifier, string $source, string $message, string $event = '', string $trace = ''): array
    {
        $identifier = self::safeId($identifier);
        if ($identifier === '') {
            $identifier = 'unknown';
        }
        $dir = self::logDir();
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        $entry = [
            'at' => gmdate('c'),
            'source' => $source,
            'event' => $event,
            'message' => $message,
        ];
        if ($trace !== '') {
            $entry['trace'] = $trace;
        }

        $state = self::defaultState();
        $stateFile = $dir . '/' . $identifier . '.json';
        $handle = @fopen($stateFile, 'c+');
        if ($handle !== false) {
            try {
                flock($handle, LOCK_EX);
                rewind($handle);
                $raw = stream_get_contents($handle);
                $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
                $state = self::normalizeState(is_array($decoded) ? $decoded : []);
                $state['lastError'] = $entry;
                $state['errors'] = array_slice(array_merge($state['errors'], [$entry]), -20);
                $state['failureCount'] = self::nextFailureCount($state);
                $state['lastFailureAt'] = $entry['at'];
                $encoded = json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                if (is_string($encoded)) {
                    rewind($handle);
                    ftruncate($handle, 0);
                    fwrite($handle, $encoded);
                    fflush($handle);
                }
            } finally {
                flock($handle, LOCK_UN);
                fclose($handle);
            }
        }

        $line = $entry['at'] . ' [' . $source . ($event !== '' ? ':' . $event : '') . '] ' . str_replace(["\r", "\n"], ' ', $message) . "\n";
        @file_put_contents($dir . '/' . $identifier . '.log', $line, FILE_APPEND | LOCK_EX);

        return $state;
    }

    /**
     * @param callable(array<string, mixed>): mixed $mutator
     *
     * @return array<string, mixed>
     */
    public static function patchState(string $identifier, callable $mutator): array
    {
        $identifier = self::safeId($identifier);
        if ($identifier === '') {
            return self::defaultState();
        }
        $dir = self::logDir();
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $stateFile = $dir . '/' . $identifier . '.json';
        $handle = @fopen($stateFile, 'c+');
        if ($handle === false) {
            return self::defaultState();
        }
        try {
            flock($handle, LOCK_EX);
            rewind($handle);
            $raw = stream_get_contents($handle);
            $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
            $state = self::normalizeState(is_array($decoded) ? $decoded : []);
            $updated = $mutator($state);
            $state = self::normalizeState(is_array($updated) ? $updated : $state);
            $encoded = json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if (is_string($encoded)) {
                rewind($handle);
                ftruncate($handle, 0);
                fwrite($handle, $encoded);
                fflush($handle);
            }

            return $state;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public static function readState(string $identifier): array
    {
        $file = self::logDir() . '/' . self::safeId($identifier) . '.json';
        if (!is_file($file)) {
            return self::defaultState();
        }
        $handle = @fopen($file, 'r');
        if ($handle === false) {
            return self::defaultState();
        }
        try {
            flock($handle, LOCK_SH);
            $raw = stream_get_contents($handle);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($decoded)) {
            return self::defaultState();
        }

        return self::normalizeState($decoded);
    }

    /**
     * @return list<string>
     */
    public static function logTail(string $identifier, int $lines = 200): array
    {
        $file = self::logDir() . '/' . self::safeId($identifier) . '.log';
        if (!is_file($file)) {
            return [];
        }
        $wanted = max(1, $lines);
        $handle = @fopen($file, 'r');
        if ($handle === false) {
            return [];
        }
        try {
            flock($handle, LOCK_SH);
            $stat = fstat($handle);
            $size = is_array($stat) ? (int) $stat['size'] : 0;
            if ($size <= 0) {
                return [];
            }
            $buffer = '';
            $chunk = 8192;
            $pos = $size;
            while ($pos > 0 && substr_count($buffer, "\n") <= $wanted) {
                $read = min($chunk, $pos);
                $pos -= $read;
                fseek($handle, $pos);
                $piece = fread($handle, $read);
                $buffer = ($piece === false ? '' : $piece) . $buffer;
            }
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
        $buffer = rtrim($buffer, "\n");
        if ($buffer === '') {
            return [];
        }

        return array_values(array_slice(explode("\n", $buffer), -$wanted));
    }

    /**
     * Drop the current error used by the admin list, keeping the log history and the failure count.
     */
    public static function clearCurrentError(string $identifier): void
    {
        try {
            self::patchState($identifier, static function (array $state): array {
                $state['lastError'] = null;

                return $state;
            });
        } catch (\Throwable $e) {
        }
    }

    public static function diagnostics(string $identifier): array
    {
        $state = self::readState($identifier);
        $pending = [];
        try {
            $pending = PluginMigrations::pending($identifier);
        } catch (\Throwable $e) {
            $pending = [];
        }
        $enabled = true;
        try {
            $enabled = PluginState::isEnabled($identifier);
        } catch (\Throwable $e) {
        }

        $quarantined = false;
        $safeMode = false;
        try {
            $quarantined = PluginIsolation::isQuarantined($identifier);
            $safeMode = PluginIsolation::isSafeMode();
        } catch (\Throwable $e) {
        }

        return [
            'identifier' => $identifier,
            'enabled' => $enabled,
            'pendingMigrations' => $pending,
            'pendingMigrationCount' => count($pending),
            'lastError' => $state['lastError'],
            'recentErrors' => $state['errors'],
            'logTail' => self::logTail($identifier),
            'failureCount' => (int) ($state['failureCount'] ?? 0),
            'autoDisabled' => !empty($state['autoDisabled']),
            'autoDisabledReason' => (string) ($state['autoDisabledReason'] ?? ''),
            'autoDisabledAt' => $state['autoDisabledAt'] ?? null,
            'quarantined' => $quarantined,
            'safeMode' => $safeMode,
            'phpVersion' => PHP_VERSION,
            'generatedAt' => gmdate('c'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function defaultState(): array
    {
        return [
            'lastError' => null,
            'errors' => [],
            'failureCount' => 0,
            'lastFailureAt' => null,
            'autoDisabled' => false,
            'autoDisabledReason' => '',
            'autoDisabledAt' => null,
        ];
    }

    /**
     * @param array<string, mixed> $decoded
     *
     * @return array<string, mixed>
     */
    public static function normalizeState(array $decoded): array
    {
        $state = self::defaultState();
        $state['lastError'] = is_array($decoded['lastError'] ?? null) ? $decoded['lastError'] : null;
        $state['errors'] = is_array($decoded['errors'] ?? null) ? array_values($decoded['errors']) : [];
        $state['failureCount'] = max(0, (int) ($decoded['failureCount'] ?? 0));
        $state['lastFailureAt'] = isset($decoded['lastFailureAt']) && is_string($decoded['lastFailureAt'])
            ? $decoded['lastFailureAt']
            : null;
        $state['autoDisabled'] = !empty($decoded['autoDisabled']);
        $state['autoDisabledReason'] = (string) ($decoded['autoDisabledReason'] ?? '');
        $state['autoDisabledAt'] = isset($decoded['autoDisabledAt']) && is_string($decoded['autoDisabledAt'])
            ? $decoded['autoDisabledAt']
            : null;

        return $state;
    }

    /**
     * Count this failure toward automatically stopping the addon, or start a new
     * streak when the previous failure is outside the window.
     *
     * @param array<string, mixed> $state
     */
    public static function nextFailureCount(array $state, ?int $now = null): int
    {
        $now = $now ?? time();
        $lastFailureAt = self::parseTime($state['lastFailureAt'] ?? null);
        if ($lastFailureAt !== null && ($now - $lastFailureAt) >= self::FAILURE_COUNT_WINDOW_SECONDS) {
            return 1;
        }

        return max(0, (int) ($state['failureCount'] ?? 0)) + 1;
    }

    public static function safeId(string $identifier): string
    {
        return trim(preg_replace('/[^A-Za-z0-9._-]/', '', $identifier) ?? '', '.');
    }

    private static function parseTime(mixed $value): ?int
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        $timestamp = strtotime($value);

        return $timestamp === false ? null : $timestamp;
    }
}
