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

use App\Chat\User;
use App\Cache\Cache;
use App\Chat\Permission;
use App\Runtime\RequestContext;

class PermissionHelper
{
    /**
     * Request-scoped memo of role permissions. The shared Cache entry (Redis or
     * file, invalidated on every permission change) is the cross-process source;
     * this memo only avoids repeated lookups within one request and is cleared
     * when a new request starts, so a long-running FrankenPHP worker never keeps
     * serving revoked permissions.
     *
     * @var array<int, list<string>> permission nodes keyed by role_id
     */
    private static array $rolePermissionCache = [];

    /**
     * role_id per user UUID for the current request (seeded with the
     * authenticated user, so permission checks do not reload that row).
     *
     * @var array<string, int>
     */
    private static array $userRoleCache = [];
    private static int $cacheGeneration = -1;

    /**
     * Scoped (v2) API key behind the current request: its owner and permission list.
     * Permission checks for that owner are limited to the list for this request only.
     *
     * @var array{uuid: string, permissions: list<string>}|null
     */
    private static ?array $apiKeyRestriction = null;

    /**
     * Checks if a user has a specific permission.
     *
     * @param array|null $user Optional already-loaded user row to avoid a redundant UUID lookup
     */
    public static function hasPermission(string $userUuid, string $permission, ?array $user = null): bool
    {
        $roleId = self::roleIdFor($userUuid, $user);
        if ($roleId === null) {
            return false;
        }

        $permissionNodes = self::getPermissionNodesForRole($roleId);

        // Root permission always grants access
        $granted = in_array('admin.root', $permissionNodes, true) || in_array($permission, $permissionNodes, true);
        if (!$granted) {
            return false;
        }

        // A scoped API key only keeps the nodes it lists, and only while the role holds them.
        $restriction = self::apiKeyRestriction();
        if ($restriction !== null && $restriction['uuid'] === $userUuid) {
            return ApiKeyPermissions::keyAllows($restriction['permissions'], $permission);
        }

        return true;
    }

    /**
     * Permission nodes a user can use in this request: the role's nodes, narrowed to the
     * scoped API key's list when the request is made with one (see restrictToApiKey).
     * Use this instead of getPermissionNodesForRole() for access decisions.
     *
     * @param array<string, mixed> $user
     *
     * @return list<string>
     */
    public static function effectiveNodesForUser(array $user): array
    {
        $nodes = self::getPermissionNodesForRole((int) ($user['role_id'] ?? 0));
        $restriction = self::apiKeyRestriction();
        if ($restriction === null || $restriction['uuid'] !== (string) ($user['uuid'] ?? '')) {
            return $nodes;
        }

        $keyNodes = $restriction['permissions'];
        $roleIsRoot = in_array('admin.root', $nodes, true);
        if (in_array('admin.root', $keyNodes, true)) {
            return $nodes;
        }
        if ($roleIsRoot) {
            return array_values($keyNodes);
        }

        return array_values(array_intersect($nodes, $keyNodes));
    }

    /**
     * Limit permission checks for this user to a scoped API key's list for the current
     * request (AuthMiddleware). Null clears it. Legacy keys never set a restriction.
     *
     * @param list<string>|null $permissions
     */
    public static function restrictToApiKey(string $userUuid, ?array $permissions): void
    {
        self::ensureCurrentGeneration();
        self::$apiKeyRestriction = $permissions === null ? null : ['uuid' => $userUuid, 'permissions' => array_values($permissions)];
    }

    /**
     * The scoped API key restriction of the current request, if any.
     *
     * @return array{uuid: string, permissions: list<string>}|null
     */
    public static function apiKeyRestriction(): ?array
    {
        self::ensureCurrentGeneration();

        return self::$apiKeyRestriction;
    }

    /**
     * Remember the authenticated user's role for this request (AuthMiddleware).
     */
    public static function rememberUser(array $user): void
    {
        if (!isset($user['uuid'], $user['role_id']) || !is_numeric($user['role_id'])) {
            return;
        }
        self::ensureCurrentGeneration();
        self::$userRoleCache[(string) $user['uuid']] = (int) $user['role_id'];
    }

    /**
     * Forget a user's memoised role (call after changing role_id).
     */
    public static function forgetUser(string $userUuid): void
    {
        unset(self::$userRoleCache[$userUuid]);
    }

    /**
     * @return list<string>
     */
    public static function getPermissionNodesForRole(int $roleId): array
    {
        if ($roleId <= 0) {
            return [];
        }

        self::ensureCurrentGeneration();

        if (isset(self::$rolePermissionCache[$roleId])) {
            return self::$rolePermissionCache[$roleId];
        }

        $cacheKey = 'role_permissions:' . $roleId;
        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return self::$rolePermissionCache[$roleId] = array_values($cached);
        }

        $permissions = Permission::getPermissionsByRoleId($roleId);
        $permissionNodes = array_values(array_map(
            static fn ($perm) => (string) $perm['permission'],
            $permissions
        ));

        self::$rolePermissionCache[$roleId] = $permissionNodes;
        Cache::put($cacheKey, $permissionNodes, 1);

        return $permissionNodes;
    }

    /**
     * Clear the request-scoped memo (called when a new request starts).
     */
    public static function resetRequestCache(): void
    {
        self::$rolePermissionCache = [];
        self::$userRoleCache = [];
        self::$apiKeyRestriction = null;
        self::$cacheGeneration = RequestContext::generation();
    }

    /**
     * Invalidate cached permissions for a role (call after create/update/delete).
     */
    public static function clearRolePermissionCache(int $roleId): void
    {
        unset(self::$rolePermissionCache[$roleId]);
        Cache::forget('role_permissions:' . $roleId);
    }

    private static function ensureCurrentGeneration(): void
    {
        if (self::$cacheGeneration !== RequestContext::generation()) {
            self::resetRequestCache();
        }
    }

    private static function roleIdFor(string $userUuid, ?array $user): ?int
    {
        if ($user !== null) {
            return isset($user['role_id']) && is_numeric($user['role_id']) ? (int) $user['role_id'] : null;
        }

        self::ensureCurrentGeneration();
        if (isset(self::$userRoleCache[$userUuid])) {
            return self::$userRoleCache[$userUuid];
        }

        $user = User::getUserByUuid($userUuid);
        if (!$user || !isset($user['role_id']) || !is_numeric($user['role_id'])) {
            return null;
        }

        return self::$userRoleCache[$userUuid] = (int) $user['role_id'];
    }
}
