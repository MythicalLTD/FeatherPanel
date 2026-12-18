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

namespace App\Services\FeatherProxy;

use App\Chat\Team;
use App\Chat\TeamServer;
use App\TeamPermissions;
use App\Helpers\TeamAccess;
use App\Chat\PrivateNetwork;

/**
 * Who may manage a private network and which networks a server may join.
 *
 * - A personal network (owner_id) is managed by its owner, and takes servers its owner can manage.
 * - A team network (team_id) is managed by team members holding team.networks.manage, and takes
 *   the servers shared with that team.
 * - An admin network (no owner, no team) is managed in the admin area; when user_joinable is on,
 *   anyone who can manage a server may attach it.
 */
final class NetworkAccess
{
    /**
     * Ids of the teams where the user may manage networks.
     *
     * @return list<int>
     */
    public static function managedTeamIds(int $userId): array
    {
        $ids = [];
        foreach (Team::listForUser($userId) as $team) {
            $isOwner = (int) $team['owner_id'] === $userId;
            $member = $team['member_id'] !== null ? ['custom_permissions' => $team['member_custom_permissions']] : null;
            $role = $team['member_role_id'] !== null ? ['permissions' => $team['role_permissions'], 'priority' => $team['role_priority']] : null;
            if (in_array(TeamPermissions::NETWORKS_MANAGE, TeamAccess::permissions($isOwner, $member, $role), true)) {
                $ids[] = (int) $team['id'];
            }
        }

        return $ids;
    }

    /** @return list<array{id: int, uuid: string, name: string}> teams where the user may manage networks */
    public static function managedTeams(int $userId): array
    {
        $out = [];
        $ids = self::managedTeamIds($userId);
        foreach (Team::listForUser($userId) as $team) {
            if (in_array((int) $team['id'], $ids, true)) {
                $out[] = ['id' => (int) $team['id'], 'uuid' => (string) $team['uuid'], 'name' => (string) $team['name']];
            }
        }

        return $out;
    }

    public static function canManage(int $userId, array $network): bool
    {
        if ($network['owner_id'] !== null) {
            return $network['owner_id'] === $userId;
        }
        if ($network['team_id'] !== null) {
            return in_array($network['team_id'], self::managedTeamIds($userId), true);
        }

        return false;
    }

    /**
     * Whether the user may attach this server to the network. The caller has already checked
     * that the user may manage the server itself.
     */
    public static function canAttach(int $userId, array $network, array $server): bool
    {
        if ($network['owner_id'] !== null) {
            return $network['owner_id'] === $userId;
        }
        if ($network['team_id'] !== null) {
            return in_array($network['team_id'], self::managedTeamIds($userId), true)
                && TeamServer::isAttached($network['team_id'], (int) $server['id']);
        }

        return $network['user_joinable'];
    }

    /**
     * Networks the user could attach this server to.
     *
     * @return list<array<string, mixed>>
     */
    public static function availableForServer(int $userId, array $server): array
    {
        $teamIds = self::managedTeamIds($userId);
        $out = [];
        foreach (array_merge(PrivateNetwork::listForUser($userId, $teamIds), PrivateNetwork::listJoinable()) as $network) {
            if (!isset($out[$network['id']]) && self::canAttach($userId, $network, $server)) {
                $out[$network['id']] = $network;
            }
        }

        return array_values($out);
    }
}
