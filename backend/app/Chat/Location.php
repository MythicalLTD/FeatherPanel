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

class Location
{
    private static string $table = 'featherpanel_locations';

    public const DEFAULT_TYPE = 'game';

    /** @var list<string> */
    public const TYPES = ['game', 'vps', 'web'];

    /** @var list<string> */
    public const CREATE_FIELDS = ['name', 'description', 'flag_code', 'latitude', 'longitude', 'type'];

    /**
     * Build the insert row for create() without touching the database.
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public static function buildCreateInsert(array $data): array
    {
        $insert = [];
        foreach (self::CREATE_FIELDS as $field) {
            $insert[$field] = $data[$field] ?? null;
        }
        if (empty($insert['type'])) {
            $insert['type'] = self::DEFAULT_TYPE;
        }

        return $insert;
    }

    /**
     * Whether a location type filter value is allowed.
     */
    public static function isValidType(?string $type): bool
    {
        return $type !== null && $type !== '' && in_array($type, self::TYPES, true);
    }

    public static function getAll(?string $search = null, int $limit = 10, int $offset = 0, ?string $type = null): array
    {
        $pdo = Database::getPdoConnection();
        $conditions = [];
        $params = [];

        if ($search !== null) {
            $conditions[] = '(name LIKE :search OR description LIKE :search)';
            $params['search'] = '%' . $search . '%';
        }
        if (self::isValidType($type)) {
            $conditions[] = 'type = :loc_type';
            $params['loc_type'] = $type;
        }

        $sql = 'SELECT * FROM ' . self::$table;
        if (!empty($conditions)) {
            $sql .= ' WHERE ' . implode(' AND ', $conditions);
        }

        $sql .= ' LIMIT :limit OFFSET :offset';
        $stmt = $pdo->prepare($sql);
        if (!empty($params)) {
            foreach ($params as $key => $value) {
                $stmt->bindValue($key, $value);
            }
        }
        $stmt->bindValue('limit', $limit, \PDO::PARAM_INT);
        $stmt->bindValue('offset', $offset, \PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    public static function getById(int $id): ?array
    {
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('SELECT * FROM ' . self::$table . ' WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $id]);

        return $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * Fetch locations by IDs, keyed by id.
     *
     * @param int[] $ids
     *
     * @return array<int, array>
     */
    public static function getByIds(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }

        $pdo = Database::getPdoConnection();
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare('SELECT * FROM ' . self::$table . ' WHERE id IN (' . $placeholders . ')');
        $stmt->execute($ids);

        $map = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $map[(int) $row['id']] = $row;
        }

        return $map;
    }

    public static function getByName(string $name): ?array
    {
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('SELECT * FROM ' . self::$table . ' WHERE name = :name LIMIT 1');
        $stmt->execute(['name' => $name]);

        return $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
    }

    public static function getCount(?string $search = null, ?string $type = null): int
    {
        $pdo = Database::getPdoConnection();
        $conditions = [];
        $params = [];

        if ($search !== null) {
            $conditions[] = '(name LIKE :search OR description LIKE :search)';
            $params['search'] = '%' . $search . '%';
        }
        if (self::isValidType($type)) {
            $conditions[] = 'type = :loc_type';
            $params['loc_type'] = $type;
        }

        $sql = 'SELECT COUNT(*) FROM ' . self::$table;
        if (!empty($conditions)) {
            $sql .= ' WHERE ' . implode(' AND ', $conditions);
        }

        $stmt = $pdo->prepare($sql);
        if (!empty($params)) {
            $stmt->execute($params);
        } else {
            $stmt->execute();
        }

        return (int) $stmt->fetchColumn();
    }

    public static function create(array $data): int | false
    {
        $insert = self::buildCreateInsert($data);
        $fields = array_keys($insert);

        // Handle optional ID for migrations
        $hasId = isset($data['id']) && is_int($data['id']) && $data['id'] > 0;
        if ($hasId) {
            $insert['id'] = $data['id'];
            $fields[] = 'id';
        }

        $pdo = Database::getPdoConnection();
        $fieldList = '`' . implode('`, `', $fields) . '`';
        $placeholders = ':' . implode(', :', $fields);
        $sql = 'INSERT INTO ' . self::$table . ' (' . $fieldList . ') VALUES (' . $placeholders . ')';
        $stmt = $pdo->prepare($sql);
        if ($stmt->execute($insert)) {
            return $hasId ? $insert['id'] : (int) $pdo->lastInsertId();
        }

        return false;
    }

    public static function update(int $id, array $data): bool
    {
        $fields = ['name', 'description', 'flag_code', 'latitude', 'longitude', 'type'];
        $set = [];
        $params = ['id' => $id];
        foreach ($fields as $field) {
            if (array_key_exists($field, $data)) {
                $set[] = "`$field` = :$field";
                $params[$field] = $data[$field];
            }
        }
        if (empty($set)) {
            return false;
        }
        $sql = 'UPDATE ' . self::$table . ' SET ' . implode(', ', $set) . ' WHERE id = :id';
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare($sql);

        return $stmt->execute($params);
    }

    public static function delete(int $id): bool
    {
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('DELETE FROM ' . self::$table . ' WHERE id = :id');

        return $stmt->execute(['id' => $id]);
    }
}
