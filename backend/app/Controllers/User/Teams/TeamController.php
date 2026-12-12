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

namespace App\Controllers\User\Teams;

use App\Chat\Team;
use App\Chat\User;
use App\Chat\Server;
use App\Chat\Activity;
use App\Chat\TeamRole;
use App\Chat\TeamMember;
use App\Chat\TeamServer;
use App\TeamPermissions;
use App\Chat\TeamActivity;
use App\Helpers\TeamAccess;
use App\Helpers\ApiResponse;
use App\Helpers\FeatureFlags;
use App\CloudFlare\CloudFlareRealIP;
use App\Helpers\SubuserPermissionChecker;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use App\Services\Servers\UserServerAccessRevoker;

/**
 * Teams: shared server access with a role hierarchy.
 *
 * Every endpoint resolves the caller's place in the team first (owner, active member or
 * nothing). Callers outside the team get TEAM_NOT_FOUND so team UUIDs reveal nothing.
 */
class TeamController
{
    private const MAX_PRIORITY = 1000000;

    public function index(Request $request): Response
    {
        $disabled = FeatureFlags::check(FeatureFlags::TEAMS);
        if ($disabled !== null) {
            return $disabled;
        }

        $user = $this->user($request);
        $teams = [];
        foreach (Team::listForUser((int) $user['id']) as $row) {
            $isOwner = (int) $row['owner_id'] === (int) $user['id'];
            $role = !$isOwner && $row['member_role_id'] !== null ? ['priority' => $row['role_priority'], 'permissions' => $row['role_permissions']] : null;
            $member = $isOwner ? null : ['custom_permissions' => $row['member_custom_permissions']];
            $teams[] = [
                'uuid' => $row['uuid'],
                'name' => $row['name'],
                'description' => $row['description'],
                'is_owner' => $isOwner,
                'role' => $role !== null ? ['name' => $row['role_name'], 'priority' => (int) $row['role_priority']] : null,
                'permissions' => TeamAccess::permissions($isOwner, $member, $role),
                'member_count' => (int) $row['member_count'] + 1,
                'server_count' => (int) $row['server_count'],
                'created_at' => $row['created_at'],
            ];
        }

        return ApiResponse::success([
            'teams' => $teams,
            'invites' => $this->presentInvites((int) $user['id']),
        ], 'Teams fetched');
    }

    public function invites(Request $request): Response
    {
        $disabled = FeatureFlags::check(FeatureFlags::TEAMS);
        if ($disabled !== null) {
            return $disabled;
        }

        $user = $this->user($request);

        return ApiResponse::success(['invites' => $this->presentInvites((int) $user['id'])], 'Invites fetched');
    }

    public function store(Request $request): Response
    {
        $disabled = FeatureFlags::check(FeatureFlags::TEAMS);
        if ($disabled !== null) {
            return $disabled;
        }

        $user = $this->user($request);
        $body = $this->body($request);
        $fields = $this->validateTeamFields($body, true);
        if ($fields instanceof Response) {
            return $fields;
        }
        if (Team::countOwnedBy((int) $user['id']) >= Team::MAX_OWNED_TEAMS) {
            return ApiResponse::error('You reached the maximum number of teams', 'TEAM_LIMIT_REACHED', 400);
        }

        $team = Team::create((int) $user['id'], (string) $fields['name'], $fields['description'] ?? null);
        if ($team === null) {
            return ApiResponse::error('Failed to create team', 'TEAM_CREATE_FAILED', 500);
        }
        foreach (TeamPermissions::defaultRoles() as $preset) {
            TeamRole::create((int) $team['id'], $preset['name'], $preset['permissions'], $preset['priority'], $preset['is_default']);
        }

        $this->log((int) $team['id'], $user, 'team.created', ['name' => $team['name']]);
        Activity::createActivity([
            'user_uuid' => $user['uuid'],
            'name' => 'team_created',
            'context' => 'Created team: ' . $team['name'],
            'ip_address' => CloudFlareRealIP::getRealIP(),
        ]);

        return ApiResponse::success(['team' => $this->presentTeamSummary($team)], 'Team created', 201);
    }

    public function show(Request $request, string $uuid): Response
    {
        $disabled = FeatureFlags::check(FeatureFlags::TEAMS);
        if ($disabled !== null) {
            return $disabled;
        }

        $ctx = $this->context($request, $uuid);
        if ($ctx instanceof Response) {
            return $ctx;
        }

        return ApiResponse::success($this->detail($ctx), 'Team fetched');
    }

    public function update(Request $request, string $uuid): Response
    {
        $disabled = FeatureFlags::check(FeatureFlags::TEAMS);
        if ($disabled !== null) {
            return $disabled;
        }

        $ctx = $this->context($request, $uuid);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        if ($denied = $this->requirePermission($ctx, TeamPermissions::SETTINGS_UPDATE)) {
            return $denied;
        }
        $fields = $this->validateTeamFields($this->body($request), false);
        if ($fields instanceof Response) {
            return $fields;
        }
        if ($fields === []) {
            return ApiResponse::error('Nothing to update', 'TEAM_NOTHING_TO_UPDATE', 400);
        }
        Team::update((int) $ctx['team']['id'], $fields);
        $this->log((int) $ctx['team']['id'], $ctx['user'], 'team.updated', array_keys($fields) === ['description'] ? ['fields' => ['description']] : ['fields' => array_keys($fields), 'name' => $fields['name'] ?? $ctx['team']['name']]);

        $team = Team::getById((int) $ctx['team']['id']);

        return ApiResponse::success(['team' => $this->presentTeamSummary($team ?? $ctx['team'])], 'Team updated');
    }

