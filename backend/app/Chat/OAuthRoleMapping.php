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
 * Rules that map an OAuth / OIDC claim value to a panel role.
 */
class OAuthRoleMapping
{
    private static string $table = 'featherpanel_oauth_role_mappings';

    /**
     * @return list<array<string, mixed>>
     */
    public static function all(): array
    {
        $stmt = Database::getPdoConnection()->query(
            'SELECT m.*, r.name AS role_name, r.display_name AS role_display_name, r.color AS role_color
             FROM ' . self::$table . ' m
             LEFT JOIN featherpanel_roles r ON r.id = m.role_id
             ORDER BY m.priority DESC, m.id ASC'
        );

        return array_map([self::class, 'cast'], $stmt ? ($stmt->fetchAll(\PDO::FETCH_ASSOC) ?: []) : []);
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function find(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $stmt = Database::getPdoConnection()->prepare(
            'SELECT m.*, r.name AS role_name, r.display_name AS role_display_name, r.color AS role_color
             FROM ' . self::$table . ' m
             LEFT JOIN featherpanel_roles r ON r.id = m.role_id
             WHERE m.id = :id LIMIT 1'
        );
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return is_array($row) ? self::cast($row) : null;
    }

    /**
     * Enabled rules for a provider (rules for "*" apply to every provider), best first.
     *
     * @return list<array<string, mixed>>
     */
    public static function enabledForProvider(string $provider): array
    {
        $stmt = Database::getPdoConnection()->prepare(
            'SELECT * FROM ' . self::$table . " WHERE enabled = 1 AND (provider = '*' OR provider = :provider) ORDER BY priority DESC, id ASC"
        );
        $stmt->execute(['provider' => $provider]);

        return array_map([self::class, 'cast'], $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: []);
    }

    /**
     * @param array{provider: string, claim_key: string, claim_value: string, role_id: int, priority: int, sync_on_login: bool, enabled: bool} $data
     */
    public static function create(array $data): int
    {
        $stmt = Database::getPdoConnection()->prepare(
            'INSERT INTO ' . self::$table . ' (provider, claim_key, claim_value, role_id, priority, sync_on_login, enabled)
             VALUES (:provider, :claim_key, :claim_value, :role_id, :priority, :sync_on_login, :enabled)'
        );
        $stmt->execute(self::params($data));

        return (int) Database::getPdoConnection()->lastInsertId();
    }

    /**
     * @param array{provider: string, claim_key: string, claim_value: string, role_id: int, priority: int, sync_on_login: bool, enabled: bool} $data
     */
    public static function update(int $id, array $data): bool
    {
        $stmt = Database::getPdoConnection()->prepare(
            'UPDATE ' . self::$table . ' SET provider = :provider, claim_key = :claim_key, claim_value = :claim_value, role_id = :role_id,
             priority = :priority, sync_on_login = :sync_on_login, enabled = :enabled WHERE id = :id'
        );

        return $stmt->execute(self::params($data) + ['id' => $id]);
    }

    public static function delete(int $id): bool
    {
        $stmt = Database::getPdoConnection()->prepare('DELETE FROM ' . self::$table . ' WHERE id = :id');
        $stmt->execute(['id' => $id]);

        return $stmt->rowCount() > 0;
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, int|string>
     */
    private static function params(array $data): array
    {
        return [
            'provider' => (string) $data['provider'],
            'claim_key' => (string) $data['claim_key'],
            'claim_value' => (string) $data['claim_value'],
            'role_id' => (int) $data['role_id'],
            'priority' => (int) $data['priority'],
            'sync_on_login' => !empty($data['sync_on_login']) ? 1 : 0,
            'enabled' => !empty($data['enabled']) ? 1 : 0,
        ];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function cast(array $row): array
    {
        $out = [
            'id' => (int) $row['id'],
            'provider' => (string) $row['provider'],
            'claim_key' => (string) $row['claim_key'],
            'claim_value' => (string) $row['claim_value'],
            'role_id' => (int) $row['role_id'],
            'priority' => (int) $row['priority'],
            'sync_on_login' => (int) $row['sync_on_login'] === 1,
            'enabled' => (int) $row['enabled'] === 1,
            'created_at' => $row['created_at'] ?? null,
            'updated_at' => $row['updated_at'] ?? null,
        ];
        if (array_key_exists('role_name', $row)) {
            $out['role'] = $row['role_name'] !== null ? [
                'id' => (int) $row['role_id'],
                'name' => (string) $row['role_name'],
                'display_name' => (string) ($row['role_display_name'] ?? $row['role_name']),
                'color' => (string) ($row['role_color'] ?? ''),
            ] : null;
        }

        return $out;
    }
}
