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

/**
 * A spell and its variables reduced to plain data, so two versions can be hashed and compared
 * no matter how the JSON columns were encoded. Snapshots are stored with every spell revision.
 */
class SpellSnapshot
{
    /** Fields an update from the catalog or update URL may change. Name, author and links stay local. */
    public const UPDATE_FIELDS = [
        'description',
        'startup',
        'docker_images',
        'default_docker_image',
        'features',
        'file_denylist',
        'config_files',
        'config_startup',
        'config_logs',
        'config_stop',
        'script_container',
        'script_entry',
        'script_is_privileged',
        'script_install',
        'force_outgoing_ip',
    ];

    /**
     * Local links to another spell (inheritance). Kept in revisions and restored by a rollback,
     * never changed by an upstream update. Older revisions do not have them.
     */
    public const INHERITANCE_FIELDS = [
        'config_from',
        'copy_script_from',
    ];

    /** Every field a snapshot keeps (a rollback restores all of them). */
    public const SPELL_FIELDS = [
        'name',
        'author',
        'update_url',
        ...self::UPDATE_FIELDS,
        ...self::INHERITANCE_FIELDS,
    ];

    public const VARIABLE_FIELDS = [
        'name',
        'description',
        'default_value',
        'user_viewable',
        'user_editable',
        'rules',
        'field_type',
    ];

    private const JSON_FIELDS = ['docker_images', 'features', 'file_denylist', 'config_files', 'config_startup', 'config_logs'];
    private const BOOL_FIELDS = ['script_is_privileged', 'force_outgoing_ip'];

    /**
     * Build a snapshot from a spell row and its variable rows (as stored in the database).
     *
     * @param array<string, mixed> $spell
     * @param list<array<string, mixed>> $variables
     *
     * @return array{spell: array<string, mixed>, variables: list<array<string, mixed>>}
     */
    public static function fromRows(array $spell, array $variables): array
    {
        $data = [];
        foreach (self::SPELL_FIELDS as $field) {
            if (in_array($field, self::INHERITANCE_FIELDS, true) && !array_key_exists($field, $spell)) {
                // Snapshots built from an egg file carry no local links: leave them out so they
                // are neither compared nor restored.
                continue;
            }
            $data[$field] = self::normalizeField($field, $spell[$field] ?? null);
        }

        return ['spell' => $data, 'variables' => self::normalizeVariables($variables)];
    }

    /**
     * @param array<int|string, mixed> $variables
     *
     * @return list<array<string, mixed>>
     */
    public static function normalizeVariables(array $variables): array
    {
        $result = [];
        $seen = [];
        foreach ($variables as $variable) {
            if (!is_array($variable)) {
                continue;
            }
            $env = trim((string) ($variable['env_variable'] ?? ''));
            if ($env === '' || isset($seen[$env])) {
                continue;
            }
            $seen[$env] = true;
            $result[] = [
                'env_variable' => $env,
                'name' => trim((string) ($variable['name'] ?? $env)),
                'description' => (string) ($variable['description'] ?? ''),
                'default_value' => (string) ($variable['default_value'] ?? ''),
                'user_viewable' => filter_var($variable['user_viewable'] ?? false, FILTER_VALIDATE_BOOLEAN),
                'user_editable' => filter_var($variable['user_editable'] ?? false, FILTER_VALIDATE_BOOLEAN),
                'rules' => (string) ($variable['rules'] ?? ''),
                'field_type' => self::fieldType($variable['field_type'] ?? null),
            ];
        }

        return $result;
    }

    public static function normalizeField(string $field, mixed $value): mixed
    {
        if (in_array($field, self::BOOL_FIELDS, true)) {
            return filter_var($value ?? false, FILTER_VALIDATE_BOOLEAN);
        }
        if (in_array($field, self::JSON_FIELDS, true)) {
            return self::decodeJson($value);
        }
        if (in_array($field, self::INHERITANCE_FIELDS, true)) {
            return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
        }
        if ($value === null) {
            return null;
        }
        $value = is_scalar($value) ? (string) $value : json_encode($value, JSON_UNESCAPED_SLASHES);

        return $value === '' ? null : $value;
    }

    /**
     * Value as the spells table stores it.
     */
    public static function toColumn(string $field, mixed $value): mixed
    {
        if (in_array($field, self::BOOL_FIELDS, true)) {
            return $value ? 1 : 0;
        }
        if (in_array($field, self::JSON_FIELDS, true)) {
            if ($value === null || $value === []) {
                return null;
            }

            return json_encode($value, JSON_UNESCAPED_SLASHES);
        }

        return $value;
    }