    public function destroy(Request $request, string $uuid): Response
    {
        $disabled = FeatureFlags::check(FeatureFlags::TEAMS);
        if ($disabled !== null) {
            return $disabled;
        }

        $ctx = $this->context($request, $uuid);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        if (!$ctx['is_owner']) {
            return ApiResponse::error('Only the team owner can delete the team', 'TEAM_OWNER_ONLY', 403);
        }
        $teamId = (int) $ctx['team']['id'];
        $members = array_filter(TeamMember::listByTeam($teamId), static fn (array $m): bool => $m['status'] === TeamMember::STATUS_ACTIVE);
        $servers = $this->teamServerRows($teamId);

        if (!Team::delete($teamId)) {
            return ApiResponse::error('Failed to delete team', 'TEAM_DELETE_FAILED', 500);
        }
        foreach ($members as $member) {
            $this->revokeSessions(['uuid' => $member['user_uuid'], 'id' => (int) $member['user_id']], $servers);
        }
        Activity::createActivity([
            'user_uuid' => $ctx['user']['uuid'],
            'name' => 'team_deleted',
            'context' => 'Deleted team: ' . $ctx['team']['name'],
            'ip_address' => CloudFlareRealIP::getRealIP(),
        ]);

        return ApiResponse::success([], 'Team deleted');
    }

    public function transfer(Request $request, string $uuid): Response
    {
        $disabled = FeatureFlags::check(FeatureFlags::TEAMS);
        if ($disabled !== null) {
            return $disabled;
        }

        $ctx = $this->context($request, $uuid);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        if (!$ctx['is_owner']) {
            return ApiResponse::error('Only the team owner can transfer ownership', 'TEAM_OWNER_ONLY', 403);
        }
        $body = $this->body($request);
        $targetUuid = is_string($body['user_uuid'] ?? null) ? $body['user_uuid'] : '';
        $target = $targetUuid !== '' ? User::getUserByUuid($targetUuid) : null;
        $teamId = (int) $ctx['team']['id'];
        $targetMember = $target ? TeamMember::getByTeamAndUser($teamId, (int) $target['id']) : null;
        if (!$target || !$targetMember || $targetMember['status'] !== TeamMember::STATUS_ACTIVE) {
            return ApiResponse::error('The new owner must be an active member of the team', 'TEAM_TRANSFER_TARGET_INVALID', 400);
        }

        // The previous owner stays in the team with the highest role.
        $roles = TeamRole::listByTeam($teamId);
        $topRoleId = $roles !== [] ? (int) $roles[0]['id'] : null;
        TeamMember::delete((int) $targetMember['id']);
        Team::update($teamId, ['owner_id' => (int) $target['id']]);
        TeamMember::create($teamId, (int) $ctx['user']['id'], $topRoleId, null, TeamMember::STATUS_ACTIVE, null);
        $this->log($teamId, $ctx['user'], 'team.ownership_transferred', ['to' => $target['username']]);

        return ApiResponse::success([], 'Ownership transferred');
    }

    public function leave(Request $request, string $uuid): Response
    {
        $disabled = FeatureFlags::check(FeatureFlags::TEAMS);
        if ($disabled !== null) {
            return $disabled;
        }

        $ctx = $this->context($request, $uuid);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        if ($ctx['is_owner']) {
            return ApiResponse::error('The owner cannot leave the team; transfer ownership or delete it', 'TEAM_OWNER_CANNOT_LEAVE', 400);
        }
        TeamMember::delete((int) $ctx['member']['id']);
        $this->revokeSessions($ctx['user'], $this->teamServerRows((int) $ctx['team']['id']));
        $this->log((int) $ctx['team']['id'], $ctx['user'], 'member.left', ['username' => $ctx['user']['username']]);

        return ApiResponse::success([], 'Left team');
    }

    public function respondInvite(Request $request, string $uuid, bool $accept): Response
    {
        $disabled = FeatureFlags::check(FeatureFlags::TEAMS);
        if ($disabled !== null) {
            return $disabled;
        }

        $user = $this->user($request);
        $team = Team::getByUuid($uuid);
        $member = $team ? TeamMember::getByTeamAndUser((int) $team['id'], (int) $user['id']) : null;
        if (!$team || !$member || $member['status'] !== TeamMember::STATUS_INVITED) {
            return ApiResponse::error('Invitation not found', 'TEAM_INVITE_NOT_FOUND', 404);
        }
        if ($accept) {
            TeamMember::update((int) $member['id'], ['status' => TeamMember::STATUS_ACTIVE]);
            $this->log((int) $team['id'], $user, 'member.joined', ['username' => $user['username']]);

            return ApiResponse::success(['team' => $this->presentTeamSummary($team)], 'Invitation accepted');
        }
        TeamMember::delete((int) $member['id']);
        $this->log((int) $team['id'], $user, 'member.declined', ['username' => $user['username']]);

        return ApiResponse::success([], 'Invitation declined');
    }

