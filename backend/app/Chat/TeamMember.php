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
 * Team members and pending invitations (featherpanel_team_members).
 */
class TeamMember
{
    public const STATUS_ACTIVE = 'active';
    public const STATUS_INVITED = 'invited';

    /** Pending invitations expire after this many days; the invitee no longer sees them. */
    public const INVITE_TTL_DAYS = 30;

    private static string $table = 'featherpanel_team_members';

    /**
     * @param list<string>|null $customPermissions
     */
    public static function create(int $teamId, int $userId, ?int $roleId, ?array $customPermissions, string $status, ?int $invitedBy): int | false
    {
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('INSERT INTO ' . self::$table . ' (team_id, user_id, role_id, custom_permissions, status, invited_by, joined_at)
            VALUES (:team_id, :user_id, :role_id, :custom_permissions, :status, :invited_by, :joined_at)');
        $ok = $stmt->execute([
            'team_id' => $teamId,
            'user_id' => $userId,
            'role_id' => $roleId,
            'custom_permissions' => $customPermissions === null ? null : json_encode(array_values($customPermissions)),
            'status' => $status === self::STATUS_ACTIVE ? self::STATUS_ACTIVE : self::STATUS_INVITED,
            'invited_by' => $invitedBy,
            'joined_at' => $status === self::STATUS_ACTIVE ? date('Y-m-d H:i:s') : null,
        ]);

        return $ok ? (int) $pdo->lastInsertId() : false;
    }

    public static function getByTeamAndUser(int $teamId, int $userId): ?array
    {
        $stmt = Database::getPdoConnection()->prepare('SELECT * FROM ' . self::$table . ' WHERE team_id = :team_id AND user_id = :user_id LIMIT 1');
        $stmt->execute(['team_id' => $teamId, 'user_id' => $userId]);

        return $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
    }

    public static function getForTeam(int $teamId, int $id): ?array
    {
        $stmt = Database::getPdoConnection()->prepare('SELECT * FROM ' . self::$table . ' WHERE id = :id AND team_id = :team_id LIMIT 1');
        $stmt->execute(['id' => $id, 'team_id' => $teamId]);

        return $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * Members and invites with user and role data.
     *
     * @return list<array<string, mixed>>
     */
    public static function listByTeam(int $teamId): array
    {
        $sql = 'SELECT m.*, u.uuid AS user_uuid, u.username, u.email, u.avatar,
                r.name AS role_name, r.priority AS role_priority, r.permissions AS role_permissions,
                ib.username AS invited_by_username,
                ' . self::expiredSql('m') . ' AS invite_expired,
                CASE WHEN m.status = \'invited\' THEN m.created_at + INTERVAL ' . self::INVITE_TTL_DAYS . ' DAY ELSE NULL END AS invite_expires_at
            FROM ' . self::$table . ' m
            JOIN featherpanel_users u ON u.id = m.user_id
            LEFT JOIN featherpanel_team_roles r ON r.id = m.role_id
            LEFT JOIN featherpanel_users ib ON ib.id = m.invited_by
            WHERE m.team_id = :team_id
            ORDER BY m.status ASC, COALESCE(r.priority, 0) DESC, u.username ASC';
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

    /**
     * Pending invitations for a user.
     *
     * @return list<array<string, mixed>>
     */
    public static function invitesForUser(int $userId): array
    {
        $sql = 'SELECT m.id, m.created_at, t.uuid AS team_uuid, t.name AS team_name, t.description AS team_description,
                r.name AS role_name, ib.username AS invited_by_username, o.username AS owner_username,
                m.created_at + INTERVAL ' . self::INVITE_TTL_DAYS . ' DAY AS expires_at
            FROM ' . self::$table . ' m
            JOIN featherpanel_teams t ON t.id = m.team_id
            JOIN featherpanel_users o ON o.id = t.owner_id
            LEFT JOIN featherpanel_team_roles r ON r.id = m.role_id
            LEFT JOIN featherpanel_users ib ON ib.id = m.invited_by
            WHERE m.user_id = :user_id AND m.status = \'invited\' AND NOT ' . self::expiredSql('m') . '
            ORDER BY m.created_at DESC';
        $stmt = Database::getPdoConnection()->prepare($sql);
        $stmt->execute(['user_id' => $userId]);

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * @param array{role_id?: int|null, custom_permissions?: list<string>|null, status?: string} $data
     */
    public static function update(int $id, array $data): bool
    {
        $sets = [];
        $values = [];
        if (array_key_exists('role_id', $data)) {
            $sets[] = 'role_id = :role_id';
            $values['role_id'] = $data['role_id'];
        }
        if (array_key_exists('custom_permissions', $data)) {
            $sets[] = 'custom_permissions = :custom_permissions';
            $values['custom_permissions'] = $data['custom_permissions'] === null ? null : json_encode(array_values($data['custom_permissions']));
        }
        if (array_key_exists('status', $data)) {
            $sets[] = 'status = :status';
            $values['status'] = $data['status'] === self::STATUS_ACTIVE ? self::STATUS_ACTIVE : self::STATUS_INVITED;
            if ($values['status'] === self::STATUS_ACTIVE) {
                $sets[] = 'joined_at = :joined_at';
                $values['joined_at'] = date('Y-m-d H:i:s');
            }
        }
        if ($sets === []) {
            return true;
        }
        $values['id'] = $id;

        return Database::getPdoConnection()->prepare('UPDATE ' . self::$table . ' SET ' . implode(', ', $sets) . ' WHERE id = :id')->execute($values);
    }

    /**
     * Whether a pending invitation is past its expiry (checked by the database clock, which also set created_at).
     */
    public static function inviteExpired(int $id): bool
    {
        $stmt = Database::getPdoConnection()->prepare('SELECT ' . self::expiredSql('m') . ' FROM ' . self::$table . ' m WHERE m.id = :id');
        $stmt->execute(['id' => $id]);

        return (bool) $stmt->fetchColumn();
    }

    /**
     * Restarts a pending invitation's expiry, sent again by $invitedBy.
     */
    public static function renewInvite(int $id, int $invitedBy): bool
    {
        return Database::getPdoConnection()->prepare('UPDATE ' . self::$table . ' SET created_at = CURRENT_TIMESTAMP, invited_by = :invited_by WHERE id = :id AND status = \'invited\'')
            ->execute(['id' => $id, 'invited_by' => $invitedBy]);
    }

    public static function delete(int $id): bool
    {
        return Database::getPdoConnection()->prepare('DELETE FROM ' . self::$table . ' WHERE id = :id')->execute(['id' => $id]);
    }

    private static function expiredSql(string $alias): string
    {
        return '(' . $alias . '.status = \'invited\' AND ' . $alias . '.created_at < NOW() - INTERVAL ' . self::INVITE_TTL_DAYS . ' DAY)';
    }
}
