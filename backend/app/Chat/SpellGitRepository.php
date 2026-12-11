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
 * Custom Git repositories holding egg/spell files. The username and secret are stored encrypted
 * and only ever leave this class through {@see self::credentials()}, never in API output.
 */
class SpellGitRepository
{
    public const AUTH_NONE = 'none';
    public const AUTH_HTTP_TOKEN = 'http_token';
    public const AUTH_HTTP_BASIC = 'http_basic';
    public const AUTH_SSH_KEY = 'ssh_key';
    public const AUTH_TYPES = [self::AUTH_NONE, self::AUTH_HTTP_TOKEN, self::AUTH_HTTP_BASIC, self::AUTH_SSH_KEY];

    public const STATUS_NEVER = 'never';
    public const STATUS_OK = 'ok';
    public const STATUS_ERROR = 'error';

    private static string $table = 'featherpanel_spell_git_repositories';

    public static function getTableName(): string
    {
        return self::$table;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function all(): array
    {
        $stmt = Database::getPdoConnection()->query('SELECT * FROM ' . self::$table . ' ORDER BY name ASC, id ASC');

        return $stmt ? $stmt->fetchAll(\PDO::FETCH_ASSOC) : [];
    }

    public static function getById(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $stmt = Database::getPdoConnection()->prepare('SELECT * FROM ' . self::$table . ' WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $id]);

        return $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * Repositories with auto sync on whose interval has passed.
     *
     * @return list<array<string, mixed>>
     */
    public static function dueForAutoSync(?int $now = null): array
    {
        try {
            $stmt = Database::getPdoConnection()->query('SELECT * FROM ' . self::$table . ' WHERE auto_sync = 1 ORDER BY id ASC');
            $rows = $stmt ? $stmt->fetchAll(\PDO::FETCH_ASSOC) : [];
        } catch (\Throwable $e) {
            return [];
        }
        $now ??= time();

        return array_values(array_filter($rows, static fn (array $row): bool => self::isDue($row, $now)));
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function isDue(array $row, int $now): bool
    {
        if ((int) ($row['auto_sync'] ?? 0) !== 1) {
            return false;
        }
        $last = $row['last_synced_at'] ?? null;
        if ($last === null || $last === '') {
            return true;
        }
        $lastTs = strtotime((string) $last);
        if ($lastTs === false) {
            return true;
        }

        return ($now - $lastTs) >= max(5, (int) ($row['sync_interval_minutes'] ?? 60)) * 60;
    }

    /**
     * @param array<string, mixed> $data plain values; auth_username / auth_secret are encrypted here
     */
    public static function create(array $data): int | false
    {
        $row = self::encode($data);
        $row['uuid'] = UUIDUtils::generateV4();
        $columns = array_keys($row);
        $pdo = Database::getPdoConnection();
        try {
            $ok = $pdo->prepare('INSERT INTO ' . self::$table . ' (`' . implode('`, `', $columns) . '`) VALUES (:' . implode(', :', $columns) . ')')->execute($row);

            return $ok ? (int) $pdo->lastInsertId() : false;
        } catch (\PDOException $e) {
            App::getInstance(true)->getLogger()->error('Failed to create spell Git repository: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * @param array<string, mixed> $data only keys present are written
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
            App::getInstance(true)->getLogger()->error('Failed to update spell Git repository: ' . $e->getMessage());

            return false;
        }
    }

    public static function delete(int $id): bool
    {
        return Database::getPdoConnection()->prepare('DELETE FROM ' . self::$table . ' WHERE id = :id')->execute(['id' => $id]);
    }

    /**
     * Store the outcome of a sync.
     */
    public static function recordSync(int $id, string $status, ?string $commitSha, ?string $error): void
    {
        $data = ['last_synced_at' => date('Y-m-d H:i:s'), 'last_sync_status' => $status, 'last_sync_error' => $error];
        if ($commitSha !== null) {
            $data['last_commit_sha'] = $commitSha;
        }
        self::update($id, $data);
    }

    /**
     * Decrypted credentials for a sync. Never return these from the API.
     *
     * @param array<string, mixed> $row
     *
     * @return array{username: string|null, secret: string|null}
     */
    public static function credentials(array $row): array
    {
        return [
            'username' => self::decrypt($row['auth_username'] ?? null),
            'secret' => self::decrypt($row['auth_secret_encrypted'] ?? null),
        ];
    }

    /**
     * Row as returned by the API: no credentials, only whether they are set.
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    public static function toPublic(array $row): array
    {
        $username = self::decrypt($row['auth_username'] ?? null);

        return [
            'id' => (int) $row['id'],
            'uuid' => (string) $row['uuid'],
            'name' => (string) $row['name'],
            'description' => $row['description'] ?? null,
            'git_url' => (string) $row['git_url'],
            'branch' => (string) $row['branch'],
            'auth_type' => (string) $row['auth_type'],
            // Usernames are shown for HTTP basic so the form can be edited; tokens and keys never are.
            'auth_username' => ($row['auth_type'] ?? '') === self::AUTH_HTTP_BASIC ? $username : null,
            'has_auth_username' => $username !== null && $username !== '',
            'has_auth_secret' => !empty($row['auth_secret_encrypted']),
            'ssh_host_key' => $row['ssh_host_key'] ?? null,
            'auto_sync' => (int) ($row['auto_sync'] ?? 0) === 1,
            'sync_interval_minutes' => (int) ($row['sync_interval_minutes'] ?? 60),
            'last_synced_at' => $row['last_synced_at'] ?? null,
            'last_commit_sha' => $row['last_commit_sha'] ?? null,
            'last_sync_status' => (string) ($row['last_sync_status'] ?? self::STATUS_NEVER),
            'last_sync_error' => $row['last_sync_error'] ?? null,
            'created_at' => $row['created_at'] ?? null,
            'updated_at' => $row['updated_at'] ?? null,
        ];
    }

    private static function decrypt(mixed $value): ?string
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        try {
            return App::getInstance(true)->decryptValue($value);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private static function encode(array $data): array
    {
        $row = [];
        foreach (['name', 'description', 'git_url', 'branch', 'auth_type', 'ssh_host_key', 'last_synced_at', 'last_commit_sha', 'last_sync_status', 'last_sync_error'] as $field) {
            if (array_key_exists($field, $data)) {
                $row[$field] = $data[$field];
            }
        }
        if (array_key_exists('auto_sync', $data)) {
            $row['auto_sync'] = $data['auto_sync'] ? 1 : 0;
        }
        if (array_key_exists('sync_interval_minutes', $data)) {
            $row['sync_interval_minutes'] = (int) $data['sync_interval_minutes'];
        }
        if (array_key_exists('auth_username', $data)) {
            $value = $data['auth_username'];
            $row['auth_username'] = is_string($value) && $value !== '' ? App::getInstance(true)->encryptValue($value) : null;
        }
        if (array_key_exists('auth_secret', $data)) {
            $value = $data['auth_secret'];
            $row['auth_secret_encrypted'] = is_string($value) && $value !== '' ? App::getInstance(true)->encryptValue($value) : null;
        }

        return $row;
    }
}
