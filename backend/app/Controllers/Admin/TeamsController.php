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

namespace App\Controllers\Admin;

use App\Chat\Team;
use App\Chat\User;
use App\Chat\TeamRole;
use App\Chat\TeamMember;
use App\Chat\TeamServer;
use App\TeamPermissions;
use App\Chat\TeamResource;
use App\Helpers\ApiResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Read-only admin overview of user teams.
 */
class TeamsController
{
    public function index(Request $request): Response
    {
        $page = max(1, (int) $request->query->get('page', 1));
        $limit = min(100, max(1, (int) $request->query->get('limit', 20)));
        $search = trim((string) $request->query->get('search', ''));
        if (mb_strlen($search) > 100) {
            $search = mb_substr($search, 0, 100);
        }
        $result = Team::adminList($page, $limit, $search);
        $teams = array_map(static fn (array $row): array => [
            'uuid' => $row['uuid'],
            'name' => $row['name'],
            'description' => $row['description'],
            'owner' => ['uuid' => $row['owner_uuid'], 'username' => $row['owner_username'], 'email' => $row['owner_email']],
            'member_count' => (int) $row['member_count'] + 1,
            'server_count' => (int) $row['server_count'],
            'vds_count' => (int) ($row['vds_count'] ?? 0),
            'webspace_count' => (int) ($row['webspace_count'] ?? 0),
            'created_at' => $row['created_at'],
        ], $result['teams']);

        return ApiResponse::success([
            'teams' => $teams,
            'pagination' => [
                'current_page' => $page,
                'per_page' => $limit,
                'total' => $result['total'],
                'total_pages' => max(1, (int) ceil($result['total'] / $limit)),
            ],
        ], 'Teams fetched');
    }

    public function show(Request $request, string $uuid): Response
    {
        $team = Team::getByUuid($uuid);
        if (!$team) {
            return ApiResponse::error('Team not found', 'TEAM_NOT_FOUND', 404);
        }
        $teamId = (int) $team['id'];
        $owner = User::getUserById((int) $team['owner_id']);

        return ApiResponse::success([
            'team' => [
                'uuid' => $team['uuid'],
                'name' => $team['name'],
                'description' => $team['description'],
                'created_at' => $team['created_at'],
                'owner' => $owner ? ['uuid' => $owner['uuid'], 'username' => $owner['username'], 'email' => $owner['email']] : null,
            ],
            'members' => array_map(static fn (array $m): array => [
                'id' => (int) $m['id'],
                'user' => ['uuid' => $m['user_uuid'], 'username' => $m['username'], 'email' => $m['email']],
                'role' => $m['role_name'],
                'status' => $m['status'],
                'joined_at' => $m['joined_at'],
            ], TeamMember::listByTeam($teamId)),
            'roles' => array_map(static fn (array $r): array => [
                'id' => (int) $r['id'],
                'name' => $r['name'],
                'priority' => (int) $r['priority'],
                'permissions' => TeamPermissions::decode($r['permissions']),
            ], TeamRole::listByTeam($teamId)),
            'servers' => array_map(static fn (array $s): array => [
                'uuid' => $s['uuid'],
                'uuidShort' => $s['uuidShort'],
                'name' => $s['name'],
                'owner_username' => $s['owner_username'],
            ], TeamServer::listByTeam($teamId)),
            'vds' => array_map(static fn (array $v): array => [
                'id' => (int) $v['id'],
                'hostname' => $v['hostname'],
                'owner_username' => $v['owner_username'],
            ], TeamResource::listByTeam(TeamResource::VDS, $teamId)),
            'webspaces' => array_map(static fn (array $w): array => [
                'uuidShort' => $w['uuidShort'],
                'name' => $w['name'],
                'owner_username' => $w['owner_username'],
            ], TeamResource::listByTeam(TeamResource::WEBSPACE, $teamId)),
        ], 'Team fetched');
    }
}
