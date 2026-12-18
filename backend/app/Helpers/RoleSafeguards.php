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

use App\App;
use App\Chat\Role;
use App\Permissions;
use App\Chat\Database;
use App\Chat\Permission;
use App\Config\ConfigInterface;

/**
 * Anti-lockout safeguards and permission hierarchy checks for roles.
 *
 * Every role, including the ones shipped with the panel, may be deleted as long
 * as the panel keeps working afterwards:
 *  - at least one role always remains;
 *  - at least one active (not banned, not deleted) account keeps `admin.root`;
 *  - nobody deletes the role they are signed in with;
 *  - the role new accounts receive on sign-up stays valid;
 *  - no account is removed with its role (assigned accounts must be moved first);
 *  - staff without `admin.root` only manage roles whose permissions they hold
 *    themselves, and only move accounts to such roles.
 */
class RoleSafeguards
{
    public const LAST_ROLE = 'LAST_ROLE';
    public const OWN_ROLE = 'CANNOT_DELETE_OWN_ROLE';
    public const ROLE_OUTRANKS_ACTOR = 'ROLE_OUTRANKS_ACTOR';
    public const DEFAULT_REGISTRATION_ROLE = 'DEFAULT_REGISTRATION_ROLE';
    public const ROLE_HAS_USERS = 'ROLE_HAS_USERS';
    public const LAST_ROOT_ROLE = 'LAST_ROOT_ROLE';
    public const INVALID_REASSIGN_ROLE = 'INVALID_REASSIGN_ROLE';
    public const REASSIGN_ROLE_OUTRANKS_ACTOR = 'REASSIGN_ROLE_OUTRANKS_ACTOR';
    public const LAST_ROOT_USER = 'LAST_ROOT_USER';
    public const DEFAULT_ROLE_HAS_ADMIN_PERMISSIONS = 'DEFAULT_ROLE_HAS_ADMIN_PERMISSIONS';
    public const DEFAULT_ROLE_ADMIN_PERMISSION_FORBIDDEN = 'DEFAULT_ROLE_ADMIN_PERMISSION_FORBIDDEN';

    /** Role created by the default seed for regular accounts. */
    private const SEED_USER_ROLE_ID = 1;

    /** Role created by the default seed for administrators. */
    private const SEED_ADMIN_ROLE_ID = 4;

    /**
     * Human-readable explanation for every guard code.
     *
     * @var array<string, string>
     */
    private const MESSAGES = [
        self::LAST_ROLE => 'The last remaining role cannot be deleted',
        self::OWN_ROLE => 'You cannot delete the role assigned to your own account',
        self::ROLE_OUTRANKS_ACTOR => 'This role has permissions you do not hold yourself',
        self::DEFAULT_REGISTRATION_ROLE => 'This role is given to new accounts on sign-up. Choose another default registration role first',
        self::ROLE_HAS_USERS => 'Users are still assigned to this role. Choose a role to move them to',
        self::LAST_ROOT_ROLE => 'This change would leave no active account with admin.root',
        self::INVALID_REASSIGN_ROLE => 'Choose an existing role other than the one being deleted',
        self::REASSIGN_ROLE_OUTRANKS_ACTOR => 'You can only move users to a role whose permissions you hold yourself',
        self::LAST_ROOT_USER => 'This is the last active account with admin.root',
        self::DEFAULT_ROLE_HAS_ADMIN_PERMISSIONS => 'A role with admin permissions cannot be the default registration role',
        self::DEFAULT_ROLE_ADMIN_PERMISSION_FORBIDDEN => 'Admin permissions cannot be added to the default registration role',
    ];

    /** HTTP status for every guard code. */
    private const STATUSES = [
        self::LAST_ROLE => 409,
        self::OWN_ROLE => 409,
        self::ROLE_OUTRANKS_ACTOR => 403,
        self::DEFAULT_REGISTRATION_ROLE => 409,
        self::ROLE_HAS_USERS => 409,
        self::LAST_ROOT_ROLE => 409,
        self::INVALID_REASSIGN_ROLE => 400,
        self::REASSIGN_ROLE_OUTRANKS_ACTOR => 403,
        self::LAST_ROOT_USER => 409,
        self::DEFAULT_ROLE_HAS_ADMIN_PERMISSIONS => 400,
        self::DEFAULT_ROLE_ADMIN_PERMISSION_FORBIDDEN => 409,
    ];

    public static function message(string $code): string
    {
        return self::MESSAGES[$code] ?? 'This role change is not allowed';
    }

    public static function status(string $code): int
    {
        return self::STATUSES[$code] ?? 400;
    }

    /**
     * Permission nodes on a role, read straight from the database (no cache), so
     * guard decisions never rely on a stale entry.
     *
     * @return list<string>
     */
    public static function rolePermissions(int $roleId): array
    {
        if ($roleId <= 0) {
            return [];
        }

        return array_values(array_map(
            static fn (array $row): string => (string) ($row['permission'] ?? ''),
            Permission::getPermissionsByRoleId($roleId)
        ));
    }

    public static function roleGrantsRoot(int $roleId): bool
    {
        return in_array(Permissions::ADMIN_ROOT, self::rolePermissions($roleId), true);
    }

