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

use App\Mail\MailTemplateHtml;
use App\Mail\MailTemplateComponents;

/**
 * MailComponent service/model for CRUD operations on featherpanel_mail_components.
 */
class MailComponent
{
    private static string $table = 'featherpanel_mail_components';

    public static function getTableName(): string
    {
        return self::$table;
    }

    public static function tableReady(): bool
    {
        try {
            return Database::tableExists(self::$table);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Insert built-in components when they are missing.
     */
    public static function ensureBuiltins(): void
    {
        if (!self::tableReady()) {
            return;
        }

        foreach (MailTemplateComponents::builtins() as $slug => $definition) {
            if (self::getBySlug($slug) !== null) {
                continue;
            }
            $blocks = $definition['blocks'];
            self::create([
                'name' => $definition['name'],
                'slug' => $slug,
                'description' => $definition['description'],
                'blocks' => self::encodeBlocks($blocks),
                'body' => MailTemplateHtml::compileFragment($blocks),
                'locked' => 'true',
            ]);
        }
    }

    /**
     * @param list<array<string, mixed>> $blocks
     */
    public static function encodeBlocks(array $blocks): string
    {
        $json = json_encode(array_values($blocks), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return is_string($json) ? $json : '[]';
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function decodeBlocks(string $json): array
    {
        if ($json === '') {
            return [];
        }
        $data = json_decode($json, true);
        if (!is_array($data)) {
            return [];
        }
        $blocks = [];
        foreach ($data as $block) {
            if (is_array($block) && isset($block['type']) && is_string($block['type'])) {
                $blocks[] = $block;
            }
        }

        return $blocks;
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function create(array $data): int | false
    {
        $required = ['name', 'slug', 'body'];
        foreach ($required as $field) {
            if (!isset($data[$field]) || trim((string) $data[$field]) === '') {
                return false;
            }
        }
        if (!self::tableReady()) {
            return false;
        }
        $pdo = Database::getPdoConnection();
        $data = Database::filterColumns(self::$table, $data);
        if ($data === []) {
            return false;
        }
        $fields = array_keys($data);
        $placeholders = array_map(fn ($f) => ':' . $f, $fields);
        $sql = 'INSERT INTO ' . self::$table . ' (`' . implode('`, `', $fields) . '`) VALUES (' . implode(',', $placeholders) . ')';
        $stmt = $pdo->prepare($sql);
        if ($stmt->execute($data)) {
            return (int) $pdo->lastInsertId();
        }

        return false;
    }

    public static function getById(int $id): ?array
    {
        if ($id <= 0 || !self::tableReady()) {
            return null;
        }
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('SELECT * FROM ' . self::$table . ' WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $id]);

        return $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
    }

    public static function getBySlug(string $slug): ?array
    {
        $slug = MailTemplateComponents::normalizeSlug($slug);
        if ($slug === '' || !self::tableReady()) {
            return null;
        }
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('SELECT * FROM ' . self::$table . ' WHERE slug = :slug LIMIT 1');
        $stmt->execute(['slug' => $slug]);

        return $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function getAll(): array
    {
        if (!self::tableReady()) {
            return [];
        }
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->query('SELECT * FROM ' . self::$table . ' ORDER BY locked DESC, name ASC');

        return $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function update(int $id, array $data): bool
    {
        if ($id <= 0 || $data === [] || !self::tableReady()) {
            return false;
        }
        unset($data['id']);
        $pdo = Database::getPdoConnection();
        $data = Database::filterColumns(self::$table, $data);
        $fields = array_keys($data);
        if ($fields === []) {
            return false;
        }
        $set = implode(', ', array_map(fn ($f) => "`$f` = :$f", $fields));
        $sql = 'UPDATE ' . self::$table . ' SET ' . $set . ' WHERE id = :id';
        $stmt = $pdo->prepare($sql);
        $data['id'] = $id;

        return $stmt->execute($data);
    }

    public static function delete(int $id): bool
    {
        if ($id <= 0 || !self::tableReady()) {
            return false;
        }
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('DELETE FROM ' . self::$table . ' WHERE id = :id');

        return $stmt->execute(['id' => $id]);
    }
}
