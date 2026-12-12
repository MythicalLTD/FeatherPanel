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

namespace App\Services\FeatherNest;

/**
 * Helpers for database hosts of type "feathernest" (a FeatherNest node).
 *
 * Column mapping for these hosts:
 *  - database_host / database_port  : agent API address
 *  - database_username              : agent token id
 *  - database_password (encrypted)  : agent token
 *  - database_subdomain (optional)  : hostname shown to users for public instances
 *  - feathernest_settings (JSON)    : see self::DEFAULT_SETTINGS
 */
class FeatherNestHost
{
    public const TYPE = 'feathernest';

    /** Panel engine names, as used in database_type elsewhere in the panel. */
    public const ENGINES = ['mariadb', 'mysql', 'postgresql', 'redis', 'mongodb'];

    /** Engines the panel's SQL tools (browser, query runner, import, export) can open. */
    public const SQL_ENGINES = ['mariadb', 'mysql', 'postgresql'];

    public const DEFAULT_API_PORT = 8090;

    public const DEFAULT_SETTINGS = [
        // https (recommended) or http to reach the agent API
        'scheme' => 'https',
        'engines' => self::ENGINES,
        // public: host port from the node's pool; private: only on the node's private Docker network
        'exposure' => 'public',
        // cpu: % of one core, memory and disk: MiB
        'default_limits' => ['cpu' => 100, 'memory' => 512, 'disk' => 2048],
        // 0 = no cap beyond what the agent allows
        'max_instances_per_server' => 0,
    ];

    /**
     * @param array<string, mixed>|null $host
     */
    public static function isFeatherNest(?array $host): bool
    {
        return $host !== null && ($host['database_type'] ?? null) === self::TYPE;
    }

    /**
     * Whether a server database row lives on a FeatherNest node.
     *
     * @param array<string, mixed> $database
     */
    public static function isInstance(array $database): bool
    {
        return !empty($database['nest_instance_id']);
    }

    /**
     * Normalized settings of a FeatherNest host.
     *
     * @param array<string, mixed> $host
     *
     * @return array{scheme: string, engines: list<string>, exposure: string, default_limits: array{cpu: int, memory: int, disk: int}, max_instances_per_server: int}
     */
    public static function settings(array $host): array
    {
        $raw = $host['feathernest_settings'] ?? null;
        $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : (is_array($raw) ? $raw : []);

        return self::normalizeSettings(is_array($decoded) ? $decoded : []);
    }

    /**
     * Fill defaults and drop unknown values. Never throws; use validateSettings() on admin input.
     *
     * @param array<string, mixed> $in
     *
     * @return array{scheme: string, engines: list<string>, exposure: string, default_limits: array{cpu: int, memory: int, disk: int}, max_instances_per_server: int}
     */
    public static function normalizeSettings(array $in): array
    {
        $d = self::DEFAULT_SETTINGS;
        $engines = is_array($in['engines'] ?? null) ? array_values(array_intersect(self::ENGINES, $in['engines'])) : $d['engines'];
        $limits = is_array($in['default_limits'] ?? null) ? $in['default_limits'] : [];

        return [
            'scheme' => in_array($in['scheme'] ?? null, ['http', 'https'], true) ? $in['scheme'] : $d['scheme'],
            'engines' => $engines,
            'exposure' => in_array($in['exposure'] ?? null, ['public', 'private'], true) ? $in['exposure'] : $d['exposure'],
            'default_limits' => [
                'cpu' => max(0, (int) ($limits['cpu'] ?? $d['default_limits']['cpu'])),
                'memory' => max(0, (int) ($limits['memory'] ?? $d['default_limits']['memory'])),
                'disk' => max(0, (int) ($limits['disk'] ?? $d['default_limits']['disk'])),
            ],
            'max_instances_per_server' => max(0, (int) ($in['max_instances_per_server'] ?? 0)),
        ];
    }

