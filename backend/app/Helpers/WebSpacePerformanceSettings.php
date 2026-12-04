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

/**
 * Validation and defaults for the per-WebSpace performance settings (image optimization and
 * static cache headers). Pure logic so it can be unit tested. The shape mirrors the daemon's
 * `performance_settings`; the daemon clamps every value again on its side.
 */
final class WebSpacePerformanceSettings
{
    public const MAX_TTL_SECONDS = 31536000;

    /** field => [min, max] */
    public const IMAGE_RANGES = [
        'webp_quality' => [30, 95],
        'avif_quality' => [25, 90],
        'max_width' => [320, 3840],
        'max_source_mb' => [1, 50],
        'cache_max_mb' => [16, 10240],
        'cache_ttl_days' => [1, 365],
    ];

    public const CACHE_RANGES = [
        'assets_ttl' => [60, self::MAX_TTL_SECONDS],
        'images_ttl' => [60, self::MAX_TTL_SECONDS],
    ];

    public const IMAGE_BOOLS = ['enabled', 'webp', 'avif', 'resize'];
    public const CACHE_BOOLS = ['enabled', 'immutable_hashed', 'html_no_cache'];

    /**
     * @return array{images: array<string, mixed>, static_cache: array<string, mixed>}
     */
    public static function defaults(): array
    {
        return [
            'images' => [
                'enabled' => false,
                'webp' => true,
                'avif' => false,
                'webp_quality' => 80,
                'avif_quality' => 55,
                'max_width' => 2560,
                'resize' => true,
                'max_source_mb' => 15,
                'cache_max_mb' => 512,
                'cache_ttl_days' => 30,
            ],
            'static_cache' => [
                'enabled' => false,
                'assets_ttl' => 604800,
                'images_ttl' => 2592000,
                'immutable_hashed' => true,
                'html_no_cache' => false,
            ],
        ];
    }

    /**
     * Stored JSON (possibly partial or malformed) merged with defaults and clamped. Never throws.
     *
     * @return array{images: array<string, mixed>, static_cache: array<string, mixed>}
     */
    public static function normalize(mixed $stored): array
    {
        if (is_string($stored)) {
            $stored = json_decode($stored, true);
        }
        $stored = is_array($stored) ? $stored : [];
        $out = self::defaults();

        foreach (['images', 'static_cache'] as $section) {
            $src = is_array($stored[$section] ?? null) ? $stored[$section] : [];
            foreach ($out[$section] as $key => $default) {
                if (!array_key_exists($key, $src)) {
                    continue;
                }
                $v = $src[$key];
                if (is_bool($default)) {
                    $out[$section][$key] = self::toBool($v) ?? $default;
                } elseif (is_numeric($v)) {
                    $out[$section][$key] = self::clamp($section, $key, (int) $v);
                }
            }
        }
        if ($out['images']['enabled'] && !$out['images']['webp'] && !$out['images']['avif']) {
            $out['images']['enabled'] = false;
        }

        return $out;
    }

    /**
     * Apply a partial patch on top of the current settings. Unknown keys are rejected.
     *
     * @param array<string, mixed> $current
     * @param array<mixed> $patch
     *
     * @return array{settings: array<string, mixed>, error: ?string, field: ?string}
     */
    public static function apply(array $current, array $patch): array
    {
        $current = self::normalize($current);
        if ($patch === [] || array_is_list($patch)) {
            return ['settings' => $current, 'error' => 'Invalid payload', 'field' => null];
        }
        foreach (array_keys($patch) as $section) {
            if ($section !== 'images' && $section !== 'static_cache') {
                return ['settings' => $current, 'error' => 'Unknown field: ' . (string) $section, 'field' => (string) $section];
            }
        }

        foreach (['images', 'static_cache'] as $section) {
            if (!array_key_exists($section, $patch)) {
                continue;
            }
            $part = $patch[$section];
            if (!is_array($part) || ($part !== [] && array_is_list($part))) {
                return ['settings' => $current, 'error' => 'Invalid ' . $section, 'field' => $section];
            }
            $bools = $section === 'images' ? self::IMAGE_BOOLS : self::CACHE_BOOLS;
            $ranges = $section === 'images' ? self::IMAGE_RANGES : self::CACHE_RANGES;
            foreach ($part as $key => $v) {
                $field = $section . '.' . (string) $key;
                if (in_array($key, $bools, true)) {
                    $b = self::toBool($v);
                    if ($b === null) {
                        return ['settings' => $current, 'error' => 'Invalid value for ' . $field, 'field' => $field];
                    }
                    $current[$section][$key] = $b;
                } elseif (isset($ranges[$key])) {
                    if (!is_int($v) && !(is_string($v) && preg_match('/^-?\d+$/', $v) === 1) && !(is_float($v) && floor($v) === $v)) {
                        return ['settings' => $current, 'error' => 'Invalid value for ' . $field, 'field' => $field];
                    }
                    $n = (int) $v;
                    [$min, $max] = $ranges[$key];
                    if ($section === 'images' && $key === 'max_width' && $n === 0) {
                        $current[$section][$key] = 0;
                        continue;
                    }
                    if ($n < $min || $n > $max) {
                        return ['settings' => $current, 'error' => sprintf('%s must be between %d and %d', $field, $min, $max), 'field' => $field];
                    }
                    $current[$section][$key] = $n;
                } else {
                    return ['settings' => $current, 'error' => 'Unknown field: ' . $field, 'field' => $field];
                }
            }
        }

        if ($current['images']['enabled'] && !$current['images']['webp'] && !$current['images']['avif']) {
            return ['settings' => $current, 'error' => 'Enable WebP or AVIF to turn on image optimization', 'field' => 'images.enabled'];
        }

        return ['settings' => $current, 'error' => null, 'field' => null];
    }

    private static function clamp(string $section, string $key, int $n): int
    {
        $ranges = $section === 'images' ? self::IMAGE_RANGES : self::CACHE_RANGES;
        if ($section === 'images' && $key === 'max_width' && $n <= 0) {
            return 0;
        }
        if (!isset($ranges[$key])) {
            return $n;
        }
        [$min, $max] = $ranges[$key];

        return max($min, min($max, $n));
    }

    private static function toBool(mixed $v): ?bool
    {
        if (is_bool($v)) {
            return $v;
        }
        if ($v === 0 || $v === 1 || $v === '0' || $v === '1') {
            return (bool) (int) $v;
        }

        return null;
    }
}