    public static function roleHasAdminPermissions(int $roleId): bool
    {
        foreach (self::rolePermissions($roleId) as $permission) {
            if (StepUpAuth::isAdminPermission($permission)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the acting account may manage (edit, delete, change permissions of,
     * or move accounts to) the given role.
     *
     * `admin.root` may manage every role. Anyone else may only manage roles whose
     * every permission node they hold themselves, and never a role with `admin.root`.
     */
    public static function actorMayManageRole(?array $actor, int $roleId): bool
    {
        if (!is_array($actor) || empty($actor['uuid'])) {
            return false;
        }
        if (AdminRank::isRoot($actor)) {
            return true;
        }
        foreach (self::rolePermissions($roleId) as $permission) {
            if (!AdminRank::mayGrantPermission($actor, $permission)) {
                return false;
            }
        }

        return true;
    }

    /** Role id stored as the default registration role (null when unset or invalid). */
    public static function configuredDefaultRoleId(): ?int
    {
        try {
            $value = App::getInstance(true)->getConfig()->getSetting(ConfigInterface::APP_DEFAULT_ROLE_ID, null);
        } catch (\Throwable) {
            return null;
        }
        if ($value === null || !ctype_digit(trim($value))) {
            return null;
        }
        $id = (int) trim($value);

        return $id > 0 ? $id : null;
    }

    /**
     * The role new accounts receive (sign-up, SSO, OIDC, LDAP, Discord, admin and CLI
     * creation without an explicit role).
     *
     * Order: the configured default role, then the seeded `user` role, then the
     * oldest role without admin permissions. A candidate that has gained admin
     * permissions is skipped so sign-ups never land on a staff role.
     */
    public static function defaultRegistrationRoleId(): ?int
    {
        $candidates = [];
        $configured = self::configuredDefaultRoleId();
        if ($configured !== null) {
            $candidates[] = $configured;
        }
        $candidates[] = self::SEED_USER_ROLE_ID;
        foreach ($candidates as $candidate) {
            if (Role::getById($candidate) !== null && !self::roleHasAdminPermissions($candidate)) {
                return $candidate;
            }
        }
        foreach (Role::getAllRoles() as $role) {
            $id = (int) $role['id'];
            if (!self::roleHasAdminPermissions($id)) {
                return $id;
            }
        }

        return null;
    }

    public static function isDefaultRegistrationRole(int $roleId): bool
    {
        return $roleId > 0 && self::defaultRegistrationRoleId() === $roleId;
    }

    /**
     * The role given to the very first account (and to imported root administrators).
     * Prefers the seeded admin role while it still has `admin.root`, otherwise the
     * oldest role that has it.
     */
    public static function rootRoleId(): ?int
    {
        if (Role::getById(self::SEED_ADMIN_ROLE_ID) !== null && self::roleGrantsRoot(self::SEED_ADMIN_ROLE_ID)) {
            return self::SEED_ADMIN_ROLE_ID;
        }
        foreach (Role::getAllRoles() as $role) {
            $id = (int) $role['id'];
            if (self::roleGrantsRoot($id)) {
                return $id;
            }
        }

        return null;
    }

    /** Number of accounts (in any state) assigned to a role. */
    public static function roleUserCount(int $roleId): int
    {
        $stmt = Database::getPdoConnection()->prepare('SELECT COUNT(*) FROM featherpanel_users WHERE role_id = :role_id');
        $stmt->execute(['role_id' => $roleId]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Account counts per role id (accounts in any state).
     *
     * @return array<int, int>
     */
    public static function userCountsByRole(): array
    {
        $rows = Database::getPdoConnection()->query('SELECT role_id, COUNT(*) AS total FROM featherpanel_users GROUP BY role_id');
        $counts = [];
        foreach ($rows ? $rows->fetchAll(\PDO::FETCH_ASSOC) : [] as $row) {
            $counts[(int) $row['role_id']] = (int) $row['total'];
        }

        return $counts;
    }

    /** @return list<int> ids of roles holding `admin.root` */
    public static function rootRoleIds(): array
    {
        $stmt = Database::getPdoConnection()->prepare('SELECT DISTINCT role_id FROM featherpanel_permissions WHERE permission = :root');
        $stmt->execute(['root' => Permissions::ADMIN_ROOT]);

        return array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * Active accounts (not banned, not deleted) whose role holds `admin.root`.
     *
     * @param list<int> $excludeRoleIds roles treated as not granting root
     * @param list<int> $extraRootRoleIds roles treated as granting root
     * @param list<int> $excludeUserIds accounts left out of the count
     */
    public static function activeRootUserCount(array $excludeRoleIds = [], array $extraRootRoleIds = [], array $excludeUserIds = []): int
    {
        $roleIds = array_values(array_diff(array_unique(array_merge(self::rootRoleIds(), $extraRootRoleIds)), $excludeRoleIds));
        if ($roleIds === []) {
            return 0;
        }
        $params = [];
        $rolePlaceholders = [];
        foreach ($roleIds as $i => $id) {
            $rolePlaceholders[] = ':r' . $i;
            $params['r' . $i] = (int) $id;
        }
        $sql = "SELECT COUNT(*) FROM featherpanel_users WHERE banned = 'false' AND deleted = 'false' AND role_id IN (" . implode(',', $rolePlaceholders) . ')';
        if ($excludeUserIds !== []) {
            $userPlaceholders = [];
            foreach (array_values($excludeUserIds) as $i => $id) {
                $userPlaceholders[] = ':u' . $i;
                $params['u' . $i] = (int) $id;
            }
            $sql .= ' AND id NOT IN (' . implode(',', $userPlaceholders) . ')';
        }
        $stmt = Database::getPdoConnection()->prepare($sql);
        $stmt->execute($params);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Whether removing `admin.root` from a role would leave the panel without an
     * active root account (only when there was at least one before).
     */
    public static function removingRootFromRoleLocksOut(int $roleId): bool
    {
        $rootRows = array_count_values(self::rolePermissions($roleId))[Permissions::ADMIN_ROOT] ?? 0;
        if ($rootRows !== 1) {
            // No root on this role, or a duplicate row keeps it after this one goes.
            return false;
        }
        $before = self::activeRootUserCount();

        return $before > 0 && self::activeRootUserCount([$roleId]) === 0;
    }

    /**
     * Whether a change to an account (new role, ban or deletion) would remove the
     * last active root account.
     */
    public static function userChangeLocksOut(array $user, ?int $newRoleId, bool $deactivating): bool
    {
        $currentRoleId = (int) ($user['role_id'] ?? 0);
        $isActive = ($user['banned'] ?? 'false') !== 'true' && ($user['deleted'] ?? 'false') !== 'true';
        if (!$isActive || !self::roleGrantsRoot($currentRoleId)) {
            return false;
        }
        $staysRoot = !$deactivating && ($newRoleId === null || $newRoleId === $currentRoleId || self::roleGrantsRoot($newRoleId));
        if ($staysRoot) {
            return false;
        }

        return self::activeRootUserCount([], [], [(int) ($user['id'] ?? 0)]) === 0;
    }

    /**
     * Evaluate deleting a role. Returns every blocking guard code (empty when the
     * deletion may go ahead) plus the facts the admin UI shows.
     *
     * @return array{blockers: list<string>, user_count: int, requires_reassign: bool, is_default_registration: bool, grants_root: bool, is_own_role: bool}
     */
    public static function evaluateDeletion(?array $actor, int $roleId, ?int $reassignRoleId): array
    {
        $blockers = [];
        $userCount = self::roleUserCount($roleId);
        $isOwnRole = is_array($actor) && isset($actor['role_id']) && (int) $actor['role_id'] === $roleId;
        $isDefault = self::isDefaultRegistrationRole($roleId);
        $grantsRoot = self::roleGrantsRoot($roleId);

        if (Role::getCount() <= 1) {
            $blockers[] = self::LAST_ROLE;
        }
        if ($isOwnRole) {
            $blockers[] = self::OWN_ROLE;
        }
        if (!self::actorMayManageRole($actor, $roleId)) {
            $blockers[] = self::ROLE_OUTRANKS_ACTOR;
        }
        if ($isDefault) {
            $blockers[] = self::DEFAULT_REGISTRATION_ROLE;
        }

        $targetGrantsRoot = false;
        if ($userCount > 0) {
            if ($reassignRoleId === null) {
                $blockers[] = self::ROLE_HAS_USERS;
            } elseif ($reassignRoleId === $roleId || Role::getById($reassignRoleId) === null) {
                $blockers[] = self::INVALID_REASSIGN_ROLE;
            } else {
                if (!self::actorMayManageRole($actor, $reassignRoleId)) {
                    $blockers[] = self::REASSIGN_ROLE_OUTRANKS_ACTOR;
                }
                $targetGrantsRoot = self::roleGrantsRoot($reassignRoleId);
            }
        }

        if ($grantsRoot && !$targetGrantsRoot) {
            $before = self::activeRootUserCount();
            if ($before > 0 && self::activeRootUserCount([$roleId]) === 0) {
                $blockers[] = self::LAST_ROOT_ROLE;
            }
        }

        return [
            'blockers' => array_values(array_unique($blockers)),
            'user_count' => $userCount,
            'requires_reassign' => $userCount > 0,
            'is_default_registration' => $isDefault,
            'grants_root' => $grantsRoot,
            'is_own_role' => $isOwnRole,
        ];
    }

    /**
     * Roles the acting account may move users to when deleting the given role.
     *
     * @return list<array{id: int, name: string, display_name: string, color: string}>
     */
    public static function reassignTargets(?array $actor, int $roleId): array
    {
        $targets = [];
        foreach (Role::getAllRoles() as $role) {
            $id = (int) $role['id'];
            if ($id === $roleId || !self::actorMayManageRole($actor, $id)) {
                continue;
            }
            $targets[] = [
                'id' => $id,
                'name' => (string) $role['name'],
                'display_name' => (string) $role['display_name'],
                'color' => (string) $role['color'],
            ];
        }

        return $targets;
    }
}
