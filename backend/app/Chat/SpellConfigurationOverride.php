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

namespace App\Chat;

use App\App;
use App\Helpers\UUIDUtils;

/**
 * Spell configurations: scoped overrides applied on top of a spell for the servers they match.
 */
class SpellConfigurationOverride
{
    /** Scope columns, each a JSON list of IDs. An empty list matches everything. */
    public const SCOPE_FIELDS = ['realm_ids', 'spell_ids', 'location_ids', 'node_ids'];

    /** Override columns stored as JSON. */
    public const JSON_FIELDS = ['config_files', 'config_startup', 'config_logs', 'environment_overrides', 'features_override'];

    /** Plain text override columns. */
    public const TEXT_FIELDS = ['config_stop', 'startup_override', 'docker_image_override'];

    private static string $table = 'featherpanel_spell_configurations';

    public static function getTableName(): string
    {
        return self::$table;
    }

    /**
     * Every configuration, lowest priority first.
     *
     * @return list<array<string, mixed>>
     */
    public static function all(): array
    {
        $stmt = Database::getPdoConnection()->query('SELECT * FROM ' . self::$table . ' ORDER BY priority ASC, id ASC');

        return array_map([self::class, 'decode'], $stmt ? $stmt->fetchAll(\PDO::FETCH_ASSOC) : []);
    }

    /**
     * Enabled configurations, lowest priority first. Returns an empty list when the table
     * is not there yet (panel updated but not migrated), so server configuration keeps working.
     *
     * @return list<array<string, mixed>>
     */
    public static function enabled(): array
    {
        try {
            $stmt = Database::getPdoConnection()->query('SELECT * FROM ' . self::$table . ' WHERE enabled = 1 ORDER BY priority ASC, id ASC');

            return array_map([self::class, 'decode'], $stmt ? $stmt->fetchAll(\PDO::FETCH_ASSOC) : []);
        } catch (\Throwable $e) {
            return [];
        }
    }

    public static function getById(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $stmt = Database::getPdoConnection()->prepare('SELECT * FROM ' . self::$table . ' WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row ? self::decode($row) : null;
    }

    /**
     * @param array<string, mixed> $data normalized values (see SpellConfigurationsController)
     */
    public static function create(array $data): int | false
    {
        $row = self::encode($data);
        $row['uuid'] = UUIDUtils::generateV4();
        $columns = array_keys($row);
        $sql = 'INSERT INTO ' . self::$table . ' (`' . implode('`, `', $columns) . '`) VALUES (:' . implode(', :', $columns) . ')';
        $pdo = Database::getPdoConnection();
        try {
            if ($pdo->prepare($sql)->execute($row)) {
                return (int) $pdo->lastInsertId();
            }
        } catch (\PDOException $e) {
            App::getInstance(true)->getLogger()->error('Failed to create spell configuration: ' . $e->getMessage());
        }

        return false;
    }

    /**
     * @param array<string, mixed> $data normalized values
     */
    public static function update(int $id, array $data): bool
    {
        $row = self::encode($data);
        if ($row === []) {
            return true;
        }
        $sets = [];
        foreach (array_keys($row) as $column) {
            $sets[] = '`' . $column . '` = :' . $column;
        }
        $row['id'] = $id;
        try {
            return Database::getPdoConnection()->prepare('UPDATE ' . self::$table . ' SET ' . implode(', ', $sets) . ' WHERE id = :id')->execute($row);
        } catch (\PDOException $e) {
            App::getInstance(true)->getLogger()->error('Failed to update spell configuration: ' . $e->getMessage());

            return false;
        }
    }

    public static function delete(int $id): bool
    {
        return Database::getPdoConnection()->prepare('DELETE FROM ' . self::$table . ' WHERE id = :id')->execute(['id' => $id]);
    }

    /**
     * Row with scope lists as int arrays, JSON overrides decoded and flags as booleans.
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    public static function decode(array $row): array
    {
        $row['id'] = (int) $row['id'];
        $row['priority'] = (int) ($row['priority'] ?? 0);
        $row['enabled'] = (int) ($row['enabled'] ?? 0) === 1;
        foreach (self::SCOPE_FIELDS as $field) {
            $row[$field] = self::idList($row[$field] ?? null);
        }
        foreach (self::JSON_FIELDS as $field) {
            $value = $row[$field] ?? null;
            if (is_string($value) && $value !== '') {
                $decoded = json_decode($value);
                $row[$field] = json_last_error() === JSON_ERROR_NONE ? $decoded : null;
            } else {
                $row[$field] = null;
            }
        }
        foreach (self::TEXT_FIELDS as $field) {
            $value = $row[$field] ?? null;
            $row[$field] = is_string($value) && $value !== '' ? $value : null;
        }

        return $row;
    }

    /**
     * Positive, unique, sorted IDs from a JSON string or array.
     *
     * @return list<int>
     */
    public static function idList(mixed $value): array
    {
        if (is_string($value)) {
            $value = $value === '' ? [] : json_decode($value, true);
        }
        if (!is_array($value)) {
            return [];
        }
        $ids = [];
        foreach ($value as $id) {
            if ((is_int($id) || (is_string($id) && ctype_digit($id))) && (int) $id > 0) {
                $ids[(int) $id] = true;
            }
        }
        $ids = array_keys($ids);
        sort($ids);

        return $ids;
    }

    /**
     * Columns for storage from normalized values. Only keys present in $data are written.
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private static function encode(array $data): array
    {
        $row = [];
        foreach (['name', 'description'] as $field) {
            if (array_key_exists($field, $data)) {
                $row[$field] = $data[$field];
            }
        }
        if (array_key_exists('priority', $data)) {
            $row['priority'] = (int) $data['priority'];
        }
        if (array_key_exists('enabled', $data)) {
            $row['enabled'] = $data['enabled'] ? 1 : 0;
        }
        foreach (self::SCOPE_FIELDS as $field) {
            if (array_key_exists($field, $data)) {
                $ids = self::idList($data[$field]);
                $row[$field] = $ids === [] ? null : json_encode($ids);
            }
        }
        foreach (self::JSON_FIELDS as $field) {
            if (array_key_exists($field, $data)) {
                $row[$field] = $data[$field] === null ? null : json_encode($data[$field], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }
        }
        foreach (self::TEXT_FIELDS as $field) {
            if (array_key_exists($field, $data)) {
                $value = $data[$field];
                $row[$field] = is_string($value) && trim($value) !== '' ? $value : null;
            }
        }

        return $row;
    }
}