    public function inviteMember(Request $request, string $uuid): Response
    {
        $disabled = FeatureFlags::check(FeatureFlags::TEAMS);
        if ($disabled !== null) {
            return $disabled;
        }

        $ctx = $this->context($request, $uuid);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        if ($denied = $this->requirePermission($ctx, TeamPermissions::MEMBERS_INVITE)) {
            return $denied;
        }
        $teamId = (int) $ctx['team']['id'];
        $body = $this->body($request);
        $identifier = is_string($body['identifier'] ?? null) ? trim($body['identifier']) : '';
        if ($identifier === '' || strlen($identifier) > 255) {
            return ApiResponse::error('Enter a username or email address', 'TEAM_INVITE_IDENTIFIER_REQUIRED', 400);
        }
        $target = str_contains($identifier, '@') ? User::getUserByEmail($identifier) : User::getUserByUsername($identifier);
        if (!$target || ($target['deleted'] ?? 'false') === 'true') {
            return ApiResponse::error('No user found with that username or email', 'TEAM_INVITE_USER_NOT_FOUND', 404);
        }
        if ((int) $target['id'] === (int) $ctx['team']['owner_id']) {
            return ApiResponse::error('This user already owns the team', 'TEAM_MEMBER_EXISTS', 409);
        }
        if (TeamMember::getByTeamAndUser($teamId, (int) $target['id'])) {
            return ApiResponse::error('This user is already a member or has a pending invitation', 'TEAM_MEMBER_EXISTS', 409);
        }
        if (TeamMember::countByTeam($teamId) >= Team::MAX_MEMBERS) {
            return ApiResponse::error('This team reached the maximum number of members', 'TEAM_MEMBER_LIMIT_REACHED', 400);
        }

        $roleId = null;
        $hasRoleField = array_key_exists('role_id', $body);
        if ($hasRoleField && $body['role_id'] !== null && $body['role_id'] !== '') {
            $roleId = (int) $body['role_id'];
        } elseif (!$hasRoleField && !array_key_exists('custom_permissions', $body)) {
            $default = TeamRole::getDefault($teamId);
            if (
                $default && TeamAccess::outranks($ctx['rank'], (int) $default['priority'])
                && TeamAccess::notGrantable($ctx['permissions'], TeamPermissions::decode($default['permissions'])) === []
            ) {
                $roleId = (int) $default['id'];
            }
        }
        $assignment = $this->validateAssignment($ctx, $roleId, $body['custom_permissions'] ?? null, null);
        if ($assignment instanceof Response) {
            return $assignment;
        }

        $id = TeamMember::create($teamId, (int) $target['id'], $assignment['role_id'], $assignment['custom_permissions'], TeamMember::STATUS_INVITED, (int) $ctx['user']['id']);
        if ($id === false) {
            return ApiResponse::error('Failed to invite member', 'TEAM_INVITE_FAILED', 500);
        }
        $this->log($teamId, $ctx['user'], 'member.invited', [
            'username' => $target['username'],
            'role' => $assignment['role']['name'] ?? null,
        ]);

        return ApiResponse::success(['member_id' => $id], 'Invitation sent', 201);
    }

    public function updateMember(Request $request, string $uuid, int $memberId): Response
    {
        $disabled = FeatureFlags::check(FeatureFlags::TEAMS);
        if ($disabled !== null) {
            return $disabled;
        }

        $ctx = $this->context($request, $uuid);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        if ($denied = $this->requirePermission($ctx, TeamPermissions::MEMBERS_MANAGE)) {
            return $denied;
        }
        $teamId = (int) $ctx['team']['id'];
        $target = TeamMember::getForTeam($teamId, $memberId);
        if (!$target) {
            return ApiResponse::error('Member not found', 'TEAM_MEMBER_NOT_FOUND', 404);
        }
        if ((int) $target['user_id'] === (int) $ctx['user']['id']) {
            return ApiResponse::error('You cannot change your own role', 'TEAM_CANNOT_EDIT_SELF', 403);
        }
        $targetRole = $target['role_id'] !== null ? TeamRole::getById((int) $target['role_id']) : null;
        if (!TeamAccess::outranks($ctx['rank'], TeamAccess::rank(false, $targetRole))) {
            return ApiResponse::error('You can only manage members ranked below you', 'TEAM_HIERARCHY_DENIED', 403);
        }

        $body = $this->body($request);
        $roleId = array_key_exists('role_id', $body)
            ? (($body['role_id'] === null || $body['role_id'] === '') ? null : (int) $body['role_id'])
            : ($target['role_id'] !== null ? (int) $target['role_id'] : null);
        $custom = array_key_exists('custom_permissions', $body) ? $body['custom_permissions'] : TeamPermissions::decode($target['custom_permissions']);
        if (!array_key_exists('custom_permissions', $body) && $target['custom_permissions'] === null) {
            $custom = null;
        }
        $assignment = $this->validateAssignment($ctx, $roleId, $custom, $target);
        if ($assignment instanceof Response) {
            return $assignment;
        }

        TeamMember::update($memberId, ['role_id' => $assignment['role_id'], 'custom_permissions' => $assignment['custom_permissions']]);
        $user = User::getUserById((int) $target['user_id']);
        if ($user && $target['status'] === TeamMember::STATUS_ACTIVE) {
            $this->revokeSessions($user, $this->teamServerRows($teamId));
        }
        $this->log($teamId, $ctx['user'], 'member.updated', [
            'username' => $user['username'] ?? null,
            'from_role' => $targetRole['name'] ?? null,
            'role' => $assignment['role']['name'] ?? null,
            'custom_permissions' => $assignment['custom_permissions'] !== null ? count($assignment['custom_permissions']) : 0,
        ]);

        return ApiResponse::success([], 'Member updated');
    }

