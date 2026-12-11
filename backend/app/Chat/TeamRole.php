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
 * Team roles / permission presets (featherpanel_team_roles).
 */
class TeamRole
{
    private static string $table = 'featherpanel_team_roles';

    /**
     * @param list<string> $permissions
     */
    public static function create(int $teamId, string $name, array $permissions, int $priority, bool $isDefault = false): int | false
    {
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('INSERT INTO ' . self::$table . ' (team_id, name, permissions, priority, is_default) VALUES (:team_id, :name, :permissions, :priority, :is_default)');
        $ok = $stmt->execute([
            'team_id' => $teamId,
            'name' => $name,
            'permissions' => json_encode(array_values($permissions)),
            'priority' => $priority,
            'is_default' => $isDefault ? 1 : 0,
        ]);
        if (!$ok) {
            return false;
        }
        $id = (int) $pdo->lastInsertId();
        if ($isDefault) {
            self::setDefault($teamId, $id);
        }

        return $id;
    }

    public static function getById(int $id): ?array
    {
        $stmt = Database::getPdoConnection()->prepare('SELECT * FROM ' . self::$table . ' WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $id]);

        return $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
    }

    public static function getForTeam(int $teamId, int $id): ?array
    {
        $stmt = Database::getPdoConnection()->prepare('SELECT * FROM ' . self::$table . ' WHERE id = :id AND team_id = :team_id LIMIT 1');
        $stmt->execute(['id' => $id, 'team_id' => $teamId]);

        return $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function listByTeam(int $teamId): array
    {
        $sql = 'SELECT r.*, (SELECT COUNT(*) FROM featherpanel_team_members m WHERE m.role_id = r.id) AS member_count
            FROM ' . self::$table . ' r WHERE r.team_id = :team_id ORDER BY r.priority DESC, r.name ASC';
        $stmt = Database::getPdoConnection()->prepare($sql);
        $stmt->execute(['team_id' => $teamId]);

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    public static function countByTeam(int $teamId): int
    {
        $stmt = Database::getPdoConnection()->prepare('SELECT COUNT(*) FROM ' . self::$table . ' WHERE team_id = :team_id');
        $stmt->execute(['team_id' => $teamId]);

        return (int) $stmt->fetchColumn();
    }

    public static function getDefault(int $teamId): ?array
    {
        $stmt = Database::getPdoConnection()->prepare('SELECT * FROM ' . self::$table . ' WHERE team_id = :team_id AND is_default = 1 ORDER BY priority ASC LIMIT 1');
        $stmt->execute(['team_id' => $teamId]);

        return $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * @param array{name?: string, permissions?: list<string>, priority?: int} $data
     */
    public static function update(int $id, array $data): bool
    {
        $values = [];
        $sets = [];
        if (array_key_exists('name', $data)) {
            $sets[] = 'name = :name';
            $values['name'] = $data['name'];
        }
        if (array_key_exists('permissions', $data)) {
            $sets[] = 'permissions = :permissions';
            $values['permissions'] = json_encode(array_values($data['permissions']));
        }
        if (array_key_exists('priority', $data)) {
            $sets[] = 'priority = :priority';
            $values['priority'] = (int) $data['priority'];
        }
        if ($sets === []) {
            return true;
        }
        $values['id'] = $id;
        $stmt = Database::getPdoConnection()->prepare('UPDATE ' . self::$table . ' SET ' . implode(', ', $sets) . ' WHERE id = :id');

        return $stmt->execute($values);
    }

    public static function setDefault(int $teamId, int $roleId): void
    {
        $pdo = Database::getPdoConnection();
        $pdo->prepare('UPDATE ' . self::$table . ' SET is_default = CASE WHEN id = :id THEN 1 ELSE 0 END WHERE team_id = :team_id')
            ->execute(['id' => $roleId, 'team_id' => $teamId]);
    }

    public static function delete(int $id): bool
    {
        return Database::getPdoConnection()->prepare('DELETE FROM ' . self::$table . ' WHERE id = :id')->execute(['id' => $id]);
    }
}
