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

/**
 * Egg files found in a custom Git repository during its last sync.
 */
class SpellGitEntry
{
    private static string $table = 'featherpanel_spell_git_entries';

    public static function getTableName(): string
    {
        return self::$table;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function forRepository(int $repositoryId): array
    {
        $stmt = Database::getPdoConnection()->prepare('SELECT * FROM ' . self::$table . ' WHERE repository_id = :id ORDER BY path ASC');
        $stmt->execute(['id' => $repositoryId]);

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    public static function getById(int $id): ?array
    {
        $stmt = Database::getPdoConnection()->prepare('SELECT * FROM ' . self::$table . ' WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $id]);

        return $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
    }

    public static function countForRepository(int $repositoryId): int
    {
        $stmt = Database::getPdoConnection()->prepare('SELECT COUNT(*) FROM ' . self::$table . ' WHERE repository_id = :id');
        $stmt->execute(['id' => $repositoryId]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Replace the entries of a repository with the files found now. Import links (spell_id,
     * imported_hash) are kept for paths that are still there.
     *
     * @param list<array{path: string, name: string, author: string|null, description: string|null, format: string, egg_uuid: string|null, content: string, content_hash: string}> $found
     */
    public static function replaceForRepository(int $repositoryId, array $found, ?string $commitSha): void
    {
        $pdo = Database::getPdoConnection();
        $own = !$pdo->inTransaction() && $pdo->beginTransaction();
        try {
            $upsert = $pdo->prepare(
                'INSERT INTO ' . self::$table . ' (repository_id, path, name, author, description, format, egg_uuid, content, content_hash, commit_sha)
                 VALUES (:repository_id, :path, :name, :author, :description, :format, :egg_uuid, :content, :content_hash, :commit_sha)
                 ON DUPLICATE KEY UPDATE name = VALUES(name), author = VALUES(author), description = VALUES(description), format = VALUES(format),
                 egg_uuid = VALUES(egg_uuid), content = VALUES(content), content_hash = VALUES(content_hash), commit_sha = VALUES(commit_sha)'
            );
            $paths = [];
            foreach ($found as $entry) {
                $paths[] = $entry['path'];
                $upsert->execute([
                    'repository_id' => $repositoryId,
                    'path' => $entry['path'],
                    'name' => mb_substr($entry['name'], 0, 191),
                    'author' => $entry['author'] !== null ? mb_substr($entry['author'], 0, 191) : null,
                    'description' => $entry['description'],
                    'format' => $entry['format'],
                    'egg_uuid' => $entry['egg_uuid'],
                    'content' => $entry['content'],
                    'content_hash' => $entry['content_hash'],
                    'commit_sha' => $commitSha,
                ]);
            }
            if ($paths === []) {
                $pdo->prepare('DELETE FROM ' . self::$table . ' WHERE repository_id = ?')->execute([$repositoryId]);
            } else {
                $placeholders = implode(', ', array_fill(0, count($paths), '?'));
                $pdo->prepare('DELETE FROM ' . self::$table . ' WHERE repository_id = ? AND path NOT IN (' . $placeholders . ')')
                    ->execute(array_merge([$repositoryId], $paths));
            }
            if ($own) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($own) {
                try {
                    $pdo->rollBack();
                } catch (\Throwable) {
                    // Already rolled back by the driver.
                }
            }
            throw $e;
        }
    }

    public static function markImported(int $id, int $spellId, string $hash): void
    {
        Database::getPdoConnection()->prepare('UPDATE ' . self::$table . ' SET spell_id = :spell_id, imported_hash = :hash WHERE id = :id')
            ->execute(['spell_id' => $spellId, 'hash' => $hash, 'id' => $id]);
    }
}
