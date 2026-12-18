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

namespace App\Services\Server;

use App\Chat\Spell;

/**
 * Crash policy of a server: each setting is taken from the server when it is set
 * there, otherwise from its spell, otherwise from the default.
 */
final class CrashPolicy
{
    /** Column => type of every policy setting, on both spells and servers. */
    public const FIELDS = [
        'crash_auto_restart' => 'bool',
        'crash_max_restarts' => 'int',
        'crash_window_seconds' => 'int',
        'crash_cooldown_seconds' => 'int',
        'crash_alert_enabled' => 'bool',
    ];

    /** Allowed range of the integer settings. */
    public const LIMITS = [
        'crash_max_restarts' => [0, 1000],
        'crash_window_seconds' => [0, 604800],
        'crash_cooldown_seconds' => [0, 604800],
    ];

    /** Values used when neither the server nor its spell sets one (null: the node default). */
    public const DEFAULTS = [
        'crash_auto_restart' => true,
        'crash_max_restarts' => null,
        'crash_window_seconds' => null,
        'crash_cooldown_seconds' => null,
        'crash_alert_enabled' => true,
    ];

    /**
     * Validates the policy settings present in $input (keyed by column) and returns
     * them as database values. null clears a setting so it is inherited again.
     *
     * @throws \InvalidArgumentException when a value has the wrong type or range
     *
     * @return array<string, int|null>
     */
    public static function normalize(array $input): array
    {
        $out = [];
        foreach (self::FIELDS as $field => $type) {
            if (!array_key_exists($field, $input)) {
                continue;
            }
            $value = $input[$field];
            if ($value === null || $value === '') {
                $out[$field] = null;
                continue;
            }
            if ($type === 'bool') {
                if (!is_bool($value) && !in_array($value, [0, 1, '0', '1'], true)) {
                    throw new \InvalidArgumentException("$field must be a boolean or null");
                }
                $out[$field] = (int) (bool) $value;
                continue;
            }
            $int = is_bool($value) ? false : filter_var($value, FILTER_VALIDATE_INT);
            if ($int === false) {
                throw new \InvalidArgumentException("$field must be a whole number or null");
            }
            [$min, $max] = self::LIMITS[$field];
            if ($int < $min || $int > $max) {
                throw new \InvalidArgumentException("$field must be between $min and $max");
            }
            $out[$field] = $int;
        }

        return $out;
    }

    /**
     * Resolves the effective policy of a server.
     *
     * @param array<string, mixed> $server server row
     * @param array<string, mixed>|null $spell spell row (loaded from the server when null)
     *
     * @return array{values: array<string, bool|int|null>, sources: array<string, string>, server: array<string, bool|int|null>, spell: array<string, bool|int|null>}
     */
    public static function resolve(array $server, ?array $spell = null): array
    {
        if ($spell === null && isset($server['spell_id'])) {
            $spell = Spell::getSpellById((int) $server['spell_id']) ?: null;
        }
        $values = [];
        $sources = [];
        $serverValues = [];
        $spellValues = [];
        foreach (self::FIELDS as $field => $type) {
            $serverValues[$field] = self::cast($server[$field] ?? null, $type);
            $spellValues[$field] = self::cast($spell[$field] ?? null, $type);
            if ($serverValues[$field] !== null) {
                $values[$field] = $serverValues[$field];
                $sources[$field] = 'server';
            } elseif ($spellValues[$field] !== null) {
                $values[$field] = $spellValues[$field];
                $sources[$field] = 'spell';
            } else {
                $values[$field] = self::DEFAULTS[$field];
                $sources[$field] = 'default';
            }
        }

        return ['values' => $values, 'sources' => $sources, 'server' => $serverValues, 'spell' => $spellValues];
    }

    /** Whether Wings restarts the server automatically after a crash. */
    public static function autoRestart(array $server, ?array $spell = null): bool
    {
        return (bool) self::resolve($server, $spell)['values']['crash_auto_restart'];
    }

    /** Whether a crash raises an inbox alert for the server owner. */
    public static function alertEnabled(array $server, ?array $spell = null): bool
    {
        return (bool) self::resolve($server, $spell)['values']['crash_alert_enabled'];
    }

    /**
     * Restart limits for the Wings server configuration, or null when every limit
     * uses the node default (so the payload stays as it was).
     *
     * @param array<string, bool|int|null> $values resolved values
     *
     * @return array<string, int>|null
     */
    public static function forWings(array $values): ?array
    {
        $out = [];
        foreach (['crash_max_restarts' => 'max_restarts', 'crash_window_seconds' => 'window_seconds', 'crash_cooldown_seconds' => 'cooldown_seconds'] as $field => $key) {
            if (isset($values[$field]) && is_int($values[$field])) {
                $out[$key] = $values[$field];
            }
        }

        return $out === [] ? null : $out;
    }

    /**
     * Adds crash_detection_enabled and, when any limit is set, crash_policy to a
     * Wings server configuration.
     *
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $server
     *
     * @return array<string, mixed>
     */
    public static function applyToWingsPayload(array $payload, array $server, ?array $spell = null): array
    {
        $values = self::resolve($server, $spell)['values'];
        $payload['crash_detection_enabled'] = (bool) $values['crash_auto_restart'];
        $limits = self::forWings($values);
        if ($limits !== null) {
            $payload['crash_policy'] = $limits;
        }

        return $payload;
    }

    /** Public form of resolved values: column names without the crash_ prefix. */
    public static function publicKeys(array $values): array
    {
        $out = [];
        foreach ($values as $field => $value) {
            $out[substr($field, 6)] = $value;
        }

        return $out;
    }

    private static function cast(mixed $value, string $type): bool | int | null
    {
        if ($value === null || $value === '') {
            return null;
        }

        return $type === 'bool' ? (bool) (int) $value : (int) $value;
    }
}
