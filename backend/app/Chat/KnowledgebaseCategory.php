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

/**
 * KnowledgebaseCategory service/model for CRUD operations on the featherpanel_knowledgebase_categories table.
 */
class KnowledgebaseCategory
{
    private static string $table = 'featherpanel_knowledgebase_categories';

    /** @var list<string> */
    public const REQUIRED_CREATE_FIELDS = ['name', 'slug', 'icon'];

    /**
     * Get the name of the table.
     */
    public static function getTableName(): string
    {
        return self::$table;
    }

    /**
     * Return the first missing required create field, or null when complete.
     *
     * @param array<string, mixed> $data
     */
    public static function missingRequiredCreateField(array $data): ?string
    {
        foreach (self::REQUIRED_CREATE_FIELDS as $field) {
            if (!isset($data[$field]) || trim((string) $data[$field]) === '') {
                return $field;
            }
        }

        return null;
    }

    /**
     * Normalize create payload fields without touching the database.
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public static function normalizeInsertRow(array $data): array
    {
        $fields = ['name', 'slug', 'icon', 'description', 'position'];
        $insert = [];
        foreach ($fields as $field) {
            if ($field === 'position') {
                $insert[$field] = isset($data[$field]) && is_numeric($data[$field]) ? (int) $data[$field] : 0;
            } else {
                $insert[$field] = $data[$field] ?? null;
            }
        }

        return $insert;
    }

    /**
     * Get all categories with optional search and pagination.
     *
     * @param string|null $search Search term
     * @param int $limit Number of records per page
     * @param int $offset Offset for pagination
     *
     * @return array Array of categories
     */
    public static function getAll(?string $search = null, int $limit = 10, int $offset = 0): array
    {
        $pdo = Database::getPdoConnection();
        $sql = 'SELECT * FROM ' . self::$table;
        $params = [];

        if ($search !== null && trim($search) !== '') {
            $sql .= ' WHERE name LIKE :search OR description LIKE :search OR slug LIKE :search';
            $params['search'] = '%' . $search . '%';
        }

        $sql .= ' ORDER BY position ASC, created_at DESC LIMIT :limit OFFSET :offset';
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

    /**
     * Get category by ID.
     *
     * @param int $id Category ID
     *
     * @return array|null Category data or null if not found
     */
    public static function getById(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }

        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('SELECT * FROM ' . self::$table . ' WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $id]);

        return $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * Get category by slug.
     *
     * @param string $slug Category slug
     *
     * @return array|null Category data or null if not found
     */
    public static function getBySlug(string $slug): ?array
    {
        if (trim($slug) === '') {
            return null;
        }

        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('SELECT * FROM ' . self::$table . ' WHERE slug = :slug LIMIT 1');
        $stmt->execute(['slug' => $slug]);

        return $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * Get count of categories.
     *
     * @param string|null $search Search term
     *
     * @return int Count of categories
     */
    public static function getCount(?string $search = null): int
    {
        $pdo = Database::getPdoConnection();
        $sql = 'SELECT COUNT(*) FROM ' . self::$table;
        $params = [];

        if ($search !== null && trim($search) !== '') {
            $sql .= ' WHERE name LIKE :search OR description LIKE :search OR slug LIKE :search';
            $params['search'] = '%' . $search . '%';
        }

        $stmt = $pdo->prepare($sql);
        if (!empty($params)) {
            $stmt->execute($params);
        } else {
            $stmt->execute();
        }

        return (int) $stmt->fetchColumn();
    }

    /**
     * Create a new category.
     *
     * @param array $data Category data
     *
     * @return int|false The new category's ID or false on failure
     */
    public static function create(array $data): int | false
    {
        $missing = self::missingRequiredCreateField($data);
        if ($missing !== null) {
            App::getInstance(true)->getLogger()->error("Missing required field: $missing");

            return false;
        }

        $insert = self::normalizeInsertRow($data);
        $fields = array_keys($insert);

        $pdo = Database::getPdoConnection();
        $fieldList = '`' . implode('`, `', $fields) . '`';
        $placeholders = ':' . implode(', :', $fields);
        $sql = 'INSERT INTO ' . self::$table . ' (' . $fieldList . ') VALUES (' . $placeholders . ')';
        $stmt = $pdo->prepare($sql);

        if ($stmt->execute($insert)) {
            return (int) $pdo->lastInsertId();
        }

        return false;
    }

    /**
     * Update a category by ID.
     *
     * @param int $id Category ID
     * @param array $data Fields to update
     *
     * @return bool True on success, false on failure
     */
    public static function update(int $id, array $data): bool
    {
        if ($id <= 0) {
            return false;
        }

        if (empty($data)) {
            return false;
        }

        $fields = ['name', 'slug', 'icon', 'description', 'position'];
        $set = [];
        $params = ['id' => $id];

        foreach ($fields as $field) {
            if (array_key_exists($field, $data)) {
                if ($field === 'position') {
                    $params[$field] = is_numeric($data[$field]) ? (int) $data[$field] : 0;
                } else {
                    $params[$field] = $data[$field];
                }
                $set[] = "`$field` = :$field";
            }
        }

        if (empty($set)) {
            return false;
        }

        $pdo = Database::getPdoConnection();
        $sql = 'UPDATE ' . self::$table . ' SET ' . implode(', ', $set) . ' WHERE id = :id';
        $stmt = $pdo->prepare($sql);

        return $stmt->execute($params);
    }

    /**
     * Delete a category by ID.
     *
     * @param int $id Category ID
     *
     * @return bool True on success, false on failure
     */
    public static function delete(int $id): bool
    {
        if ($id <= 0) {
            return false;
        }

        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('DELETE FROM ' . self::$table . ' WHERE id = :id');

        return $stmt->execute(['id' => $id]);
    }
}
