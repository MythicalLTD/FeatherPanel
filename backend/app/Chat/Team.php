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

use App\Helpers\UUIDUtils;

/**
 * Teams: featherpanel_teams plus the queries that span its child tables.
 */
class Team
{
    public const MAX_OWNED_TEAMS = 50;
    public const MAX_MEMBERS = 100;
    public const MAX_ROLES = 25;
    public const MAX_SERVERS = 200;

    private static string $table = 'featherpanel_teams';

    public static function create(int $ownerId, string $name, ?string $description): ?array
    {
        $pdo = Database::getPdoConnection();
        $uuid = UUIDUtils::generateV4();
        $stmt = $pdo->prepare('INSERT INTO ' . self::$table . ' (uuid, name, description, owner_id) VALUES (:uuid, :name, :description, :owner_id)');
        if (!$stmt->execute(['uuid' => $uuid, 'name' => $name, 'description' => $description, 'owner_id' => $ownerId])) {
            return null;
        }

        return self::getByUuid($uuid);
    }

    public static function getByUuid(string $uuid): ?array
    {
        if ($uuid === '' || strlen($uuid) > 36) {
            return null;
        }
        $stmt = Database::getPdoConnection()->prepare('SELECT * FROM ' . self::$table . ' WHERE uuid = :uuid LIMIT 1');
        $stmt->execute(['uuid' => $uuid]);

        return $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
    }

    public static function getById(int $id): ?array
    {
        $stmt = Database::getPdoConnection()->prepare('SELECT * FROM ' . self::$table . ' WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $id]);

        return $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * @param array{name?: string, description?: string|null, owner_id?: int} $data
     */
    public static function update(int $id, array $data): bool
    {
        $allowed = array_intersect_key($data, array_flip(['name', 'description', 'owner_id']));
        if ($allowed === []) {
            return true;
        }
        $sets = [];
        foreach (array_keys($allowed) as $field) {
            $sets[] = '`' . $field . '` = :' . $field;
        }
        $allowed['id'] = $id;
        $stmt = Database::getPdoConnection()->prepare('UPDATE ' . self::$table . ' SET ' . implode(', ', $sets) . ' WHERE id = :id');

        return $stmt->execute($allowed);
    }

    public static function delete(int $id): bool
    {
        $stmt = Database::getPdoConnection()->prepare('DELETE FROM ' . self::$table . ' WHERE id = :id');

        return $stmt->execute(['id' => $id]);
    }

    public static function countOwnedBy(int $userId): int
    {
        $stmt = Database::getPdoConnection()->prepare('SELECT COUNT(*) FROM ' . self::$table . ' WHERE owner_id = :uid');
        $stmt->execute(['uid' => $userId]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Teams the user owns or is an active member of, with counts.
     *
     * @return list<array<string, mixed>>
     */
    public static function listForUser(int $userId): array
    {
        $sql = 'SELECT t.*, m.id AS member_id, m.role_id AS member_role_id, m.custom_permissions AS member_custom_permissions,
                r.name AS role_name, r.priority AS role_priority, r.permissions AS role_permissions,
                (SELECT COUNT(*) FROM featherpanel_team_members mm WHERE mm.team_id = t.id AND mm.status = \'active\') AS member_count,
                (SELECT COUNT(*) FROM featherpanel_team_servers ts WHERE ts.team_id = t.id) AS server_count,
                (SELECT COUNT(*) FROM featherpanel_team_vm_instances tv WHERE tv.team_id = t.id) AS vds_count,
                (SELECT COUNT(*) FROM featherpanel_team_webspaces tw WHERE tw.team_id = t.id) AS webspace_count
            FROM ' . self::$table . ' t
            LEFT JOIN featherpanel_team_members m ON m.team_id = t.id AND m.user_id = :uid AND m.status = \'active\'
            LEFT JOIN featherpanel_team_roles r ON r.id = m.role_id
            WHERE t.owner_id = :uid2 OR m.id IS NOT NULL
            ORDER BY t.name ASC';
        $stmt = Database::getPdoConnection()->prepare($sql);
        $stmt->execute(['uid' => $userId, 'uid2' => $userId]);

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Admin overview of every team.
     *
     * @return array{teams: list<array<string, mixed>>, total: int}
     */
    public static function adminList(int $page, int $limit, string $search = ''): array
    {
        $pdo = Database::getPdoConnection();
        $where = '';
        $params = [];
        if ($search !== '') {
            $where = 'WHERE t.name LIKE :s OR u.username LIKE :s2';
            $params['s'] = '%' . $search . '%';
            $params['s2'] = '%' . $search . '%';
        }
        $count = $pdo->prepare('SELECT COUNT(*) FROM ' . self::$table . ' t LEFT JOIN featherpanel_users u ON u.id = t.owner_id ' . $where);
        $count->execute($params);
        $total = (int) $count->fetchColumn();

        $offset = max(0, ($page - 1) * $limit);
        $sql = 'SELECT t.id, t.uuid, t.name, t.description, t.created_at, t.updated_at,
                u.uuid AS owner_uuid, u.username AS owner_username, u.email AS owner_email,
                (SELECT COUNT(*) FROM featherpanel_team_members mm WHERE mm.team_id = t.id AND mm.status = \'active\') AS member_count,
                (SELECT COUNT(*) FROM featherpanel_team_servers ts WHERE ts.team_id = t.id) AS server_count,
                (SELECT COUNT(*) FROM featherpanel_team_vm_instances tv WHERE tv.team_id = t.id) AS vds_count,
                (SELECT COUNT(*) FROM featherpanel_team_webspaces tw WHERE tw.team_id = t.id) AS webspace_count
            FROM ' . self::$table . ' t LEFT JOIN featherpanel_users u ON u.id = t.owner_id ' . $where . '
            ORDER BY t.id DESC LIMIT ' . (int) $limit . ' OFFSET ' . (int) $offset;
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        return ['teams' => $stmt->fetchAll(\PDO::FETCH_ASSOC), 'total' => $total];
    }
}
