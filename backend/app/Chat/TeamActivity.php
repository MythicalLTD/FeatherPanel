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
 * Team audit log (featherpanel_team_activities).
 */
class TeamActivity
{
    private static string $table = 'featherpanel_team_activities';

    /**
     * @param array<string, mixed>|null $metadata
     */
    public static function log(int $teamId, ?int $userId, string $event, ?array $metadata = null, ?string $ip = null): void
    {
        try {
            Database::getPdoConnection()->prepare('INSERT INTO ' . self::$table . ' (team_id, user_id, event, metadata, ip_address) VALUES (:team_id, :user_id, :event, :metadata, :ip)')
                ->execute([
                    'team_id' => $teamId,
                    'user_id' => $userId,
                    'event' => substr($event, 0, 64),
                    'metadata' => $metadata === null ? null : json_encode($metadata, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                    'ip' => $ip !== null ? substr($ip, 0, 45) : null,
                ]);
        } catch (\Throwable) {
            // The audit log is best-effort; it must never block the action itself.
        }
    }

    /**
     * @return array{activities: list<array<string, mixed>>, total: int}
     */
    public static function paginate(int $teamId, int $page, int $limit): array
    {
        $pdo = Database::getPdoConnection();
        $count = $pdo->prepare('SELECT COUNT(*) FROM ' . self::$table . ' WHERE team_id = :team_id');
        $count->execute(['team_id' => $teamId]);
        $total = (int) $count->fetchColumn();
        $offset = max(0, ($page - 1) * $limit);
        $sql = 'SELECT a.id, a.event, a.metadata, a.ip_address, a.created_at, u.uuid AS user_uuid, u.username, u.avatar
            FROM ' . self::$table . ' a LEFT JOIN featherpanel_users u ON u.id = a.user_id
            WHERE a.team_id = :team_id ORDER BY a.id DESC LIMIT ' . (int) $limit . ' OFFSET ' . (int) $offset;
        $stmt = $pdo->prepare($sql);
        $stmt->execute(['team_id' => $teamId]);

        return ['activities' => $stmt->fetchAll(\PDO::FETCH_ASSOC), 'total' => $total];
    }
}
