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

namespace App\Services\Spells;

use App\Chat\SpellConfigurationOverride;

/**
 * Applies spell configurations (scoped overrides) on top of a spell for one server.
 *
 * A configuration matches a server when every scope list it sets (realms, spells, locations,
 * nodes) contains the server's value; empty lists match everything. Matching configurations
 * are applied by priority, lowest first, then by ID, so the result is always the same and a
 * higher priority wins. JSON overrides (config files, startup detection, logs) are merged key by
 * key into the spell's own JSON; a key set to null removes it. Lists and plain values replace.
 */
final class SpellConfigurationResolver
{
    /** Spell columns holding JSON that overrides are merged into. */
    public const MERGED_FIELDS = ['config_files', 'config_startup', 'config_logs'];

    /**
     * The values a configuration is matched against.
     *
     * @param array<string, mixed> $server
     * @param array<string, mixed>|null $node
     * @param array<string, mixed>|null $spell
     *
     * @return array{realm_id: int, spell_id: int, location_id: int, node_id: int}
     */
    public static function context(array $server, ?array $node, ?array $spell = null): array
    {
        return [
            'realm_id' => (int) ($spell['realm_id'] ?? $server['realms_id'] ?? 0),
            'spell_id' => (int) ($server['spell_id'] ?? $spell['id'] ?? 0),
            'location_id' => (int) ($node['location_id'] ?? 0),
            'node_id' => (int) ($server['node_id'] ?? $node['id'] ?? 0),
        ];
    }

    /**
     * @param array<string, mixed> $config decoded configuration
     * @param array{realm_id?: int, spell_id?: int, location_id?: int, node_id?: int} $context
     */
    public static function matches(array $config, array $context): bool
    {
        if (empty($config['enabled'])) {
            return false;
        }
        $map = ['realm_ids' => 'realm_id', 'spell_ids' => 'spell_id', 'location_ids' => 'location_id', 'node_ids' => 'node_id'];
        foreach ($map as $field => $key) {
            $ids = SpellConfigurationOverride::idList($config[$field] ?? []);
            if ($ids !== [] && !in_array((int) ($context[$key] ?? 0), $ids, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Matching configurations in the order they are applied.
     *
     * @param list<array<string, mixed>> $configs
     * @param array{realm_id?: int, spell_id?: int, location_id?: int, node_id?: int} $context
     *
     * @return list<array<string, mixed>>
     */
    public static function matching(array $configs, array $context): array
    {
        $matched = array_values(array_filter($configs, static fn (array $c): bool => self::matches($c, $context)));
        usort($matched, static function (array $a, array $b): int {
            return [(int) ($a['priority'] ?? 0), (int) ($a['id'] ?? 0)] <=> [(int) ($b['priority'] ?? 0), (int) ($b['id'] ?? 0)];
        });

        return $matched;
    }

    /**
     * Apply configurations to a spell row. With no configurations the spell is returned unchanged.
     *
     * @param array<string, mixed> $spell spell row (JSON columns as strings)
     * @param list<array<string, mixed>> $configs matching configurations, in order
     *
     * @return array{spell: array<string, mixed>, environment: array<string, string>, startup: string|null, docker_image: string|null, applied: list<array{id: int, uuid: string, name: string, priority: int}>}
     */
    public static function apply(array $spell, array $configs): array
    {
        $environment = [];
        $startup = null;
        $dockerImage = null;
        $applied = [];

        foreach ($configs as $config) {
            foreach (self::MERGED_FIELDS as $field) {
                $override = $config[$field] ?? null;
                if ($override === null) {
                    continue;
                }
                $base = self::decodeJson($spell[$field] ?? null);
                $spell[$field] = self::encodeJson(self::mergeJson($base, $override));
            }
            if (is_string($config['config_stop'] ?? null) && $config['config_stop'] !== '') {
                $spell['config_stop'] = $config['config_stop'];
            }
            $features = $config['features_override'] ?? null;
            if (is_array($features)) {
                $spell['features'] = self::encodeJson(array_values($features));
            }
            if (is_string($config['startup_override'] ?? null) && trim($config['startup_override']) !== '') {
                $startup = $config['startup_override'];
            }
            if (is_string($config['docker_image_override'] ?? null) && trim($config['docker_image_override']) !== '') {
                $dockerImage = trim($config['docker_image_override']);
            }
            $env = $config['environment_overrides'] ?? null;
            if (is_object($env) || is_array($env)) {
                foreach ((array) $env as $key => $value) {
                    if (!is_string($key) || $key === '') {
                        continue;
                    }
                    if ($value === null) {
                        unset($environment[$key]);
                    } elseif (is_scalar($value)) {
                        $environment[$key] = is_bool($value) ? ($value ? '1' : '0') : (string) $value;
                    }
                }
            }
            $applied[] = [
                'id' => (int) ($config['id'] ?? 0),
                'uuid' => (string) ($config['uuid'] ?? ''),
                'name' => (string) ($config['name'] ?? ''),
                'priority' => (int) ($config['priority'] ?? 0),
            ];
        }

        return [
            'spell' => $spell,
            'environment' => $environment,
            'startup' => $startup,
            'docker_image' => $dockerImage,
            'applied' => $applied,
        ];
    }

    /**
     * Resolve everything that applies to one server.
     *
     * @param array<string, mixed> $spell resolved spell row
     * @param array<string, mixed> $server
     * @param array<string, mixed>|null $node
     * @param list<array<string, mixed>>|null $configs enabled configurations (loaded when null)
     *
     * @return array{spell: array<string, mixed>, environment: array<string, string>, startup: string|null, docker_image: string|null, applied: list<array{id: int, uuid: string, name: string, priority: int}>}
     */
    public static function forServer(array $spell, array $server, ?array $node, ?array $configs = null): array
    {
        $configs ??= SpellConfigurationOverride::enabled();
        if ($configs === []) {
            return self::apply($spell, []);
        }

        return self::apply($spell, self::matching($configs, self::context($server, $node, $spell)));
    }

    /**
     * Merge JSON values: objects are merged key by key (null removes a key), anything else replaces.
     */
    public static function mergeJson(mixed $base, mixed $override): mixed
    {
        if (!is_object($override)) {
            return $override;
        }
        if (is_array($base) && $base === []) {
            $base = new \stdClass();
        }
        if (!is_object($base)) {
            $base = new \stdClass();
        }
        $result = clone $base;
        foreach (get_object_vars($override) as $key => $value) {
            if ($value === null) {
                unset($result->{$key});
                continue;
            }
            $result->{$key} = property_exists($result, (string) $key) ? self::mergeJson($result->{$key}, $value) : self::mergeJson(null, $value);
        }

        return $result;
    }

    public static function decodeJson(mixed $value): mixed
    {
        if (is_object($value) || is_array($value)) {
            return json_decode((string) json_encode($value));
        }
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        $decoded = json_decode($value);

        return json_last_error() === JSON_ERROR_NONE ? $decoded : null;
    }

    private static function encodeJson(mixed $value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
