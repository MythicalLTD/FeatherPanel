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

use App\Cache\Cache;
use App\Services\Wings\Wings;

/**
 * Caches the optional features a node daemon reports on GET /api/system ("features").
 *
 * DaemonCapabilities::fromNode() reads the cached map so the panel prefers what the
 * daemon says it can do and falls back to the static matrix when nothing was reported.
 */
class DaemonFeatureProbe
{
    /** Minutes a successful probe is trusted. */
    public const TTL_MINUTES = 10;
    /** Minutes before a failed or empty probe is retried. */
    public const RETRY_MINUTES = 2;

    public const USER_IGNORED_FILES = DaemonCapabilities::FEATURE_USER_IGNORED_FILES;

    public const DEVICE_PASSTHROUGH = DaemonCapabilities::FEATURE_DEVICE_PASSTHROUGH;

    public const CRASH_POLICY = DaemonCapabilities::FEATURE_CRASH_POLICY;

    public const PRIVATE_NETWORKS = DaemonCapabilities::FEATURE_PRIVATE_NETWORKS;

    private const CACHE_PREFIX = 'daemon_live_features:';

    /** @var array<int, array{features: array<string, bool>|null, at: int}> */
    private static array $memo = [];

    /**
     * Cached live features for a node, or null when nothing usable is cached.
     *
     * @param array<string, mixed> $node
     *
     * @return array<string, bool>|null
     */
    public static function cachedForNode(array $node): ?array
    {
        $nodeId = (int) ($node['id'] ?? 0);
        if ($nodeId <= 0) {
            return null;
        }

        $entry = self::entry($nodeId);

        return $entry['features'] ?? null;
    }

    /**
     * Probe the daemon when the cache is cold. Short timeout so page loads stay quick when a node is offline.
     *
     * @param array<string, mixed> $node
     *
     * @return array<string, bool>|null
     */
    public static function ensureFresh(array $node, int $timeoutSeconds = 3): ?array
    {
        $nodeId = (int) ($node['id'] ?? 0);
        if ($nodeId <= 0) {
            return null;
        }

        $entry = self::entry($nodeId);
        if ($entry !== null) {
            return $entry['features'];
        }

        try {
            $info = Wings::fromNode($node, max(1, $timeoutSeconds))->getSystem()->getSystemInfo();
        } catch (\Throwable) {
            $info = null;
        }

        return self::remember($nodeId, is_array($info) ? ($info['features'] ?? null) : null);
    }

    /**
     * True when the node is a FeatherWings daemon that reports the feature. Older daemons
     * never report these features, so they are treated as not supporting them.
     *
     * @param array<string, mixed> $node
     */
    public static function has(array $node, string $feature): bool
    {
        if (!DaemonCapabilities::fromNode($node)->isFeatherWings()) {
            return false;
        }
        self::ensureFresh($node, 3);

        return DaemonCapabilities::fromNode($node)->supports($feature);
    }

    /**
     * Store the "features" value from a /api/system response.
     *
     * @return array<string, bool>|null the normalized features, or null when the daemon reported none
     */
    public static function remember(int $nodeId, mixed $rawFeatures): ?array
    {
        if ($nodeId <= 0) {
            return null;
        }

        $features = DaemonCapabilities::normalizeLiveFeatures($rawFeatures);
        $value = $features === [] ? null : $features;
        $entry = ['features' => $value, 'at' => time()];
        self::$memo[$nodeId] = $entry;

        try {
            Cache::put(self::CACHE_PREFIX . $nodeId, $entry, $value === null ? self::RETRY_MINUTES : self::TTL_MINUTES);
        } catch (\Throwable) {
            // Cache unavailable: the in-process memo still covers this request.
        }

        return $value;
    }

    public static function forget(int $nodeId): void
    {
        unset(self::$memo[$nodeId]);

        try {
            Cache::forget(self::CACHE_PREFIX . $nodeId);
        } catch (\Throwable) {
            // ignore
        }
    }

    /**
     * Drop the in-process memo (long-running workers, tests).
     */
    public static function resetMemo(): void
    {
        self::$memo = [];
    }

    /**
     * @return array{features: array<string, bool>|null, at: int}|null
     */
    private static function entry(int $nodeId): ?array
    {
        if (isset(self::$memo[$nodeId]) && self::$memo[$nodeId]['at'] >= time() - (self::RETRY_MINUTES * 60)) {
            return self::$memo[$nodeId];
        }

        try {
            $cached = Cache::get(self::CACHE_PREFIX . $nodeId);
        } catch (\Throwable) {
            $cached = null;
        }

        if (!is_array($cached) || !array_key_exists('features', $cached)) {
            return null;
        }

        $features = is_array($cached['features']) ? DaemonCapabilities::normalizeLiveFeatures($cached['features']) : null;
        $entry = ['features' => $features === [] ? null : $features, 'at' => (int) ($cached['at'] ?? time())];
        self::$memo[$nodeId] = $entry;

        return $entry;
    }
}