    /**
     * Stable hash of the whole snapshot, or only of the fields an update may change.
     */
    public static function hash(array $snapshot, bool $updatableOnly = false): string
    {
        $spell = $snapshot['spell'] ?? [];
        if ($updatableOnly) {
            $spell = array_intersect_key($spell, array_flip(self::UPDATE_FIELDS));
        }
        $variables = self::indexVariables($snapshot['variables'] ?? []);
        ksort($variables);
        $payload = ['spell' => self::sortKeys($spell), 'variables' => array_values($variables)];

        return hash('sha256', (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /**
     * Field by field differences from one snapshot to another.
     *
     * @return array{
     *     fields: list<array{field: string, before: mixed, after: mixed}>,
     *     variables: array{added: list<array<string, mixed>>, removed: list<array<string, mixed>>, changed: list<array{env_variable: string, name: string, changes: array<string, array{before: mixed, after: mixed}>}>}
     * }
     */
    public static function diff(array $from, array $to, bool $updatableOnly = false): array
    {
        $fields = [];
        $names = $updatableOnly ? self::UPDATE_FIELDS : self::SPELL_FIELDS;
        foreach ($names as $field) {
            if (
                in_array($field, self::INHERITANCE_FIELDS, true)
                && (!array_key_exists($field, $from['spell'] ?? []) || !array_key_exists($field, $to['spell'] ?? []))
            ) {
                // One side predates inheritance tracking (or comes from an egg file).
                continue;
            }
            $before = $from['spell'][$field] ?? null;
            $after = $to['spell'][$field] ?? null;
            if (self::canonical($before) !== self::canonical($after)) {
                $fields[] = ['field' => $field, 'before' => $before, 'after' => $after];
            }
        }

        $old = self::indexVariables($from['variables'] ?? []);
        $new = self::indexVariables($to['variables'] ?? []);
        $added = [];
        $removed = [];
        $changed = [];
        foreach ($new as $env => $variable) {
            if (!isset($old[$env])) {
                $added[] = $variable;
                continue;
            }
            $changes = [];
            foreach (self::VARIABLE_FIELDS as $field) {
                if (($old[$env][$field] ?? null) !== ($variable[$field] ?? null)) {
                    $changes[$field] = ['before' => $old[$env][$field] ?? null, 'after' => $variable[$field] ?? null];
                }
            }
            if ($changes !== []) {
                $changed[] = ['env_variable' => $env, 'name' => (string) $variable['name'], 'changes' => $changes];
            }
        }
        foreach ($old as $env => $variable) {
            if (!isset($new[$env])) {
                $removed[] = $variable;
            }
        }

        return ['fields' => $fields, 'variables' => ['added' => $added, 'removed' => $removed, 'changed' => $changed]];
    }

    public static function isEmptyDiff(array $diff): bool
    {
        return $diff['fields'] === []
            && $diff['variables']['added'] === []
            && $diff['variables']['removed'] === []
            && $diff['variables']['changed'] === [];
    }

    /**
     * Short human summary such as "startup, docker images, 2 variables added".
     */
    public static function summarize(array $diff): string
    {
        $parts = array_map(static fn (array $f): string => str_replace('_', ' ', $f['field']), $diff['fields']);
        foreach (['added', 'removed', 'changed'] as $kind) {
            $count = count($diff['variables'][$kind]);
            if ($count > 0) {
                $parts[] = $count . ' variable' . ($count === 1 ? '' : 's') . ' ' . $kind;
            }
        }

        return $parts === [] ? 'no changes' : implode(', ', $parts);
    }

    /**
     * @param list<array<string, mixed>> $variables
     *
     * @return array<string, array<string, mixed>>
     */
    public static function indexVariables(array $variables): array
    {
        $result = [];
        foreach ($variables as $variable) {
            $env = (string) ($variable['env_variable'] ?? '');
            if ($env !== '' && !isset($result[$env])) {
                $result[$env] = $variable;
            }
        }

        return $result;
    }

    private static function fieldType(mixed $type): string
    {
        $type = is_string($type) ? strtolower(trim($type)) : '';

        return in_array($type, ['text', 'number', 'boolean', 'select', 'textarea'], true) ? $type : 'text';
    }

    private static function decodeJson(mixed $value): mixed
    {
        for ($depth = 0; $depth < 3 && is_string($value); ++$depth) {
            if (trim($value) === '') {
                return null;
            }
            $decoded = json_decode($value, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                return $value;
            }
            $value = $decoded;
        }
        if (is_object($value)) {
            $value = json_decode((string) json_encode($value), true);
        }

        return $value === [] ? null : $value;
    }

    private static function canonical(mixed $value): string
    {
        return (string) json_encode(is_array($value) ? self::sortKeys($value) : $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private static function sortKeys(array $value): array
    {
        if (!array_is_list($value)) {
            ksort($value);
        }
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = self::sortKeys($item);
            }
        }

        return $value;
    }
}
