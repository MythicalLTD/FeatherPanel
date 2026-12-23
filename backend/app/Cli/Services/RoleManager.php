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

namespace App\Cli\Services;

use App\App;
use App\Chat\Role;
use App\Permissions;
use App\Chat\Database;
use App\Chat\Permission;
use App\Helpers\StepUpAuth;
use App\Helpers\RoleSafeguards;
use App\Cli\Support\CliException;
use App\Helpers\PermissionHelper;
use App\Plugins\Events\Events\RolesEvent;
use App\Plugins\Events\Events\PermissionsEvent;

/**
 * Role changes from the command line, under the anti-lockout rules of
 * RoleSafeguards. The rules about what the acting admin outranks do not apply:
 * there is no signed-in admin.
 */
class RoleManager
{
    private const ACTOR_RULES = [
        RoleSafeguards::OWN_ROLE,
        RoleSafeguards::ROLE_OUTRANKS_ACTOR,
        RoleSafeguards::REASSIGN_ROLE_OUTRANKS_ACTOR,
    ];

    /** @return array<string, mixed> */
    public static function create(string $name, string $displayName, string $color): array
    {
        foreach (['Name' => $name, 'Display name' => $displayName] as $label => $value) {
            if (mb_strlen(trim($value)) < 2 || mb_strlen($value) > 255 || preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
                throw new CliException("$label must be 2 to 255 characters on one line");
            }
        }
        if (preg_match('/^#[0-9a-fA-F]{6}$/D', $color) !== 1) {
            throw new CliException('Color must look like #5B8DEF');
        }
        foreach (Role::getAllRoles() as $role) {
            if (strcasecmp((string) $role['name'], $name) === 0) {
                throw new CliException('A role with this name already exists');
            }
        }
        $id = Role::createRole(['name' => trim($name), 'display_name' => trim($displayName), 'color' => $color]);
        $role = $id ? Role::getById($id) : null;
        if ($role === null) {
            throw new CliException('Failed to create the role');
        }
        Events::emit(RolesEvent::onRoleCreated(), ['role' => $role, 'created_by' => null]);
        self::log('created role ' . $role['name']);

        return $role;
    }

    /** @param array<string, mixed> $role */
    public static function grant(array $role, string $permission, bool $allowUnknown): void
    {
        $roleId = (int) $role['id'];
        if (!$allowUnknown && !in_array($permission, array_column(Permissions::getAll(), 'value'), true)) {
            throw new CliException("Unknown permission \"$permission\". See \"roles permissions\", or add --force for a plugin permission");
        }
        if (preg_match('/^[A-Za-z0-9._:*-]{2,255}$/D', $permission) !== 1) {
            throw new CliException('A permission can only contain letters, numbers and . _ : * -');
        }
        if (in_array($permission, RoleSafeguards::rolePermissions($roleId), true)) {
            throw new CliException("{$role['display_name']} already has $permission");
        }
        if (StepUpAuth::isAdminPermission($permission) && RoleSafeguards::isDefaultRegistrationRole($roleId)) {
            throw new CliException(RoleSafeguards::message(RoleSafeguards::DEFAULT_ROLE_ADMIN_PERMISSION_FORBIDDEN));
        }

        $id = Permission::createPermission(['role_id' => $roleId, 'permission' => $permission]);
        if (!$id) {
            throw new CliException('Failed to save the permission');
        }
        PermissionHelper::clearRolePermissionCache($roleId);
        Events::emit(PermissionsEvent::onPermissionCreated(), ['permission' => Permission::getById($id), 'created_by' => null]);
        self::log("granted $permission to role {$role['name']}");
    }

    /** @param array<string, mixed> $role */
    public static function revoke(array $role, string $permission): void
    {
        $roleId = (int) $role['id'];
        $rows = array_filter(
            Permission::getPermissionsByRoleId($roleId),
            static fn (array $row): bool => $row['permission'] === $permission
        );
        if ($rows === []) {
            throw new CliException("{$role['display_name']} does not have $permission");
        }
        if ($permission === Permissions::ADMIN_ROOT && RoleSafeguards::removingRootFromRoleLocksOut($roleId)) {
            throw new CliException(RoleSafeguards::message(RoleSafeguards::LAST_ROOT_ROLE));
        }

        foreach ($rows as $row) {
            if (!Permission::deletePermission((int) $row['id'])) {
                throw new CliException('Failed to remove the permission');
            }
            Events::emit(PermissionsEvent::onPermissionDeleted(), ['permission' => $row, 'deleted_by' => null]);
        }
        PermissionHelper::clearRolePermissionCache($roleId);
        self::log("revoked $permission from role {$role['name']}");
    }

    /**
     * @param array<string, mixed> $role
     * @param array<string, mixed>|null $target role that receives the users
     *
     * @return int number of users moved
     */
    public static function delete(array $role, ?array $target): int
    {
        $roleId = (int) $role['id'];
        $targetId = $target === null ? null : (int) $target['id'];
        $pdo = Database::getPdoConnection();
        $pdo->beginTransaction();
        try {
            // Lock the role rows, so the checks still hold when the role is deleted.
            $pdo->query('SELECT id FROM ' . Role::getTableName() . ' FOR UPDATE')->fetchAll();
            $blockers = array_values(array_diff(
                RoleSafeguards::evaluateDeletion(null, $roleId, $targetId)['blockers'],
                self::ACTOR_RULES
            ));
            if ($blockers !== []) {
                throw new CliException(RoleSafeguards::message($blockers[0])
                    . ($blockers[0] === RoleSafeguards::ROLE_HAS_USERS ? ' with --move-to' : ''));
            }

            $moved = 0;
            if ($targetId !== null) {
                $move = $pdo->prepare('UPDATE featherpanel_users SET role_id = :to_role WHERE role_id = :from_role');
                $move->execute(['to_role' => $targetId, 'from_role' => $roleId]);
                $moved = $move->rowCount();
            }
            // Deleting a role also deletes accounts still assigned to it (foreign key cascade).
            if (RoleSafeguards::roleUserCount($roleId) !== 0) {
                throw new CliException(RoleSafeguards::message(RoleSafeguards::ROLE_HAS_USERS));
            }
            if (!Role::deleteRole($roleId)) {
                throw new CliException('Failed to delete the role');
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }

        PermissionHelper::clearRolePermissionCache($roleId);
        Events::emit(RolesEvent::onRoleDeleted(), [
            'role' => $role,
            'deleted_by' => null,
            'reassigned_to' => $moved > 0 ? $target : null,
            'reassigned_users' => $moved,
        ]);
        self::log("deleted role {$role['name']}, moved $moved user(s)");

        return $moved;
    }

    private static function log(string $message): void
    {
        App::getInstance(true)->getLogger()->info('CLI: ' . $message);
    }
}
