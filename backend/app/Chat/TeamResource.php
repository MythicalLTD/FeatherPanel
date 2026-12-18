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
 * VDS and WebSpaces shared with a team (featherpanel_team_vm_instances, featherpanel_team_webspaces).
 * Game servers have their own table (TeamServer). The resource keeps its owner.
 */
class TeamResource
{
    public const VDS = 'vds';
    public const WEBSPACE = 'webspace';

    /** @var array<string, array{table: string, column: string}> */
    public const TABLES = [
        self::VDS => ['table' => 'featherpanel_team_vm_instances', 'column' => 'vm_instance_id'],
        self::WEBSPACE => ['table' => 'featherpanel_team_webspaces', 'column' => 'webspace_id'],
    ];

    public static function attach(string $type, int $teamId, int $resourceId, ?int $addedBy): bool
    {
        [$table, $column] = self::target($type);
        $stmt = Database::getPdoConnection()->prepare('INSERT IGNORE INTO ' . $table . ' (team_id, ' . $column . ', added_by) VALUES (:team_id, :resource_id, :added_by)');
        $stmt->execute(['team_id' => $teamId, 'resource_id' => $resourceId, 'added_by' => $addedBy]);

        return $stmt->rowCount() > 0;
    }

    public static function detach(string $type, int $teamId, int $resourceId): bool
    {
        [$table, $column] = self::target($type);
        $stmt = Database::getPdoConnection()->prepare('DELETE FROM ' . $table . ' WHERE team_id = :team_id AND ' . $column . ' = :resource_id');
        $stmt->execute(['team_id' => $teamId, 'resource_id' => $resourceId]);

        return $stmt->rowCount() > 0;
    }

    public static function isAttached(string $type, int $teamId, int $resourceId): bool
    {
        [$table, $column] = self::target($type);
        $stmt = Database::getPdoConnection()->prepare('SELECT 1 FROM ' . $table . ' WHERE team_id = :team_id AND ' . $column . ' = :resource_id LIMIT 1');
        $stmt->execute(['team_id' => $teamId, 'resource_id' => $resourceId]);

        return (bool) $stmt->fetchColumn();
    }

    public static function countByTeam(string $type, int $teamId): int
    {
        [$table] = self::target($type);
        $stmt = Database::getPdoConnection()->prepare('SELECT COUNT(*) FROM ' . $table . ' WHERE team_id = :team_id');
        $stmt->execute(['team_id' => $teamId]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Resources of a team with basic data.
     *
     * @return list<array<string, mixed>>
     */
    public static function listByTeam(string $type, int $teamId): array
    {
        $sql = $type === self::VDS
            ? 'SELECT tr.created_at AS attached_at, i.id, i.hostname, i.status, i.suspended, i.ip_address, i.vm_type, i.user_uuid,
                    o.id AS owner_id, o.username AS owner_username, n.name AS node_name, ab.username AS added_by_username
                FROM featherpanel_team_vm_instances tr
                JOIN featherpanel_vm_instances i ON i.id = tr.vm_instance_id
                LEFT JOIN featherpanel_users o ON o.uuid = i.user_uuid
                LEFT JOIN featherpanel_vm_nodes n ON n.id = i.vm_node_id
                LEFT JOIN featherpanel_users ab ON ab.id = tr.added_by
                WHERE tr.team_id = :team_id
                ORDER BY i.hostname ASC, i.id ASC'
            : 'SELECT tr.created_at AS attached_at, w.id, w.uuid, w.uuidShort, w.name, w.status, w.owner_id,
                    o.username AS owner_username, n.name AS node_name, ab.username AS added_by_username
                FROM featherpanel_team_webspaces tr
                JOIN featherpanel_webspaces w ON w.id = tr.webspace_id
                LEFT JOIN featherpanel_users o ON o.id = w.owner_id
                LEFT JOIN featherpanel_web_nodes n ON n.id = w.web_node_id
                LEFT JOIN featherpanel_users ab ON ab.id = tr.added_by
                WHERE tr.team_id = :team_id
                ORDER BY w.name ASC';
        $stmt = Database::getPdoConnection()->prepare($sql);
        $stmt->execute(['team_id' => $teamId]);

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * @return array{0: string, 1: string}
     */
    private static function target(string $type): array
    {
        $target = self::TABLES[$type] ?? throw new \InvalidArgumentException('Unknown team resource type: ' . $type);

        return [$target['table'], $target['column']];
    }
}
