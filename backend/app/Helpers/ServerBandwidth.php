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

namespace App\Helpers;

use App\App;
use App\Config\ConfigInterface;

/**
 * Bandwidth policy for game servers: the panel-wide defaults, the per-server
 * overrides and the bandwidth block sent to FeatherWings. Days and periods are UTC,
 * the same as on the nodes.
 */
class ServerBandwidth
{
    public const GB = 1073741824;

    public const PERIODS = ['month', 'day'];
    public const COUNTS = ['both', 'out', 'in'];
    public const ACTIONS = ['notify', 'throttle', 'stop'];

    /** Largest value accepted for a quota in GB or a speed in Mbit/s. */
    public const MAX_QUOTA_GB = 10000000;
    public const MAX_MBIT = 100000;

    /**
     * Panel-wide settings, normalised.
     *
     * @return array{enabled: bool, quota_gb: int, period: string, count: string, action: string, throttle_mbit: int, rate_limit_mbit: int, warn_percent: int}
     */
    public static function settings(): array
    {
        $config = App::getInstance(true)->getConfig();

        return self::normalizeSettings([
            'enabled' => $config->getSetting(ConfigInterface::SERVER_BANDWIDTH_ENABLED, 'true'),
            'quota_gb' => $config->getSetting(ConfigInterface::SERVER_BANDWIDTH_QUOTA_GB, '0'),
            'period' => $config->getSetting(ConfigInterface::SERVER_BANDWIDTH_PERIOD, 'month'),
            'count' => $config->getSetting(ConfigInterface::SERVER_BANDWIDTH_COUNT, 'both'),
            'action' => $config->getSetting(ConfigInterface::SERVER_BANDWIDTH_ACTION, 'notify'),
            'throttle_mbit' => $config->getSetting(ConfigInterface::SERVER_BANDWIDTH_THROTTLE_MBIT, '10'),
            'rate_limit_mbit' => $config->getSetting(ConfigInterface::SERVER_BANDWIDTH_RATE_LIMIT_MBIT, '0'),
            'warn_percent' => $config->getSetting(ConfigInterface::SERVER_BANDWIDTH_WARN_PERCENT, '80'),
        ]);
    }

    /**
     * @param array<string, mixed> $raw
     *
     * @return array{enabled: bool, quota_gb: int, period: string, count: string, action: string, throttle_mbit: int, rate_limit_mbit: int, warn_percent: int}
     */
    public static function normalizeSettings(array $raw): array
    {
        $pick = static function ($value, array $allowed): string {
            $value = strtolower(trim((string) $value));

            return in_array($value, $allowed, true) ? $value : $allowed[0];
        };
        $int = static fn ($value, int $min, int $max): int => max($min, min($max, (int) $value));
        $enabled = $raw['enabled'] ?? 'true';

        return [
            'enabled' => $enabled === true || $enabled === 'true' || $enabled === '1' || $enabled === 1,
            'quota_gb' => $int($raw['quota_gb'] ?? 0, 0, self::MAX_QUOTA_GB),
            'period' => $pick($raw['period'] ?? 'month', self::PERIODS),
            'count' => $pick($raw['count'] ?? 'both', self::COUNTS),
            'action' => $pick($raw['action'] ?? 'notify', self::ACTIONS),
            'throttle_mbit' => $int($raw['throttle_mbit'] ?? 10, 1, self::MAX_MBIT),
            'rate_limit_mbit' => $int($raw['rate_limit_mbit'] ?? 0, 0, self::MAX_MBIT),
            'warn_percent' => $int($raw['warn_percent'] ?? 80, 0, 100),
        ];
    }

    /**
     * Quota in GB for a server: its own value, or the panel default when it has none. 0 = unlimited.
     *
     * @param array<string, mixed> $server
     * @param array<string, mixed>|null $settings
     */
    public static function quotaGb(array $server, ?array $settings = null): int
    {
        $settings ??= self::settings();
        $own = $server['bandwidth_limit_gb'] ?? null;

        return $own === null || $own === '' ? (int) $settings['quota_gb'] : max(0, (int) $own);
    }

    /**
     * Permanent speed limit in Mbit/s for a server: its own value or the panel default. 0 = none.
     *
     * @param array<string, mixed> $server
     * @param array<string, mixed>|null $settings
     */
    public static function rateLimitMbit(array $server, ?array $settings = null): int
    {
        $settings ??= self::settings();
        $own = $server['bandwidth_rate_limit_mbit'] ?? null;

        return $own === null || $own === '' ? (int) $settings['rate_limit_mbit'] : max(0, (int) $own);
    }

