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
 * Servers shared with a team (featherpanel_team_servers). The server keeps its owner_id.
 */
class TeamServer
{
    private static string $table = 'featherpanel_team_servers';

    public static function attach(int $teamId, int $serverId, ?int $addedBy): bool
    {
        $stmt = Database::getPdoConnection()->prepare('INSERT IGNORE INTO ' . self::$table . ' (team_id, server_id, added_by) VALUES (:team_id, :server_id, :added_by)');
        $stmt->execute(['team_id' => $teamId, 'server_id' => $serverId, 'added_by' => $addedBy]);

        return $stmt->rowCount() > 0;
    }

    public static function detach(int $teamId, int $serverId): bool
    {
        $stmt = Database::getPdoConnection()->prepare('DELETE FROM ' . self::$table . ' WHERE team_id = :team_id AND server_id = :server_id');
        $stmt->execute(['team_id' => $teamId, 'server_id' => $serverId]);

        return $stmt->rowCount() > 0;
    }

    public static function isAttached(int $teamId, int $serverId): bool
    {
        $stmt = Database::getPdoConnection()->prepare('SELECT 1 FROM ' . self::$table . ' WHERE team_id = :team_id AND server_id = :server_id LIMIT 1');
        $stmt->execute(['team_id' => $teamId, 'server_id' => $serverId]);

        return (bool) $stmt->fetchColumn();
    }

    public static function countByTeam(int $teamId): int
    {
        $stmt = Database::getPdoConnection()->prepare('SELECT COUNT(*) FROM ' . self::$table . ' WHERE team_id = :team_id');
        $stmt->execute(['team_id' => $teamId]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Servers of a team with basic data.
     *
     * @return list<array<string, mixed>>
     */
    public static function listByTeam(int $teamId): array
    {
        $sql = 'SELECT ts.id AS link_id, ts.created_at AS attached_at, s.id, s.uuid, s.uuidShort, s.name, s.description, s.status,
                s.suspended, s.owner_id, o.username AS owner_username, n.name AS node_name, ab.username AS added_by_username
            FROM ' . self::$table . ' ts
            JOIN featherpanel_servers s ON s.id = ts.server_id
            LEFT JOIN featherpanel_users o ON o.id = s.owner_id
            LEFT JOIN featherpanel_nodes n ON n.id = s.node_id
            LEFT JOIN featherpanel_users ab ON ab.id = ts.added_by
            WHERE ts.team_id = :team_id
            ORDER BY s.name ASC';
        $stmt = Database::getPdoConnection()->prepare($sql);
        $stmt->execute(['team_id' => $teamId]);

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }
}
