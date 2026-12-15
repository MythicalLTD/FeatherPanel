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

namespace App\Helpers;

use App\Chat\Subuser;
use App\Chat\Database;
use App\TeamPermissions;
use App\Chat\TeamActivity;

/**
 * Team hierarchy and permission math, plus server access granted through teams.
 *
 * Rules:
 * - The team owner ranks above everyone and holds every team and server node.
 * - A member's rank is the priority of their role (0 without a role); their permissions are
 *   the role's nodes plus their custom nodes.
 * - An actor may only act on members and roles strictly below their own rank and may only
 *   grant nodes they hold themselves.
 * - On a server shared with a team, an active member gets the server nodes of their team
 *   permissions (the owner gets all server nodes). It works like a subuser entry and never
 *   grants owner-only actions; the server keeps its owner.
 */
class TeamAccess
{
    public const OWNER_RANK = PHP_INT_MAX;

    /** @var (\Closure(int, int): ?array)|null test hook: user id + server id to team grant */
    public static ?\Closure $serverGrantResolver = null;

    /**
     * Rank of a member in the team hierarchy.
     */
    public static function rank(bool $isOwner, ?array $role): int
    {
        if ($isOwner) {
            return self::OWNER_RANK;
        }

        return $role !== null ? (int) ($role['priority'] ?? 0) : 0;
    }

    /**
     * Effective permission nodes of a member (owner = every node).
     *
     * @return list<string>
     */
    public static function permissions(bool $isOwner, ?array $member, ?array $role): array
    {
        if ($isOwner) {
            return TeamPermissions::all();
        }
        if ($member === null) {
            return [];
        }
        $nodes = array_merge(
            $role !== null ? TeamPermissions::decode($role['permissions'] ?? null) : [],
            TeamPermissions::decode($member['custom_permissions'] ?? null),
        );

        return array_values(array_intersect(array_values(array_unique($nodes)), TeamPermissions::all()));
    }

    /**
     * Whether an actor of rank $actorRank may manage a member or role of rank $targetRank.
     */
    public static function outranks(int $actorRank, int $targetRank): bool
    {
        return $actorRank > $targetRank;
    }

    /**
     * Nodes from $requested that the actor does not hold (empty = allowed).
     *
     * @param list<string> $actorPermissions
     * @param list<string> $requested
     *
     * @return list<string>
     */
    public static function notGrantable(array $actorPermissions, array $requested): array
    {
        return array_values(array_diff($requested, $actorPermissions));
    }

    /**
     * Server access a user gets on one server through teams.
     *
     * @return array{permissions: list<string>, teams: list<array{uuid: string, name: string}>}|null
     */
    public static function serverGrant(int $userId, int $serverId): ?array
    {
        if ($userId <= 0 || $serverId <= 0) {
            return null;
        }
        if (self::$serverGrantResolver !== null) {
            return (self::$serverGrantResolver)($userId, $serverId);
        }

        $map = self::query($userId, $serverId);

        return $map[$serverId] ?? null;
    }

    /**
     * Every server a user reaches through teams, keyed by server id.
     *
     * @return array<int, array{permissions: list<string>, teams: list<array{uuid: string, name: string}>}>
     */
    public static function serverGrantsForUser(int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }

        return self::query($userId, null);
    }

    /**
     * The subuser row for a user on a server, with team permissions merged in. Without a real
     * subuser row but with team access, a synthetic row is returned (id NULL, via_team TRUE).
     */
    public static function effectiveSubuserRow(int $userId, int $serverId, ?array $subuserRow = null, bool $subuserLoaded = false): ?array
    {
        $row = $subuserLoaded ? $subuserRow : Subuser::getSubuserByUserAndServer($userId, $serverId);
        $grant = self::serverGrant($userId, $serverId);

        return self::merge($row, $grant, $userId, $serverId);
    }

    /**
     * Merge a subuser row with a team grant (pure; used by tests too).
     *
     * @param array{permissions: list<string>, teams: list<array{uuid: string, name: string}>}|null $grant
     */
    public static function merge(?array $row, ?array $grant, int $userId, int $serverId): ?array
    {
        if ($grant === null || $grant['permissions'] === []) {
            return $row ?: null;
        }
        if ($row) {
            $own = json_decode((string) ($row['permissions'] ?? '[]'), true);
            $own = is_array($own) ? $own : [];
            $row['permissions'] = json_encode(array_values(array_unique(array_merge($own, $grant['permissions']))));
            $row['teams'] = $grant['teams'];

            return $row;
        }

        return [
            'id' => null,
            'user_id' => $userId,
            'server_id' => $serverId,
            'permissions' => json_encode($grant['permissions']),
            'via_team' => true,
            'teams' => $grant['teams'],
        ];
    }

    /**
     * Fold query rows into per-server grants (pure).
     *
     * @param list<array<string, mixed>> $rows
     *
     * @return array<int, array{permissions: list<string>, teams: list<array{uuid: string, name: string}>}>
     */
    public static function buildGrants(array $rows, int $userId, string $idColumn = 'server_id', ?\Closure $filter = null): array
    {
        $filter ??= TeamPermissions::onlyServer(...);
        $grants = [];
        foreach ($rows as $row) {
            $isOwner = (int) ($row['owner_id'] ?? 0) === $userId;
            $member = $row['member_id'] !== null ? ['custom_permissions' => $row['custom_permissions'] ?? null] : null;
            $role = ($row['role_permissions'] ?? null) !== null ? ['permissions' => $row['role_permissions']] : null;
            $nodes = $filter(self::permissions($isOwner, $member, $role));
            if ($nodes === []) {
                continue;
            }
            $sid = (int) $row[$idColumn];
            $grants[$sid] ??= ['permissions' => [], 'teams' => []];
            $grants[$sid]['permissions'] = array_values(array_unique(array_merge($grants[$sid]['permissions'], $nodes)));
            $grants[$sid]['teams'][] = ['uuid' => (string) $row['uuid'], 'name' => (string) $row['name']];
        }

        return $grants;
    }

    /**
     * @return array<int, array{permissions: list<string>, teams: list<array{uuid: string, name: string}>}>
     */
    /**
     * Stops sharing a server ("server"), VDS ("vds") or WebSpace ("webspace") with every team, for when it
     * gets a new owner: the teams were chosen by the old one. Each team's activity log records it.
     *
     * @return int how many teams it was removed from
     */
    public static function unshareFromAllTeams(string $kind, int $resourceId, string $name, ?int $actorId): int
    {
        [$table, $column] = match ($kind) {
            'server' => ['featherpanel_team_servers', 'server_id'],
            'vds' => ['featherpanel_team_vm_instances', 'vm_instance_id'],
            'webspace' => ['featherpanel_team_webspaces', 'webspace_id'],
            default => throw new \InvalidArgumentException('Unknown team resource kind: ' . $kind),
        };
        try {
            $pdo = Database::getPdoConnection();
            $stmt = $pdo->prepare('SELECT team_id FROM ' . $table . ' WHERE ' . $column . ' = :id');
            $stmt->execute(['id' => $resourceId]);
            $teamIds = array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
            if ($teamIds === []) {
                return 0;
            }
            $pdo->prepare('DELETE FROM ' . $table . ' WHERE ' . $column . ' = :id')->execute(['id' => $resourceId]);
        } catch (\Throwable) {
            // Teams tables missing (migrations not applied yet): nothing is shared.
            return 0;
        }
        foreach ($teamIds as $teamId) {
            TeamActivity::log($teamId, $actorId, $kind . '.detached', [$kind => $name, 'reason' => 'owner_changed'], null);
        }

        return count($teamIds);
    }

    /**
     * VDS access a user gets on one VDS through teams (VDS subuser permissions, no prefix).
     *
     * @return array{permissions: list<string>, teams: list<array{uuid: string, name: string}>}|null
     */
    public static function vdsGrant(int $userId, int $vmInstanceId): ?array
    {
        if ($userId <= 0 || $vmInstanceId <= 0) {
            return null;
        }

        return self::resourceQuery('featherpanel_team_vm_instances', 'vm_instance_id', $userId, $vmInstanceId, TeamPermissions::onlyVds(...))[$vmInstanceId] ?? null;
    }

    /**
     * Every VDS a user reaches through teams, keyed by VM instance id.
     *
     * @return array<int, array{permissions: list<string>, teams: list<array{uuid: string, name: string}>}>
     */
    public static function vdsGrantsForUser(int $userId): array
    {
        return $userId > 0 ? self::resourceQuery('featherpanel_team_vm_instances', 'vm_instance_id', $userId, null, TeamPermissions::onlyVds(...)) : [];
    }

    /**
     * WebSpace access a user gets on one WebSpace through teams (WebSpace subuser permissions, no prefix).
     *
     * @return array{permissions: list<string>, teams: list<array{uuid: string, name: string}>}|null
     */
    public static function webspaceGrant(int $userId, int $webspaceId): ?array
    {
        if ($userId <= 0 || $webspaceId <= 0) {
            return null;
        }

        return self::resourceQuery('featherpanel_team_webspaces', 'webspace_id', $userId, $webspaceId, TeamPermissions::onlyWebspace(...))[$webspaceId] ?? null;
    }

    /**
     * Every WebSpace a user reaches through teams, keyed by WebSpace id.
     *
     * @return array<int, array{permissions: list<string>, teams: list<array{uuid: string, name: string}>}>
     */
    public static function webspaceGrantsForUser(int $userId): array
    {
        return $userId > 0 ? self::resourceQuery('featherpanel_team_webspaces', 'webspace_id', $userId, null, TeamPermissions::onlyWebspace(...)) : [];
    }

    /**
     * @return array<int, array{permissions: list<string>, teams: list<array{uuid: string, name: string}>}>
     */
    private static function query(int $userId, ?int $serverId): array
    {
        return self::resourceQuery('featherpanel_team_servers', 'server_id', $userId, $serverId, TeamPermissions::onlyServer(...));
    }

    /**
     * Team grants of a user on resources linked through $linkTable ($column = resource id).
     *
     * @param \Closure(list<string>): list<string> $filter the team nodes that apply to this kind of resource
     *
     * @return array<int, array{permissions: list<string>, teams: list<array{uuid: string, name: string}>}>
     */
    private static function resourceQuery(string $linkTable, string $column, int $userId, ?int $resourceId, \Closure $filter): array
    {
        try {
            $sql = 'SELECT ts.' . $column . ' AS resource_id, t.uuid, t.name, t.owner_id, m.custom_permissions, r.permissions AS role_permissions, m.id AS member_id
                FROM ' . $linkTable . ' ts
                JOIN featherpanel_teams t ON t.id = ts.team_id
                LEFT JOIN featherpanel_team_members m ON m.team_id = t.id AND m.user_id = :uid AND m.status = \'active\'
                LEFT JOIN featherpanel_team_roles r ON r.id = m.role_id
                WHERE (t.owner_id = :uid2 OR m.id IS NOT NULL)';
            $params = ['uid' => $userId, 'uid2' => $userId];
            if ($resourceId !== null) {
                $sql .= ' AND ts.' . $column . ' = :rid';
                $params['rid'] = $resourceId;
            }
            $stmt = Database::getPdoConnection()->prepare($sql);
            $stmt->execute($params);
            $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\Throwable) {
            // Teams tables missing (migrations not applied yet): no team access.
            return [];
        }

        return self::buildGrants($rows, $userId, 'resource_id', $filter);
    }
}
