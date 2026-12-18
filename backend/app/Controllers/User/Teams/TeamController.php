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
use App\Permissions;
use App\Chat\WebNode;
use App\Chat\Activity;
use App\Chat\TeamRole;
use App\Chat\WebSpace;
use App\Chat\TeamMember;
use App\Chat\TeamServer;
use App\Chat\VmInstance;
use App\TeamPermissions;
use App\Chat\TeamActivity;
use App\Chat\TeamResource;
use App\Helpers\ModuleGate;
use App\Helpers\TeamAccess;
use App\Helpers\ApiResponse;
use App\Chat\WebSpaceSubuser;
use App\Helpers\FeatureFlags;
use App\Helpers\WebSpaceGateway;
use App\Helpers\PermissionHelper;
use App\CloudFlare\CloudFlareRealIP;
use App\Helpers\FeatherQuilldClient;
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
    private const MAX_BATCH_INVITES = 20;
    private const MAX_BATCH_SERVERS = 50;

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
                'vds_count' => (int) ($row['vds_count'] ?? 0),
                'webspace_count' => (int) ($row['webspace_count'] ?? 0),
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
        $spaces = $this->teamWebspaceRows($teamId);
        $people = $this->teamPeople($ctx['team']);

        if (!Team::delete($teamId)) {
            return ApiResponse::error('Failed to delete team', 'TEAM_DELETE_FAILED', 500);
        }
        foreach ($members as $member) {
            $this->revokeSessions(['uuid' => $member['user_uuid'], 'id' => (int) $member['user_id']], $servers);
        }
        foreach ($people as $person) {
            $this->syncWebspaceSessions((string) $person['uuid'], $spaces);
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
        // What they shared leaves with them: they could no longer take it back once out of the team.
        $this->unshareOwnedBy((int) $ctx['team']['id'], $ctx['user'], $ctx['user']);
        $this->revokeSessions($ctx['user'], $this->teamServerRows((int) $ctx['team']['id']));
        $this->syncWebspaceSessions((string) $ctx['user']['uuid'], $this->teamWebspaceRows((int) $ctx['team']['id']));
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
        if ($accept && TeamMember::inviteExpired((int) $member['id'])) {
            return ApiResponse::error('This invitation has expired; ask the team for a new one', 'TEAM_INVITE_EXPIRED', 410);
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

        // Several usernames at once: each one gets its own result, the role applies to all.
        $batch = null;
        if (array_key_exists('usernames', $body)) {
            if (!is_array($body['usernames'])) {
                return ApiResponse::error('Enter a username', 'TEAM_INVITE_IDENTIFIER_REQUIRED', 400);
            }
            $batch = [];
            foreach ($body['usernames'] as $name) {
                $name = is_string($name) ? trim($name) : '';
                if ($name !== '' && !in_array(strtolower($name), array_map('strtolower', $batch), true)) {
                    $batch[] = $name;
                }
            }
            if ($batch === []) {
                return ApiResponse::error('Enter a username', 'TEAM_INVITE_IDENTIFIER_REQUIRED', 400);
            }
            if (count($batch) > self::MAX_BATCH_INVITES) {
                return ApiResponse::error('Invite at most ' . self::MAX_BATCH_INVITES . ' people at once', 'TEAM_INVITE_BATCH_TOO_LARGE', 400);
            }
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

        if ($batch === null) {
            $identifier = is_string($body['identifier'] ?? null) ? trim($body['identifier']) : '';
            $result = $this->inviteOne($ctx, $identifier, $assignment);

            return $result instanceof Response ? $result : ApiResponse::success(['member_id' => $result], 'Invitation sent', 201);
        }

        $results = [];
        $sent = 0;
        foreach ($batch as $name) {
            $result = $this->inviteOne($ctx, $name, $assignment);
            if ($result instanceof Response) {
                $results[] = ['username' => $name, 'ok' => false, ...self::errorOf($result)];
                continue;
            }
            ++$sent;
            $results[] = ['username' => $name, 'ok' => true, 'member_id' => $result];
        }

        return ApiResponse::success(['results' => $results, 'sent' => $sent], $sent > 0 ? 'Invitations sent' : 'No invitations were sent', $sent > 0 ? 201 : 200);
    }

    public function resendInvite(Request $request, string $uuid, int $memberId): Response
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
        $target = TeamMember::getForTeam($teamId, $memberId);
        if (!$target || $target['status'] !== TeamMember::STATUS_INVITED) {
            return ApiResponse::error('Invitation not found', 'TEAM_INVITE_NOT_FOUND', 404);
        }
        $targetRole = $target['role_id'] !== null ? TeamRole::getById((int) $target['role_id']) : null;
        if (!TeamAccess::outranks($ctx['rank'], TeamAccess::rank(false, $targetRole))) {
            return ApiResponse::error('You can only manage members ranked below you', 'TEAM_HIERARCHY_DENIED', 403);
        }
        if (!TeamMember::renewInvite($memberId, (int) $ctx['user']['id'])) {
            return ApiResponse::error('Failed to send the invitation again', 'TEAM_INVITE_FAILED', 500);
        }
        $user = User::getUserById((int) $target['user_id']);
        $this->log($teamId, $ctx['user'], 'member.invite_resent', ['username' => $user['username'] ?? null]);

        return ApiResponse::success([], 'Invitation sent again');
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
            $this->syncWebspaceSessions((string) $user['uuid'], $this->teamWebspaceRows($teamId));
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
            $this->unshareOwnedBy($teamId, $user, $ctx['user']);
            $this->revokeSessions($user, $this->teamServerRows($teamId));
            $this->syncWebspaceSessions((string) $user['uuid'], $this->teamWebspaceRows($teamId));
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
        $oldWeb = TeamPermissions::onlyWebspace(TeamPermissions::decode($role['permissions']));
        $newWeb = TeamPermissions::onlyWebspace($fields['permissions']);
        if (array_diff($oldWeb, $newWeb) !== [] || array_diff($newWeb, $oldWeb) !== []) {
            $spaces = $this->teamWebspaceRows($teamId);
            foreach (TeamMember::listByTeam($teamId) as $m) {
                if ((int) ($m['role_id'] ?? 0) === $roleId && $m['status'] === TeamMember::STATUS_ACTIVE) {
                    $this->syncWebspaceSessions((string) $m['user_uuid'], $spaces);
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
        $spaces = $this->teamWebspaceRows($teamId);
        foreach ($affected as $m) {
            $this->revokeSessions(['uuid' => $m['user_uuid'], 'id' => (int) $m['user_id']], $servers);
            $this->syncWebspaceSessions((string) $m['user_uuid'], $spaces);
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

        $userId = (int) $ctx['user']['id'];
        $vds = [];
        $ownedVds = ModuleGate::isEnabled(ModuleGate::VDS) ? self::ownedVds((string) $ctx['user']['uuid']) : [];
        foreach ($ownedVds as $instance) {
            if (!TeamResource::isAttached(TeamResource::VDS, $teamId, (int) $instance['id'])) {
                $vds[] = ['id' => (int) $instance['id'], 'name' => self::vdsName($instance), 'description' => $instance['ip_address'] ?? null];
            }
        }
        $webspaces = [];
        foreach (ModuleGate::isEnabled(ModuleGate::WEB) ? WebSpace::listByOwnerId($userId) : [] as $space) {
            if (!TeamResource::isAttached(TeamResource::WEBSPACE, $teamId, (int) $space['id'])) {
                $webspaces[] = ['uuidShort' => $space['uuidShort'], 'name' => $space['name'], 'description' => $space['description'] ?? null];
            }
        }
        usort($vds, static fn (array $a, array $b): int => strcasecmp((string) $a['name'], (string) $b['name']));
        usort($webspaces, static fn (array $a, array $b): int => strcasecmp((string) $a['name'], (string) $b['name']));

        return ApiResponse::success(['servers' => $out, 'vds' => $vds, 'webspaces' => $webspaces], 'Servers fetched');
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
        $body = $this->body($request);
        if (!array_key_exists('servers', $body)) {
            $result = $this->attachOne($ctx, is_string($body['server'] ?? null) ? trim($body['server']) : '');

            return $result instanceof Response ? $result : ApiResponse::success([], 'Server added to team', 201);
        }

        // Several servers at once: each one gets its own result.
        $shorts = is_array($body['servers'])
            ? array_values(array_unique(array_filter(array_map(static fn ($v): string => is_string($v) ? trim($v) : '', $body['servers']), static fn (string $v): bool => $v !== '')))
            : [];
        if ($shorts === []) {
            return ApiResponse::error('Choose at least one server', 'TEAM_SERVERS_REQUIRED', 400);
        }
        if (count($shorts) > self::MAX_BATCH_SERVERS) {
            return ApiResponse::error('Add at most ' . self::MAX_BATCH_SERVERS . ' servers at once', 'TEAM_SERVER_BATCH_TOO_LARGE', 400);
        }
        $results = [];
        $added = 0;
        foreach ($shorts as $short) {
            $result = $this->attachOne($ctx, $short);
            if ($result instanceof Response) {
                $results[] = ['server' => $short, 'ok' => false, ...self::errorOf($result)];
                continue;
            }
            ++$added;
            $results[] = ['server' => $short, 'name' => $result['name'], 'ok' => true];
        }

        return ApiResponse::success(['results' => $results, 'added' => $added], $added > 0 ? 'Servers added to team' : 'No servers were added', $added > 0 ? 201 : 200);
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
        $this->revokeTeamOnServer($ctx['team'], $server);
        $this->log($teamId, $ctx['user'], 'server.detached', ['server' => $server['name'], 'uuidShort' => $server['uuidShort']]);

        return ApiResponse::success([], 'Server removed from team');
    }

    /**
     * POST .../vds {"vds": [ids]} or .../webspaces {"webspaces": [uuidShorts]}: shares VDS or WebSpaces with the team.
     */
    public function attachResources(Request $request, string $uuid, string $type): Response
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
        if (!ModuleGate::isEnabled($type === TeamResource::VDS ? ModuleGate::VDS : ModuleGate::WEB)) {
            return ApiResponse::error('This module is disabled by the administrator', 'MODULE_DISABLED', 403);
        }
        $key = $type === TeamResource::VDS ? 'vds' : 'webspaces';
        $body = $this->body($request);
        $refs = is_array($body[$key] ?? null)
            ? array_values(array_unique(array_filter(array_map(static fn ($v): string => is_scalar($v) ? trim((string) $v) : '', $body[$key]), static fn (string $v): bool => $v !== '')))
            : [];
        if ($refs === []) {
            return ApiResponse::error('Choose at least one VDS or WebSpace', 'TEAM_RESOURCES_REQUIRED', 400);
        }
        if (count($refs) > self::MAX_BATCH_SERVERS) {
            return ApiResponse::error('Add at most ' . self::MAX_BATCH_SERVERS . ' at once', 'TEAM_SERVER_BATCH_TOO_LARGE', 400);
        }
        $results = [];
        $added = 0;
        foreach ($refs as $ref) {
            $result = $this->attachResource($ctx, $type, $ref);
            if ($result instanceof Response) {
                $results[] = ['resource' => $ref, 'ok' => false, ...self::errorOf($result)];
                continue;
            }
            ++$added;
            $results[] = ['resource' => $ref, 'name' => $result, 'ok' => true];
        }

        return ApiResponse::success(['results' => $results, 'added' => $added], $added > 0 ? 'Added to team' : 'Nothing was added', $added > 0 ? 201 : 200);
    }

    /**
     * DELETE .../vds/{id} or .../webspaces/{uuidShort}: stops sharing a VDS or WebSpace with the team.
     */
    public function detachResource(Request $request, string $uuid, string $type, string $ref): Response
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
        $resource = $this->findResource($type, $ref);
        if ($resource === null || !TeamResource::isAttached($type, $teamId, (int) $resource['id'])) {
            return ApiResponse::error('Not found in this team', 'TEAM_RESOURCE_NOT_FOUND', 404);
        }
        $owns = $this->ownsResource($ctx, $type, $resource, false);
        if (!$owns && ($denied = $this->requirePermission($ctx, TeamPermissions::SERVERS_MANAGE))) {
            return $denied;
        }
        TeamResource::detach($type, $teamId, (int) $resource['id']);
        if ($type === TeamResource::WEBSPACE) {
            foreach ($this->teamPeople($ctx['team']) as $person) {
                $this->syncWebspaceSessions((string) $person['uuid'], [$resource]);
            }
        }
        $this->log($teamId, $ctx['user'], $type . '.detached', $this->resourceLog($type, $resource));

        return ApiResponse::success([], 'Removed from team');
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
        $userUuid = $request->query->get('user');
        $userUuid = is_string($userUuid) && preg_match('/^[0-9a-f-]{36}$/i', $userUuid) ? $userUuid : null;
        $category = $request->query->get('category');
        $category = is_string($category) && in_array($category, TeamActivity::CATEGORIES, true) ? $category : null;
        $result = TeamActivity::paginate((int) $ctx['team']['id'], $page, $limit, $userUuid, $category);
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
     * Shares one VDS (by id) or WebSpace (by uuidShort) with the team.
     *
     * @param array<string, mixed> $ctx
     *
     * @return string|Response the resource's name, or the error
     */
    private function attachResource(array $ctx, string $type, string $ref): string | Response
    {
        $teamId = (int) $ctx['team']['id'];
        $resource = $this->findResource($type, $ref);
        if ($resource === null) {
            return ApiResponse::error('Not found', 'TEAM_RESOURCE_NOT_FOUND', 404);
        }
        // Only the owner (or staff that may edit every VDS / WebSpace) can share it.
        if (!$this->ownsResource($ctx, $type, $resource, true)) {
            return ApiResponse::error('You can only add a VDS or WebSpace you own', 'TEAM_RESOURCE_NOT_OWNED', 403);
        }
        if (TeamResource::isAttached($type, $teamId, (int) $resource['id'])) {
            return ApiResponse::error('This is already shared with the team', 'TEAM_RESOURCE_ALREADY_ATTACHED', 409);
        }
        if (TeamResource::countByTeam($type, $teamId) >= Team::MAX_SERVERS) {
            return ApiResponse::error('This team reached the maximum number of shared resources', 'TEAM_RESOURCE_LIMIT_REACHED', 400);
        }
        TeamResource::attach($type, $teamId, (int) $resource['id'], (int) $ctx['user']['id']);
        $this->log($teamId, $ctx['user'], $type . '.attached', $this->resourceLog($type, $resource));

        return $type === TeamResource::VDS ? self::vdsName($resource) : (string) $resource['name'];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findResource(string $type, string $ref): ?array
    {
        if ($type === TeamResource::VDS) {
            $instance = ctype_digit($ref) ? VmInstance::getById((int) $ref) : null;

            return $instance !== null && !VmInstance::isSystem($instance) ? $instance : null;
        }

        return strlen($ref) <= 36 ? WebSpace::getByUuidShort($ref) : null;
    }

    /**
     * Whether the acting user owns the VDS or WebSpace ($orStaff: or may edit every one as staff).
     *
     * @param array<string, mixed> $ctx
     * @param array<string, mixed> $resource
     */
    private function ownsResource(array $ctx, string $type, array $resource, bool $orStaff): bool
    {
        $user = $ctx['user'];
        if ($type === TeamResource::VDS) {
            if ((string) ($resource['user_uuid'] ?? '') !== '' && (string) $resource['user_uuid'] === (string) $user['uuid']) {
                return true;
            }

            return $orStaff && PermissionHelper::hasPermission((string) $user['uuid'], Permissions::ADMIN_VM_INSTANCES_EDIT);
        }
        if ((int) ($resource['owner_id'] ?? 0) === (int) $user['id']) {
            return true;
        }

        return $orStaff && PermissionHelper::hasPermission((string) $user['uuid'], Permissions::ADMIN_WEBSPACES_EDIT);
    }

    /**
     * @param array<string, mixed> $resource
     *
     * @return array<string, mixed>
     */
    private function resourceLog(string $type, array $resource): array
    {
        return $type === TeamResource::VDS
            ? ['vds' => self::vdsName($resource), 'id' => (int) $resource['id']]
            : ['webspace' => (string) $resource['name'], 'uuidShort' => $resource['uuidShort'] ?? null];
    }

    /**
     * @param array<string, mixed> $instance
     */
    private static function vdsName(array $instance): string
    {
        $hostname = trim((string) ($instance['hostname'] ?? ''));

        return $hostname !== '' ? $hostname : 'VDS #' . (int) $instance['id'];
    }

    /**
     * VDS the user owns (not system ones).
     *
     * @return list<array<string, mixed>>
     */
    private static function ownedVds(string $userUuid): array
    {
        $stmt = \App\Chat\Database::getPdoConnection()->prepare('SELECT id, hostname, ip_address, status FROM featherpanel_vm_instances WHERE user_uuid = :uuid AND is_system = 0');
        $stmt->execute(['uuid' => $userUuid]);

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Shared VDS or WebSpaces of the team for the detail view.
     *
     * @param array<string, mixed> $ctx
     *
     * @return list<array<string, mixed>>
     */
    private function presentResources(array $ctx, string $type): array
    {
        $canManage = in_array(TeamPermissions::SERVERS_MANAGE, $ctx['permissions'], true);
        $out = [];
        foreach (TeamResource::listByTeam($type, (int) $ctx['team']['id']) as $row) {
            $base = [
                'status' => $row['status'],
                'owner_username' => $row['owner_username'],
                'node_name' => $row['node_name'],
                'added_by' => $row['added_by_username'],
                'attached_at' => $row['attached_at'],
                'can_detach' => $canManage || (int) ($row['owner_id'] ?? 0) === (int) $ctx['user']['id'],
            ];
            $out[] = $type === TeamResource::VDS
                ? ['id' => (int) $row['id'], 'name' => self::vdsName($row), 'ip_address' => $row['ip_address'], 'vm_type' => $row['vm_type'], 'suspended' => (int) ($row['suspended'] ?? 0) === 1] + $base
                : ['uuid' => $row['uuid'], 'uuidShort' => $row['uuidShort'], 'name' => $row['name'], 'suspended' => $row['status'] === 'suspended'] + $base;
        }

        return $out;
    }

    /**
     * The code and message of an error response, for one entry of a batch result.
     *
     * @return array{error_code: string|null, message: string|null}
     */
    private static function errorOf(Response $response): array
    {
        $payload = json_decode((string) $response->getContent(), true);

        return [
            'error_code' => is_array($payload) && is_string($payload['error_code'] ?? null) ? $payload['error_code'] : null,
            'message' => is_array($payload) && is_string($payload['message'] ?? null) ? $payload['message'] : null,
        ];
    }

    /**
     * Invites one username with an already validated role assignment.
     *
     * @param array<string, mixed> $ctx
     * @param array<string, mixed> $assignment
     *
     * @return int|Response the new member id, or the error
     */
    private function inviteOne(array $ctx, string $identifier, array $assignment): int | Response
    {
        $teamId = (int) $ctx['team']['id'];
        if ($identifier === '' || strlen($identifier) > 255) {
            return ApiResponse::error('Enter a username', 'TEAM_INVITE_IDENTIFIER_REQUIRED', 400);
        }
        // Invites go by username only: looking people up by e-mail would tell any user
        // which addresses have an account (the pending invite shows the username).
        if (str_contains($identifier, '@')) {
            return ApiResponse::error('Invite members by their username, not their e-mail address', 'TEAM_INVITE_USERNAME_ONLY', 400);
        }
        $target = User::getUserByUsername($identifier);
        if (!$target || ($target['deleted'] ?? 'false') === 'true') {
            return ApiResponse::error('No user found with that username', 'TEAM_INVITE_USER_NOT_FOUND', 404);
        }
        if ((int) $target['id'] === (int) $ctx['team']['owner_id']) {
            return ApiResponse::error('This user already owns the team', 'TEAM_MEMBER_EXISTS', 409);
        }
        $existing = TeamMember::getByTeamAndUser($teamId, (int) $target['id']);
        if ($existing && $existing['status'] === TeamMember::STATUS_INVITED && TeamMember::inviteExpired((int) $existing['id'])) {
            // An expired invitation is replaced by the new one.
            TeamMember::delete((int) $existing['id']);
            $existing = null;
        }
        if ($existing) {
            return ApiResponse::error('This user is already a member or has a pending invitation', 'TEAM_MEMBER_EXISTS', 409);
        }
        if (TeamMember::countByTeam($teamId) >= Team::MAX_MEMBERS) {
            return ApiResponse::error('This team reached the maximum number of members', 'TEAM_MEMBER_LIMIT_REACHED', 400);
        }

        $id = TeamMember::create($teamId, (int) $target['id'], $assignment['role_id'], $assignment['custom_permissions'], TeamMember::STATUS_INVITED, (int) $ctx['user']['id']);
        if ($id === false) {
            return ApiResponse::error('Failed to invite member', 'TEAM_INVITE_FAILED', 500);
        }
        $this->log($teamId, $ctx['user'], 'member.invited', [
            'username' => $target['username'],
            'role' => $assignment['role']['name'] ?? null,
        ]);

        return $id;
    }

    /**
     * Shares one server with the team.
     *
     * @param array<string, mixed> $ctx
     *
     * @return array<string, mixed>|Response the server, or the error
     */
    private function attachOne(array $ctx, string $short): array | Response
    {
        $teamId = (int) $ctx['team']['id'];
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

        return $server;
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
                'invite_expires_at' => $row['invite_expires_at'],
                'invite_expired' => (bool) $row['invite_expired'],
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
            'vds' => $this->presentResources($ctx, TeamResource::VDS),
            'webspaces' => $this->presentResources($ctx, TeamResource::WEBSPACE),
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
                'expires_at' => $row['expires_at'],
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

    /**
     * Ends the live sessions team members had on a server the team no longer shares
     * (not the owner's, nor those of members who are also its subusers).
     *
     * @param array<string, mixed> $team
     * @param array<string, mixed> $server
     */
    private function revokeTeamOnServer(array $team, array $server): void
    {
        foreach ($this->teamPeople($team) as $person) {
            if ((int) $person['id'] !== (int) ($server['owner_id'] ?? 0) && !SubuserPermissionChecker::isSubuser((int) $person['id'], (int) $server['id'])) {
                $this->revokeSessions($person, [$server]);
            }
        }
    }

    /**
     * Stops sharing the servers, VDS and WebSpaces $owner owns with the team (they left or were removed).
     *
     * @param array<string, mixed> $owner the user leaving the team
     * @param array<string, mixed> $actor who made them leave (themselves or a manager)
     */
    private function unshareOwnedBy(int $teamId, array $owner, array $actor): void
    {
        $ownerId = (int) $owner['id'];
        $team = Team::getById($teamId);
        foreach (TeamServer::listByTeam($teamId) as $row) {
            if ((int) ($row['owner_id'] ?? 0) !== $ownerId) {
                continue;
            }
            TeamServer::detach($teamId, (int) $row['id']);
            $server = Server::getServerById((int) $row['id']);
            if ($team && $server) {
                $this->revokeTeamOnServer($team, $server);
            }
            $this->log($teamId, $actor, 'server.detached', ['server' => $row['name'], 'uuidShort' => $row['uuidShort'], 'reason' => 'owner_left']);
        }
        foreach ([TeamResource::VDS, TeamResource::WEBSPACE] as $type) {
            foreach (TeamResource::listByTeam($type, $teamId) as $row) {
                if ((int) ($row['owner_id'] ?? 0) !== $ownerId) {
                    continue;
                }
                TeamResource::detach($type, $teamId, (int) $row['id']);
                $space = $type === TeamResource::WEBSPACE ? WebSpace::getByUuidShort((string) $row['uuidShort']) : null;
                if ($team && $space) {
                    foreach ($this->teamPeople($team) as $person) {
                        $this->syncWebspaceSessions((string) $person['uuid'], [$space]);
                    }
                }
                $this->log($teamId, $actor, $type . '.detached', $this->resourceLog($type, $row) + ['reason' => 'owner_left']);
            }
        }
    }

    /**
     * The team owner and its active members.
     *
     * @param array<string, mixed> $team
     *
     * @return list<array{uuid: string, id: int}>
     */
    private function teamPeople(array $team): array
    {
        $owner = User::getUserById((int) $team['owner_id']);
        $people = $owner ? [['uuid' => (string) $owner['uuid'], 'id' => (int) $owner['id']]] : [];
        foreach (TeamMember::listByTeam((int) $team['id']) as $m) {
            if ($m['status'] === TeamMember::STATUS_ACTIVE) {
                $people[] = ['uuid' => (string) $m['user_uuid'], 'id' => (int) $m['user_id']];
            }
        }

        return $people;
    }

    /**
     * Full rows of the WebSpaces shared with a team.
     *
     * @return list<array<string, mixed>>
     */
    private function teamWebspaceRows(int $teamId): array
    {
        $out = [];
        foreach (TeamResource::listByTeam(TeamResource::WEBSPACE, $teamId) as $row) {
            $space = WebSpace::getByUuidShort((string) $row['uuidShort']);
            if ($space !== null) {
                $out[] = $space;
            }
        }

        return $out;
    }

    /**
     * Brings a user's live WebSpace sessions in line with their access after a team change: sessions on
     * WebSpaces they can no longer reach end (SFTP, console), and open consoles get their new permissions.
     * Owners and staff are left alone.
     *
     * @param list<array<string, mixed>> $spaces
     */
    private function syncWebspaceSessions(string $userUuid, array $spaces): void
    {
        if ($userUuid === '' || $spaces === []) {
            return;
        }
        $user = User::getUserByUuid($userUuid);
        if (!$user || PermissionHelper::hasPermission($userUuid, Permissions::ADMIN_WEBSPACES_VIEW) || PermissionHelper::hasPermission($userUuid, Permissions::ADMIN_WEBSPACES_EDIT)) {
            return;
        }
        $userId = (int) $user['id'];
        $lost = [];
        $nodes = [];
        try {
            foreach ($spaces as $space) {
                if ((int) ($space['owner_id'] ?? 0) === $userId) {
                    continue;
                }
                $nodeId = (int) ($space['web_node_id'] ?? 0);
                $nodes[$nodeId] ??= $nodeId > 0 ? WebNode::getWebNodeById($nodeId) : null;
                if (!$nodes[$nodeId]) {
                    continue;
                }
                $permissions = array_values(array_unique(array_merge(
                    WebSpaceSubuser::getPermissionsList($userId, (int) $space['id']),
                    WebSpaceGateway::teamPermissions($userId, (int) $space['id']),
                )));
                if (!WebSpaceGateway::canUserAccessWebSpace($userUuid, (string) $space['uuidShort'])) {
                    $lost[$nodeId][] = (string) $space['uuid'];
                } else {
                    FeatherQuilldClient::pushWebSpaceWsPermissions($nodes[$nodeId], (string) $space['uuid'], $userUuid, $permissions);
                }
            }
            foreach ($lost as $nodeId => $uuids) {
                FeatherQuilldClient::deauthorizeUser($nodes[$nodeId], $userUuid, $uuids);
            }
        } catch (\Throwable) {
            // Best effort: panel checks already apply the new access, open sessions end on their own.
        }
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