    public function removeMember(Request $request, string $uuid, int $memberId): Response
    {
        $disabled = FeatureFlags::check(FeatureFlags::TEAMS);
        if ($disabled !== null) {
            return $disabled;
        }

        $ctx = $this->context($request, $uuid);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        $teamId = (int) $ctx['team']['id'];
        $target = TeamMember::getForTeam($teamId, $memberId);
        if (!$target) {
            return ApiResponse::error('Member not found', 'TEAM_MEMBER_NOT_FOUND', 404);
        }
        $isInvite = $target['status'] === TeamMember::STATUS_INVITED;
        $canRemove = in_array(TeamPermissions::MEMBERS_MANAGE, $ctx['permissions'], true)
            || ($isInvite && in_array(TeamPermissions::MEMBERS_INVITE, $ctx['permissions'], true));
        if (!$canRemove) {
            return ApiResponse::error('You do not have permission to do this in the team', 'TEAM_PERMISSION_DENIED', 403);
        }
        if ((int) $target['user_id'] === (int) $ctx['user']['id']) {
            return ApiResponse::error('Use leave to remove yourself from the team', 'TEAM_CANNOT_EDIT_SELF', 403);
        }
        $targetRole = $target['role_id'] !== null ? TeamRole::getById((int) $target['role_id']) : null;
        if (!TeamAccess::outranks($ctx['rank'], TeamAccess::rank(false, $targetRole))) {
            return ApiResponse::error('You can only manage members ranked below you', 'TEAM_HIERARCHY_DENIED', 403);
        }

        TeamMember::delete($memberId);
        $user = User::getUserById((int) $target['user_id']);
        if ($user && !$isInvite) {
            $this->revokeSessions($user, $this->teamServerRows($teamId));
        }
        $this->log($teamId, $ctx['user'], $isInvite ? 'member.invite_cancelled' : 'member.removed', ['username' => $user['username'] ?? null]);

        return ApiResponse::success([], $isInvite ? 'Invitation cancelled' : 'Member removed');
    }

    public function roles(Request $request, string $uuid): Response
    {
        $disabled = FeatureFlags::check(FeatureFlags::TEAMS);
        if ($disabled !== null) {
            return $disabled;
        }

        $ctx = $this->context($request, $uuid);
        if ($ctx instanceof Response) {
            return $ctx;
        }

        return ApiResponse::success(['roles' => $this->presentRoles($ctx)], 'Roles fetched');
    }

    public function createRole(Request $request, string $uuid): Response
    {
        $disabled = FeatureFlags::check(FeatureFlags::TEAMS);
        if ($disabled !== null) {
            return $disabled;
        }

        $ctx = $this->context($request, $uuid);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        if ($denied = $this->requirePermission($ctx, TeamPermissions::ROLES_MANAGE)) {
            return $denied;
        }
        $teamId = (int) $ctx['team']['id'];
        if (TeamRole::countByTeam($teamId) >= Team::MAX_ROLES) {
            return ApiResponse::error('This team reached the maximum number of roles', 'TEAM_ROLE_LIMIT_REACHED', 400);
        }
        $fields = $this->validateRoleFields($ctx, $this->body($request), null);
        if ($fields instanceof Response) {
            return $fields;
        }
        $id = TeamRole::create($teamId, $fields['name'], $fields['permissions'], $fields['priority'], (bool) ($fields['is_default'] ?? false));
        if ($id === false) {
            return ApiResponse::error('Failed to create role', 'TEAM_ROLE_CREATE_FAILED', 500);
        }
        $this->log($teamId, $ctx['user'], 'role.created', ['name' => $fields['name'], 'priority' => $fields['priority']]);

        return ApiResponse::success(['role_id' => $id], 'Role created', 201);
    }

    public function updateRole(Request $request, string $uuid, int $roleId): Response
    {
        $disabled = FeatureFlags::check(FeatureFlags::TEAMS);
        if ($disabled !== null) {
            return $disabled;
        }

        $ctx = $this->context($request, $uuid);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        if ($denied = $this->requirePermission($ctx, TeamPermissions::ROLES_MANAGE)) {
            return $denied;
        }
        $teamId = (int) $ctx['team']['id'];
        $role = TeamRole::getForTeam($teamId, $roleId);
        if (!$role) {
            return ApiResponse::error('Role not found', 'TEAM_ROLE_NOT_FOUND', 404);
        }
        if (!TeamAccess::outranks($ctx['rank'], (int) $role['priority'])) {
            return ApiResponse::error('You can only manage roles ranked below you', 'TEAM_HIERARCHY_DENIED', 403);
        }
        $fields = $this->validateRoleFields($ctx, $this->body($request), $role);
        if ($fields instanceof Response) {
            return $fields;
        }
        TeamRole::update($roleId, ['name' => $fields['name'], 'permissions' => $fields['permissions'], 'priority' => $fields['priority']]);
        if (!empty($fields['is_default'])) {
            TeamRole::setDefault($teamId, $roleId);
        }

        $removed = array_diff(TeamPermissions::onlyServer(TeamPermissions::decode($role['permissions'])), $fields['permissions']);
        if ($removed !== []) {
            $servers = $this->teamServerRows($teamId);
            foreach (TeamMember::listByTeam($teamId) as $m) {
                if ((int) ($m['role_id'] ?? 0) === $roleId && $m['status'] === TeamMember::STATUS_ACTIVE) {
                    $this->revokeSessions(['uuid' => $m['user_uuid'], 'id' => (int) $m['user_id']], $servers);
                }
            }
        }
        $this->log($teamId, $ctx['user'], 'role.updated', ['name' => $fields['name'], 'priority' => $fields['priority']]);

        return ApiResponse::success([], 'Role updated');
    }

