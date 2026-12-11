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
 * Dashboard server groups owned by one user. Groups only organise the server list.
 */
class UserServerGroup
{
    public const MAX_GROUPS = 50;
    public const MAX_SERVERS_PER_GROUP = 500;

    private static string $table = 'featherpanel_user_server_groups';
    private static string $itemsTable = 'featherpanel_user_server_group_items';

    /**
     * Groups of a user with their server rows, in display order.
     *
     * @return list<array<string, mixed>>
     */
    public static function forUser(int $userId): array
    {
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('SELECT * FROM ' . self::$table . ' WHERE user_id = :user_id ORDER BY sort_order ASC, id ASC');
        $stmt->execute(['user_id' => $userId]);
        $groups = $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];
        if ($groups === []) {
            return [];
        }

        $items = $pdo->prepare(
            'SELECT i.group_id, i.sort_order, s.id, s.uuid, s.uuidShort, s.name
             FROM ' . self::$itemsTable . ' i
             INNER JOIN ' . self::$table . ' g ON g.id = i.group_id
             INNER JOIN featherpanel_servers s ON s.id = i.server_id
             WHERE g.user_id = :user_id
             ORDER BY i.sort_order ASC, s.name ASC'
        );
        $items->execute(['user_id' => $userId]);
        $byGroup = [];
        foreach ($items->fetchAll(\PDO::FETCH_ASSOC) ?: [] as $row) {
            $byGroup[(int) $row['group_id']][] = $row;
        }

        $out = [];
        foreach ($groups as $group) {
            $group = self::cast($group);
            $group['servers'] = $byGroup[$group['id']] ?? [];
            $out[] = $group;
        }

        return $out;
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function findForUser(int $id, int $userId): ?array
    {
        $stmt = Database::getPdoConnection()->prepare('SELECT * FROM ' . self::$table . ' WHERE id = :id AND user_id = :user_id LIMIT 1');
        $stmt->execute(['id' => $id, 'user_id' => $userId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return is_array($row) ? self::cast($row) : null;
    }

    public static function countForUser(int $userId): int
    {
        $stmt = Database::getPdoConnection()->prepare('SELECT COUNT(*) FROM ' . self::$table . ' WHERE user_id = :user_id');
        $stmt->execute(['user_id' => $userId]);

        return (int) $stmt->fetchColumn();
    }

    public static function create(int $userId, string $name, ?string $color): int
    {
        $pdo = Database::getPdoConnection();
        $next = $pdo->prepare('SELECT COALESCE(MAX(sort_order), -1) + 1 FROM ' . self::$table . ' WHERE user_id = :user_id');
        $next->execute(['user_id' => $userId]);
        $stmt = $pdo->prepare('INSERT INTO ' . self::$table . ' (user_id, name, color, sort_order) VALUES (:user_id, :name, :color, :sort_order)');
        $stmt->execute(['user_id' => $userId, 'name' => $name, 'color' => $color, 'sort_order' => (int) $next->fetchColumn()]);

        return (int) $pdo->lastInsertId();
    }

    /**
     * @param array<string, mixed> $fields name, color and/or sort_order
     */
    public static function update(int $id, int $userId, array $fields): bool
    {
        $allowed = array_intersect_key($fields, array_flip(['name', 'color', 'sort_order']));
        if ($allowed === []) {
            return true;
        }
        $sets = [];
        $params = ['id' => $id, 'user_id' => $userId];
        foreach ($allowed as $column => $value) {
            $sets[] = $column . ' = :' . $column;
            $params[$column] = $value;
        }
        $stmt = Database::getPdoConnection()->prepare('UPDATE ' . self::$table . ' SET ' . implode(', ', $sets) . ' WHERE id = :id AND user_id = :user_id');

        return $stmt->execute($params);
    }

    public static function delete(int $id, int $userId): bool
    {
        $stmt = Database::getPdoConnection()->prepare('DELETE FROM ' . self::$table . ' WHERE id = :id AND user_id = :user_id');
        $stmt->execute(['id' => $id, 'user_id' => $userId]);

        return $stmt->rowCount() > 0;
    }

    /**
     * Put the user's groups in the given order. Ids that are not the user's are ignored.
     *
     * @param list<int> $ids
     */
    public static function reorder(int $userId, array $ids): void
    {
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('UPDATE ' . self::$table . ' SET sort_order = :sort_order WHERE id = :id AND user_id = :user_id');
        foreach (array_values($ids) as $position => $id) {
            $stmt->execute(['sort_order' => $position, 'id' => (int) $id, 'user_id' => $userId]);
        }
    }

    /**
     * Replace the servers of a group.
     *
     * @param list<int> $serverIds
     */
    public static function setServers(int $groupId, array $serverIds): void
    {
        $pdo = Database::getPdoConnection();
        $pdo->beginTransaction();
        try {
            $pdo->prepare('DELETE FROM ' . self::$itemsTable . ' WHERE group_id = :group_id')->execute(['group_id' => $groupId]);
            $insert = $pdo->prepare('INSERT IGNORE INTO ' . self::$itemsTable . ' (group_id, server_id, sort_order) VALUES (:group_id, :server_id, :sort_order)');
            foreach (array_values(array_unique($serverIds)) as $position => $serverId) {
                $insert->execute(['group_id' => $groupId, 'server_id' => $serverId, 'sort_order' => $position]);
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    public static function attach(int $groupId, int $serverId): void
    {
        $pdo = Database::getPdoConnection();
        $next = $pdo->prepare('SELECT COALESCE(MAX(sort_order), -1) + 1 FROM ' . self::$itemsTable . ' WHERE group_id = :group_id');
        $next->execute(['group_id' => $groupId]);
        $pdo->prepare('INSERT IGNORE INTO ' . self::$itemsTable . ' (group_id, server_id, sort_order) VALUES (:group_id, :server_id, :sort_order)')
            ->execute(['group_id' => $groupId, 'server_id' => $serverId, 'sort_order' => (int) $next->fetchColumn()]);
    }

    public static function detach(int $groupId, int $serverId): bool
    {
        $stmt = Database::getPdoConnection()->prepare('DELETE FROM ' . self::$itemsTable . ' WHERE group_id = :group_id AND server_id = :server_id');
        $stmt->execute(['group_id' => $groupId, 'server_id' => $serverId]);

        return $stmt->rowCount() > 0;
    }

    public static function serverCount(int $groupId): int
    {
        $stmt = Database::getPdoConnection()->prepare('SELECT COUNT(*) FROM ' . self::$itemsTable . ' WHERE group_id = :group_id');
        $stmt->execute(['group_id' => $groupId]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function cast(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'user_id' => (int) $row['user_id'],
            'name' => (string) $row['name'],
            'color' => $row['color'] !== null ? (string) $row['color'] : null,
            'sort_order' => (int) $row['sort_order'],
            'created_at' => $row['created_at'] ?? null,
            'updated_at' => $row['updated_at'] ?? null,
        ];
    }
}