    /**
     * Validate settings sent by an admin. Returns an error message or null.
     */
    public static function validateSettings(mixed $in): ?string
    {
        if ($in === null) {
            return null;
        }
        if (!is_array($in)) {
            return 'feathernest_settings must be an object';
        }
        if (isset($in['scheme']) && !in_array($in['scheme'], ['http', 'https'], true)) {
            return 'feathernest_settings.scheme must be http or https';
        }
        if (isset($in['exposure']) && !in_array($in['exposure'], ['public', 'private'], true)) {
            return 'feathernest_settings.exposure must be public or private';
        }
        if (isset($in['engines'])) {
            if (!is_array($in['engines']) || $in['engines'] === []) {
                return 'Enable at least one engine';
            }
            foreach ($in['engines'] as $engine) {
                if (!in_array($engine, self::ENGINES, true)) {
                    return 'Unknown engine: ' . (is_scalar($engine) ? (string) $engine : 'invalid');
                }
            }
        }
        if (isset($in['default_limits'])) {
            if (!is_array($in['default_limits'])) {
                return 'feathernest_settings.default_limits must be an object';
            }
            foreach (['cpu' => [0, 6400], 'memory' => [64, 1048576], 'disk' => [128, 10485760]] as $key => [$min, $max]) {
                if (!isset($in['default_limits'][$key])) {
                    continue;
                }
                $v = $in['default_limits'][$key];
                if (!is_numeric($v) || (int) $v < $min || (int) $v > $max) {
                    return "feathernest_settings.default_limits.$key must be between $min and $max";
                }
            }
        }
        if (isset($in['max_instances_per_server']) && (!is_numeric($in['max_instances_per_server']) || (int) $in['max_instances_per_server'] < 0)) {
            return 'feathernest_settings.max_instances_per_server must be 0 or more';
        }

        return null;
    }

    /**
     * Base URL of the agent API.
     *
     * @param array<string, mixed> $host
     */
    public static function apiUrl(array $host): string
    {
        $address = trim((string) ($host['database_host'] ?? ''));
        if (str_contains($address, ':') && !str_starts_with($address, '[')) {
            $address = '[' . $address . ']'; // IPv6 literal
        }

        return self::settings($host)['scheme'] . '://' . $address . ':' . (int) ($host['database_port'] ?? self::DEFAULT_API_PORT);
    }

    /** Agent engine name for a panel engine name. */
    public static function toAgentEngine(string $engine): string
    {
        return $engine === 'postgresql' ? 'postgres' : $engine;
    }

    /** Panel engine name for an agent engine name. */
    public static function toPanelEngine(string $engine): string
    {
        return $engine === 'postgres' ? 'postgresql' : $engine;
    }

    /**
     * Hostname users should connect to for an instance.
     *
     * @param array<string, mixed> $database server database row
     * @param array<string, mixed>|null $host
     */
    public static function connectionHost(array $database, ?array $host): string
    {
        if (($database['nest_exposure'] ?? 'public') === 'public' && $host !== null && !empty($host['database_subdomain'])) {
            return (string) $host['database_subdomain'];
        }

        return (string) ($database['nest_host'] ?? '');
    }

    /**
     * A host row as safe to show a server user: no credentials, settings decoded.
     *
     * @param array<string, mixed> $host
     *
     * @return array<string, mixed>
     */
    public static function publicHostView(array $host): array
    {
        unset($host['database_username'], $host['database_password']);
        if (self::isFeatherNest($host)) {
            $settings = self::settings($host);
            unset($host['feathernest_settings'], $host['database_port']);
            $host['database_host'] = !empty($host['database_subdomain']) ? $host['database_subdomain'] : null;
            $host['feathernest'] = [
                'engines' => $settings['engines'],
                'exposure' => $settings['exposure'],
                'default_limits' => $settings['default_limits'],
            ];
        }

        return $host;
    }

    /**
     * Connection string for an instance, built from panel-side data.
     *
     * @param array<string, mixed> $database
     */
    public static function connectionUri(array $database, string $host, bool $withPassword): string
    {
        $engine = (string) ($database['nest_engine'] ?? '');
        $user = rawurlencode((string) $database['username']);
        $pass = $withPassword ? rawurlencode((string) $database['password']) : '********';
        $port = (int) ($database['nest_port'] ?? 0);
        if (str_contains($host, ':') && !str_starts_with($host, '[')) {
            $host = '[' . $host . ']';
        }
        $db = rawurlencode((string) $database['database']);

        return match ($engine) {
            'mariadb', 'mysql' => "mysql://$user:$pass@$host:$port/$db",
            'postgresql' => "postgresql://$user:$pass@$host:$port/$db",
            'redis' => "redis://$user:$pass@$host:$port/0",
            'mongodb' => "mongodb://$user:$pass@$host:$port/$db?authSource=$db",
            default => '',
        };
    }
}