    public function deleteRole(Request $request, string $uuid, int $roleId): Response
    {
        $disabled = FeatureFlags::check(FeatureFlags::TEAMS);
        if ($disabled !== null) {
            return $disabled;
        }

        $ctx = $this->context($request, $uuid);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        if ($denied = $this->requirePermission($ctx, TeamPermissions::ROLES_MANAGE)) {
            return $denied;
        }
        $teamId = (int) $ctx['team']['id'];
        $role = TeamRole::getForTeam($teamId, $roleId);
        if (!$role) {
            return ApiResponse::error('Role not found', 'TEAM_ROLE_NOT_FOUND', 404);
        }
        if (!TeamAccess::outranks($ctx['rank'], (int) $role['priority'])) {
            return ApiResponse::error('You can only manage roles ranked below you', 'TEAM_HIERARCHY_DENIED', 403);
        }
        $servers = $this->teamServerRows($teamId);
        $affected = array_filter(TeamMember::listByTeam($teamId), static fn (array $m): bool => (int) ($m['role_id'] ?? 0) === $roleId && $m['status'] === TeamMember::STATUS_ACTIVE);
        TeamRole::delete($roleId);
        foreach ($affected as $m) {
            $this->revokeSessions(['uuid' => $m['user_uuid'], 'id' => (int) $m['user_id']], $servers);
        }
        $this->log($teamId, $ctx['user'], 'role.deleted', ['name' => $role['name']]);

        return ApiResponse::success([], 'Role deleted');
    }

    public function servers(Request $request, string $uuid): Response
    {
        $disabled = FeatureFlags::check(FeatureFlags::TEAMS);
        if ($disabled !== null) {
            return $disabled;
        }

        $ctx = $this->context($request, $uuid);
        if ($ctx instanceof Response) {
            return $ctx;
        }

        return ApiResponse::success(['servers' => $this->presentServers($ctx)], 'Servers fetched');
    }

    public function availableServers(Request $request, string $uuid): Response
    {
        $disabled = FeatureFlags::check(FeatureFlags::TEAMS);
        if ($disabled !== null) {
            return $disabled;
        }

        $ctx = $this->context($request, $uuid);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        if ($denied = $this->requirePermission($ctx, TeamPermissions::SERVERS_MANAGE)) {
            return $denied;
        }
        $teamId = (int) $ctx['team']['id'];
        $out = [];
        foreach (Server::getServersByOwnerId((int) $ctx['user']['id']) as $server) {
            if (Server::isSystem($server) || TeamServer::isAttached($teamId, (int) $server['id'])) {
                continue;
            }
            $out[] = ['uuidShort' => $server['uuidShort'], 'name' => $server['name'], 'description' => $server['description'] ?? null];
        }
        usort($out, static fn (array $a, array $b): int => strcasecmp((string) $a['name'], (string) $b['name']));

        return ApiResponse::success(['servers' => $out], 'Servers fetched');
    }

    public function attachServer(Request $request, string $uuid): Response
    {
        $disabled = FeatureFlags::check(FeatureFlags::TEAMS);
        if ($disabled !== null) {
            return $disabled;
        }

        $ctx = $this->context($request, $uuid);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        if ($denied = $this->requirePermission($ctx, TeamPermissions::SERVERS_MANAGE)) {
            return $denied;
        }
        $teamId = (int) $ctx['team']['id'];
        $body = $this->body($request);
        $short = is_string($body['server'] ?? null) ? trim($body['server']) : '';
        $server = $short !== '' && strlen($short) <= 36 ? Server::getServerByUuidShort($short) : null;
        if (!$server || Server::isSystem($server)) {
            return ApiResponse::error('Server not found', 'TEAM_SERVER_NOT_FOUND', 404);
        }
        // Only the server owner (or staff that may manage every server) can share it.
        if (!SubuserPermissionChecker::hasFullAccess((int) $ctx['user']['id'], (int) $server['id'])) {
            return ApiResponse::error('You can only add servers you own', 'TEAM_SERVER_NOT_OWNED', 403);
        }
        if (TeamServer::isAttached($teamId, (int) $server['id'])) {
            return ApiResponse::error('This server is already shared with the team', 'TEAM_SERVER_ALREADY_ATTACHED', 409);
        }
        if (TeamServer::countByTeam($teamId) >= Team::MAX_SERVERS) {
            return ApiResponse::error('This team reached the maximum number of servers', 'TEAM_SERVER_LIMIT_REACHED', 400);
        }
        TeamServer::attach($teamId, (int) $server['id'], (int) $ctx['user']['id']);
        $this->log($teamId, $ctx['user'], 'server.attached', ['server' => $server['name'], 'uuidShort' => $server['uuidShort']]);

        return ApiResponse::success([], 'Server added to team', 201);
    }

