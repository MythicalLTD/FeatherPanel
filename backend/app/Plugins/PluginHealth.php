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

    public static function record(string $identifier, string $source, string $message, string $event = ''): void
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
        $stateFile = $dir . '/' . $identifier . '.json';
        $state = self::readState($identifier);
        $state['lastError'] = $entry;
        $state['errors'] = array_slice(array_merge($state['errors'], [$entry]), -20);
        @file_put_contents($stateFile, json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX);

        $line = $entry['at'] . ' [' . $source . ($event !== '' ? ':' . $event : '') . '] ' . str_replace(["\r", "\n"], ' ', $message) . "\n";
        @file_put_contents($dir . '/' . $identifier . '.log', $line, FILE_APPEND | LOCK_EX);
    }

    /**
     * @return array{lastError: array<string, mixed>|null, errors: list<array<string, mixed>>}
     */
    public static function readState(string $identifier): array
    {
        $file = self::logDir() . '/' . self::safeId($identifier) . '.json';
        if (!is_file($file)) {
            return ['lastError' => null, 'errors' => []];
        }
        $decoded = json_decode((string) file_get_contents($file), true);
        if (!is_array($decoded)) {
            return ['lastError' => null, 'errors' => []];
        }

        return [
            'lastError' => is_array($decoded['lastError'] ?? null) ? $decoded['lastError'] : null,
            'errors' => is_array($decoded['errors'] ?? null) ? array_values($decoded['errors']) : [],
        ];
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
        $contents = @file($file, FILE_IGNORE_NEW_LINES) ?: [];

        return array_values(array_slice($contents, -max(1, $lines)));
    }

    /**
     * @return array<string, mixed>
     */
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

        return [
            'identifier' => $identifier,
            'enabled' => $enabled,
            'pendingMigrations' => $pending,
            'pendingMigrationCount' => count($pending),
            'lastError' => $state['lastError'],
            'recentErrors' => $state['errors'],
            'logTail' => self::logTail($identifier),
            'phpVersion' => PHP_VERSION,
            'generatedAt' => gmdate('c'),
        ];
    }

    public static function safeId(string $identifier): string
    {
        return preg_replace('/[^A-Za-z0-9._-]/', '', $identifier) ?? '';
    }
}