    /**
     * Speed limit per direction in Mbit/s: a server's own download (in) or upload
     * (out) limit, or its shared speed limit for a direction without one. 0 = none.
     *
     * @param array<string, mixed> $server
     * @param array<string, mixed>|null $settings
     *
     * @return array{in: int, out: int}
     */
    public static function rateLimitsMbit(array $server, ?array $settings = null): array
    {
        $shared = self::rateLimitMbit($server, $settings);
        $own = static fn (mixed $value): int => $value === null || $value === '' || (int) $value <= 0 ? $shared : (int) $value;

        return [
            'in' => $own($server['bandwidth_rate_limit_in_mbit'] ?? null),
            'out' => $own($server['bandwidth_rate_limit_out_mbit'] ?? null),
        ];
    }

    /**
     * Bonus traffic in GB a server has for the period that the timestamp falls
     * in: 0 when it has none or the bonus was for another period.
     *
     * @param array<string, mixed> $server
     * @param array<string, mixed>|null $settings
     */
    public static function bonusGb(array $server, ?array $settings = null, ?int $timestamp = null): int
    {
        $settings ??= self::settings();
        $gb = (int) ($server['bandwidth_bonus_gb'] ?? 0);
        $period = (string) ($server['bandwidth_bonus_period'] ?? '');
        if ($gb <= 0 || $period === '' || $period !== self::periodKey((string) $settings['period'], $timestamp)) {
            return 0;
        }

        return $gb;
    }

    /**
     * Quota in GB for the current period with the bonus included. 0 = unlimited;
     * a bonus does not give an unlimited server a quota.
     *
     * @param array<string, mixed> $server
     * @param array<string, mixed>|null $settings
     */
    public static function effectiveQuotaGb(array $server, ?array $settings = null, ?int $timestamp = null): int
    {
        $settings ??= self::settings();
        $quota = self::quotaGb($server, $settings);

        return $quota > 0 ? $quota + self::bonusGb($server, $settings, $timestamp) : 0;
    }

    /**
     * The bandwidth block of the server configuration sent to FeatherWings.
     *
     * @param array<string, mixed> $server
     * @param array<string, mixed>|null $settings
     *
     * The bonus goes with its period, so FeatherWings stops counting it when
     * that period ends without the panel having to sync again.
     *
     * @return array{rate_limit_mbit: int, rate_limit_in_mbit: int, rate_limit_out_mbit: int, quota_bytes: int, quota_period: string, quota_count: string, quota_action: string, throttle_mbit: int, bonus_bytes: int, bonus_period: string}
     */
    public static function forWings(array $server, ?array $settings = null): array
    {
        $settings ??= self::settings();
        $rates = self::rateLimitsMbit($server, $settings);
        $bonusGb = max(0, (int) ($server['bandwidth_bonus_gb'] ?? 0));
        $bonusPeriod = $bonusGb > 0 ? (string) ($server['bandwidth_bonus_period'] ?? '') : '';

        return [
            'rate_limit_mbit' => self::rateLimitMbit($server, $settings),
            'rate_limit_in_mbit' => $rates['in'],
            'rate_limit_out_mbit' => $rates['out'],
            'quota_bytes' => self::quotaGb($server, $settings) * self::GB,
            'quota_period' => (string) $settings['period'],
            'quota_count' => (string) $settings['count'],
            'quota_action' => (string) $settings['action'],
            'throttle_mbit' => (int) $settings['throttle_mbit'],
            'bonus_bytes' => $bonusPeriod === '' ? 0 : $bonusGb * self::GB,
            'bonus_period' => $bonusPeriod,
        ];
    }

    /** First UTC day (Y-m-d) of the period that the timestamp falls in. */
    public static function periodStart(string $period, ?int $timestamp = null): string
    {
        $timestamp ??= time();

        return $period === 'day' ? gmdate('Y-m-d', $timestamp) : gmdate('Y-m-01', $timestamp);
    }

    /** Key of the period that the timestamp falls in: 2026-12 or 2026-12-10. */
    public static function periodKey(string $period, ?int $timestamp = null): string
    {
        $timestamp ??= time();

        return $period === 'day' ? gmdate('Y-m-d', $timestamp) : gmdate('Y-m', $timestamp);
    }

    /** Bytes that count towards the quota. */
    public static function counted(string $count, int $rx, int $tx): int
    {
        return match ($count) {
            'out' => $tx,
            'in' => $rx,
            default => $rx + $tx,
        };
    }

    /**
     * Validate an admin value for a per-server override: null or '' clears it (panel default).
     *
     * @return array{ok: bool, value: int|null}
     */
    public static function parseOverride(mixed $value, int $max): array
    {
        if ($value === null || $value === '') {
            return ['ok' => true, 'value' => null];
        }
        if (is_bool($value) || !is_numeric($value) || (float) $value != (int) $value) {
            return ['ok' => false, 'value' => null];
        }
        $int = (int) $value;
        if ($int < 0 || $int > $max) {
            return ['ok' => false, 'value' => null];
        }

        return ['ok' => true, 'value' => $int];
    }
}