    public function detachServer(Request $request, string $uuid, string $serverShort): Response
    {
        $disabled = FeatureFlags::check(FeatureFlags::TEAMS);
        if ($disabled !== null) {
            return $disabled;
        }

        $ctx = $this->context($request, $uuid);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        $teamId = (int) $ctx['team']['id'];
        $server = strlen($serverShort) <= 36 ? Server::getServerByUuidShort($serverShort) : null;
        if (!$server || !TeamServer::isAttached($teamId, (int) $server['id'])) {
            return ApiResponse::error('Server not found', 'TEAM_SERVER_NOT_FOUND', 404);
        }
        $ownsServer = (int) ($server['owner_id'] ?? 0) === (int) $ctx['user']['id'];
        if (!$ownsServer && ($denied = $this->requirePermission($ctx, TeamPermissions::SERVERS_MANAGE))) {
            return $denied;
        }
        TeamServer::detach($teamId, (int) $server['id']);

        $owner = User::getUserById((int) $ctx['team']['owner_id']);
        $people = $owner ? [$owner] : [];
        foreach (TeamMember::listByTeam($teamId) as $m) {
            if ($m['status'] === TeamMember::STATUS_ACTIVE) {
                $people[] = ['uuid' => $m['user_uuid'], 'id' => (int) $m['user_id']];
            }
        }
        foreach ($people as $person) {
            if ((int) $person['id'] !== (int) ($server['owner_id'] ?? 0) && !SubuserPermissionChecker::isSubuser((int) $person['id'], (int) $server['id'])) {
                $this->revokeSessions($person, [$server]);
            }
        }
        $this->log($teamId, $ctx['user'], 'server.detached', ['server' => $server['name'], 'uuidShort' => $server['uuidShort']]);

        return ApiResponse::success([], 'Server removed from team');
    }

    public function activity(Request $request, string $uuid): Response
    {
        $disabled = FeatureFlags::check(FeatureFlags::TEAMS);
        if ($disabled !== null) {
            return $disabled;
        }

        $ctx = $this->context($request, $uuid);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        if ($denied = $this->requirePermission($ctx, TeamPermissions::ACTIVITY_READ)) {
            return $denied;
        }
        $page = max(1, (int) $request->query->get('page', 1));
        $limit = min(100, max(1, (int) $request->query->get('limit', 20)));
        $result = TeamActivity::paginate((int) $ctx['team']['id'], $page, $limit);
        $items = [];
        foreach ($result['activities'] as $row) {
            $meta = $row['metadata'] !== null ? json_decode((string) $row['metadata'], true) : null;
            $items[] = [
                'id' => (int) $row['id'],
                'event' => $row['event'],
                'metadata' => is_array($meta) ? $meta : null,
                'ip_address' => $ctx['is_owner'] ? $row['ip_address'] : null,
                'created_at' => $row['created_at'],
                'user' => $row['user_uuid'] !== null ? ['uuid' => $row['user_uuid'], 'username' => $row['username'], 'avatar' => $row['avatar']] : null,
            ];
        }

        return ApiResponse::success([
            'activities' => $items,
            'pagination' => [
                'current_page' => $page,
                'per_page' => $limit,
                'total' => $result['total'],
                'total_pages' => max(1, (int) ceil($result['total'] / $limit)),
            ],
        ], 'Activity fetched');
    }

    /**
     * @return array<string, mixed>
     */
    private function user(Request $request): array
    {
        $user = $request->attributes->get('user');

        return is_array($user) ? $user : ['id' => 0, 'uuid' => '', 'username' => ''];
    }

    /**
     * @return array<string, mixed>
     */
    private function body(Request $request): array
    {
        $decoded = json_decode((string) $request->getContent(), true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @return array{user: array, team: array, is_owner: bool, member: ?array, role: ?array, rank: int, permissions: list<string>}|Response
     */
    private function context(Request $request, string $uuid): array | Response
    {
        $user = $this->user($request);
        $team = Team::getByUuid($uuid);
        if (!$team || (int) $user['id'] <= 0) {
            return ApiResponse::error('Team not found', 'TEAM_NOT_FOUND', 404);
        }
        $isOwner = (int) $team['owner_id'] === (int) $user['id'];
        $member = $isOwner ? null : TeamMember::getByTeamAndUser((int) $team['id'], (int) $user['id']);
        if (!$isOwner && (!$member || $member['status'] !== TeamMember::STATUS_ACTIVE)) {
            return ApiResponse::error('Team not found', 'TEAM_NOT_FOUND', 404);
        }
        $role = $member && $member['role_id'] !== null ? TeamRole::getById((int) $member['role_id']) : null;

        return [
            'user' => $user,
            'team' => $team,
            'is_owner' => $isOwner,
            'member' => $member,
            'role' => $role,
            'rank' => TeamAccess::rank($isOwner, $role),
            'permissions' => TeamAccess::permissions($isOwner, $member, $role),
        ];
    }

    private function requirePermission(array $ctx, string $permission): ?Response
    {
        if (in_array($permission, $ctx['permissions'], true)) {
            return null;
        }

        return ApiResponse::error('You do not have permission to do this in the team', 'TEAM_PERMISSION_DENIED', 403, ['required_permission' => $permission]);
    }

    /**
     * Validate a role + custom permission assignment for a member against the actor's rank
     * and permissions. Nodes the target already holds may be kept even when the actor lacks them.
     *
     * @return array{role_id: ?int, role: ?array, custom_permissions: ?list<string>}|Response
     */
    private function validateAssignment(array $ctx, ?int $roleId, mixed $custom, ?array $target): array | Response
    {
        $role = null;
        if ($roleId !== null) {
            $role = TeamRole::getForTeam((int) $ctx['team']['id'], $roleId);
            if (!$role) {
                return ApiResponse::error('Role not found', 'TEAM_ROLE_NOT_FOUND', 404);
            }
            if (!TeamAccess::outranks($ctx['rank'], (int) $role['priority'])) {
                return ApiResponse::error('You can only assign roles ranked below you', 'TEAM_HIERARCHY_DENIED', 403);
            }
            $keepsRole = $target !== null && (int) ($target['role_id'] ?? 0) === $roleId;
            if (!$keepsRole && TeamAccess::notGrantable($ctx['permissions'], TeamPermissions::decode($role['permissions'])) !== []) {
                return ApiResponse::error('You cannot grant permissions you do not have', 'TEAM_PERMISSION_NOT_GRANTABLE', 403);
            }
        }

        $customList = null;
        if ($custom !== null) {
            $customList = TeamPermissions::normalize($custom);
            if ($customList === null) {
                return ApiResponse::error('Invalid permission list', 'TEAM_INVALID_PERMISSIONS', 400);
            }
            $existing = $target !== null ? TeamPermissions::decode($target['custom_permissions'] ?? null) : [];
            $added = array_values(array_diff($customList, $existing));
            if (TeamAccess::notGrantable($ctx['permissions'], $added) !== []) {
                return ApiResponse::error('You cannot grant permissions you do not have', 'TEAM_PERMISSION_NOT_GRANTABLE', 403);
            }
            if ($customList === []) {
                $customList = null;
            }
        }

        return ['role_id' => $roleId, 'role' => $role, 'custom_permissions' => $customList];
    }

    /**
     * @return array{name: string, permissions: list<string>, priority: int, is_default?: bool}|Response
     */
    private function validateRoleFields(array $ctx, array $body, ?array $existing): array | Response
    {
        $name = array_key_exists('name', $body) ? (is_string($body['name']) ? trim($body['name']) : '') : (string) ($existing['name'] ?? '');
        if ($name === '' || mb_strlen($name) > 64) {
            return ApiResponse::error('Role name must be between 1 and 64 characters', 'TEAM_ROLE_NAME_INVALID', 400);
        }
        if (array_key_exists('priority', $body)) {
            if (!is_int($body['priority']) && !(is_string($body['priority']) && ctype_digit($body['priority']))) {
                return ApiResponse::error('Rank must be a whole number', 'TEAM_ROLE_PRIORITY_INVALID', 400);
            }
            $priority = (int) $body['priority'];
        } else {
            $priority = (int) ($existing['priority'] ?? 0);
        }
        if ($priority < 0 || $priority > self::MAX_PRIORITY) {
            return ApiResponse::error('Rank must be a whole number', 'TEAM_ROLE_PRIORITY_INVALID', 400);
        }
        if (!TeamAccess::outranks($ctx['rank'], $priority)) {
            return ApiResponse::error('The rank must be lower than your own rank', 'TEAM_HIERARCHY_DENIED', 403);
        }
        $existingPerms = $existing !== null ? TeamPermissions::decode($existing['permissions']) : [];
        if (array_key_exists('permissions', $body)) {
            $permissions = TeamPermissions::normalize($body['permissions']);
            if ($permissions === null) {
                return ApiResponse::error('Invalid permission list', 'TEAM_INVALID_PERMISSIONS', 400);
            }
        } else {
            $permissions = $existingPerms;
        }
        if (TeamAccess::notGrantable($ctx['permissions'], array_values(array_diff($permissions, $existingPerms))) !== []) {
            return ApiResponse::error('You cannot grant permissions you do not have', 'TEAM_PERMISSION_NOT_GRANTABLE', 403);
        }

        $out = ['name' => $name, 'permissions' => $permissions, 'priority' => $priority];
        if (array_key_exists('is_default', $body)) {
            $out['is_default'] = (bool) $body['is_default'];
        }

        return $out;
    }

    /**
     * @return array{name?: string, description?: ?string}|Response
     */
    private function validateTeamFields(array $body, bool $requireName): array | Response
    {
        $out = [];
        if (array_key_exists('name', $body) || $requireName) {
            $name = is_string($body['name'] ?? null) ? trim($body['name']) : '';
            if ($name === '' || mb_strlen($name) > 64) {
                return ApiResponse::error('Team name must be between 1 and 64 characters', 'TEAM_NAME_INVALID', 400);
            }
            $out['name'] = $name;
        }
        if (array_key_exists('description', $body)) {
            $description = $body['description'];
            if ($description !== null && !is_string($description)) {
                return ApiResponse::error('Description must be at most 500 characters', 'TEAM_DESCRIPTION_INVALID', 400);
            }
            $description = $description !== null ? trim($description) : null;
            if ($description !== null && mb_strlen($description) > 500) {
                return ApiResponse::error('Description must be at most 500 characters', 'TEAM_DESCRIPTION_INVALID', 400);
            }
            $out['description'] = $description === '' ? null : $description;
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    private function detail(array $ctx): array
    {
        $teamId = (int) $ctx['team']['id'];
        $owner = User::getUserById((int) $ctx['team']['owner_id']);
        $canSeeEmails = $ctx['is_owner']
            || in_array(TeamPermissions::MEMBERS_INVITE, $ctx['permissions'], true)
            || in_array(TeamPermissions::MEMBERS_MANAGE, $ctx['permissions'], true);

        $members = [];
        foreach (TeamMember::listByTeam($teamId) as $row) {
            $role = $row['role_id'] !== null ? ['priority' => $row['role_priority'], 'permissions' => $row['role_permissions']] : null;
            $rank = TeamAccess::rank(false, $role);
            $members[] = [
                'id' => (int) $row['id'],
                'user' => [
                    'uuid' => $row['user_uuid'],
                    'username' => $row['username'],
                    'email' => $canSeeEmails ? $row['email'] : null,
                    'avatar' => $row['avatar'],
                ],
                'role' => $row['role_id'] !== null ? ['id' => (int) $row['role_id'], 'name' => $row['role_name'], 'priority' => (int) $row['role_priority']] : null,
                'custom_permissions' => $row['custom_permissions'] !== null ? TeamPermissions::decode($row['custom_permissions']) : null,
                'permissions' => TeamAccess::permissions(false, $row, $role),
                'status' => $row['status'],
                'invited_by' => $row['invited_by_username'],
                'joined_at' => $row['joined_at'],
                'created_at' => $row['created_at'],
                'rank' => $rank,
                'is_self' => (int) $row['user_id'] === (int) $ctx['user']['id'],
                'can_manage' => (int) $row['user_id'] !== (int) $ctx['user']['id'] && TeamAccess::outranks($ctx['rank'], $rank),
            ];
        }

        return [
            'team' => $this->presentTeamSummary($ctx['team']),
            'owner' => $owner ? ['uuid' => $owner['uuid'], 'username' => $owner['username'], 'avatar' => $owner['avatar'] ?? null] : null,
            'me' => [
                'is_owner' => $ctx['is_owner'],
                'rank' => $ctx['is_owner'] ? null : $ctx['rank'],
                'role' => $ctx['role'] !== null ? ['id' => (int) $ctx['role']['id'], 'name' => $ctx['role']['name'], 'priority' => (int) $ctx['role']['priority']] : null,
                'permissions' => $ctx['permissions'],
            ],
            'members' => $members,
            'roles' => $this->presentRoles($ctx),
            'servers' => $this->presentServers($ctx),
            'permission_groups' => TeamPermissions::grouped(),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function presentRoles(array $ctx): array
    {
        $out = [];
        foreach (TeamRole::listByTeam((int) $ctx['team']['id']) as $row) {
            $out[] = [
                'id' => (int) $row['id'],
                'name' => $row['name'],
                'priority' => (int) $row['priority'],
                'is_default' => (int) $row['is_default'] === 1,
                'permissions' => TeamPermissions::decode($row['permissions']),
                'member_count' => (int) $row['member_count'],
                'can_manage' => TeamAccess::outranks($ctx['rank'], (int) $row['priority']),
            ];
        }

        return $out;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function presentServers(array $ctx): array
    {
        $canManage = in_array(TeamPermissions::SERVERS_MANAGE, $ctx['permissions'], true);
        $out = [];
        foreach (TeamServer::listByTeam((int) $ctx['team']['id']) as $row) {
            $out[] = [
                'uuid' => $row['uuid'],
                'uuidShort' => $row['uuidShort'],
                'name' => $row['name'],
                'description' => $row['description'],
                'status' => $row['status'],
                'suspended' => (int) $row['suspended'] === 1,
                'owner_username' => $row['owner_username'],
                'node_name' => $row['node_name'],
                'added_by' => $row['added_by_username'],
                'attached_at' => $row['attached_at'],
                'can_detach' => $canManage || (int) ($row['owner_id'] ?? 0) === (int) $ctx['user']['id'],
            ];
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    private function presentTeamSummary(array $team): array
    {
        return [
            'uuid' => $team['uuid'],
            'name' => $team['name'],
            'description' => $team['description'],
            'created_at' => $team['created_at'],
            'updated_at' => $team['updated_at'],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function presentInvites(int $userId): array
    {
        $out = [];
        foreach (TeamMember::invitesForUser($userId) as $row) {
            $out[] = [
                'team_uuid' => $row['team_uuid'],
                'team_name' => $row['team_name'],
                'team_description' => $row['team_description'],
                'role' => $row['role_name'],
                'invited_by' => $row['invited_by_username'],
                'owner' => $row['owner_username'],
                'created_at' => $row['created_at'],
            ];
        }

        return $out;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function teamServerRows(int $teamId): array
    {
        $ids = array_map(static fn (array $r): int => (int) $r['id'], TeamServer::listByTeam($teamId));

        return array_values(Server::getServersByIds($ids));
    }

    private function revokeSessions(array $user, array $servers): void
    {
        try {
            UserServerAccessRevoker::revokeOnServers($user, $servers);
        } catch (\Throwable) {
            // Best effort: panel checks already deny access, open daemon sessions expire on their own.
        }
    }

    private function log(int $teamId, array $user, string $event, ?array $metadata = null): void
    {
        $ip = CloudFlareRealIP::getRealIP();
        TeamActivity::log($teamId, (int) ($user['id'] ?? 0) ?: null, $event, $metadata, $ip !== '' ? $ip : null);
    }
}
