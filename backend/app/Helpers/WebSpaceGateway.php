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
use App\Permissions;
use App\Chat\WebSpace;
use App\Chat\WebSpaceSubuser;
use App\WebSpaceSubuserPermissions;

/**
 * WebSpaceGateway - Access control helper for WebSpaces (owner, admin, or subuser).
 */
class WebSpaceGateway
{
    /**
     * WebSpace permissions that stay available to staff holding only
     * admin.webspaces.view. Everything else needs admin.webspaces.edit (or ownership).
     */
    private const VIEW_ONLY_PERMISSIONS = [
        WebSpaceSubuserPermissions::FILE_READ,
        WebSpaceSubuserPermissions::FILE_READ_CONTENT,
        WebSpaceSubuserPermissions::CONSOLE_OUTPUT,
        WebSpaceSubuserPermissions::BACKUP_READ,
        WebSpaceSubuserPermissions::ACTIVITY_READ,
        WebSpaceSubuserPermissions::SETTINGS_READ,
        WebSpaceSubuserPermissions::SCHEDULE_READ,
        WebSpaceSubuserPermissions::USER_READ,
        WebSpaceSubuserPermissions::DATABASE_READ,
        WebSpaceSubuserPermissions::MAIL_READ,
        WebSpaceSubuserPermissions::DNS_READ,
    ];

    /**
     * Check if a user can access a WebSpace by full UUID or uuidShort.
     */
    public static function canUserAccessWebSpace(string $userUuid, string $webspaceUuidOrShort): bool
    {
        if (PermissionHelper::hasPermission($userUuid, Permissions::ADMIN_WEBSPACES_VIEW)) {
            return true;
        }

        $user = User::getUserByUuid($userUuid);
        if (!$user) {
            return false;
        }

        $space = self::resolveWebSpace($webspaceUuidOrShort);
        if (!$space) {
            return false;
        }

        if (isset($space['owner_id']) && (int) $space['owner_id'] === (int) $user['id']) {
            return true;
        }

        if (WebSpaceSubuser::getByUserAndWebSpace((int) $user['id'], (int) $space['id']) !== null) {
            return true;
        }

        // Shared with a team the user belongs to.
        return TeamAccess::webspaceGrant((int) $user['id'], (int) $space['id']) !== null;
    }

    /**
     * WebSpace permissions a user holds through teams on one WebSpace.
     *
     * @return list<string>
     */
    public static function teamPermissions(int $userId, int $webspaceId): array
    {
        return TeamAccess::webspaceGrant($userId, $webspaceId)['permissions'] ?? [];
    }

    /**
     * Owner and edit-capable admin always true; view-only staff keep the read-only
     * subset; otherwise the subuser must hold the permission itself.
     *
     * @param array<string, mixed> $space
     */
    public static function hasPermission(string $userUuid, array $space, string $permission): bool
    {
        if (PermissionHelper::hasPermission($userUuid, Permissions::ADMIN_WEBSPACES_EDIT)) {
            return true;
        }

        $user = User::getUserByUuid($userUuid);
        if ($user && isset($space['owner_id']) && (int) $space['owner_id'] === (int) $user['id']) {
            return true;
        }

        // Staff holding only admin.webspaces.view keep the read-only subset, and an
        // explicit subuser grant still counts for them.
        if (
            PermissionHelper::hasPermission($userUuid, Permissions::ADMIN_WEBSPACES_VIEW)
            && in_array($permission, self::VIEW_ONLY_PERMISSIONS, true)
        ) {
            return true;
        }

        if (!$user) {
            return false;
        }

        if (WebSpaceSubuser::hasPermission((int) $user['id'], (int) ($space['id'] ?? 0), $permission)) {
            return true;
        }

        return in_array($permission, self::teamPermissions((int) $user['id'], (int) ($space['id'] ?? 0)), true);
    }

    /**
     * @param array<string, mixed> $space
     */
    public static function isSuspended(array $space): bool
    {
        return strtolower((string) ($space['status'] ?? '')) === 'suspended';
    }

    /**
     * @param array<string, mixed> $space
     */
    public static function canControl(string $userUuid, array $space, string $action): bool
    {
        if (self::isSuspended($space)) {
            return false;
        }

        $action = strtolower(trim($action));
        $permission = match ($action) {
            'start' => WebSpaceSubuserPermissions::CONTROL_START,
            'stop', 'kill' => WebSpaceSubuserPermissions::CONTROL_STOP,
            'restart' => WebSpaceSubuserPermissions::CONTROL_RESTART,
            default => null,
        };

        if ($permission === null) {
            return false;
        }

        return self::hasPermission($userUuid, $space, $permission);
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function resolveWebSpace(string $webspaceUuidOrShort): ?array
    {
        $key = trim($webspaceUuidOrShort);
        if ($key === '') {
            return null;
        }

        if (WebSpace::isValidUuid($key)) {
            return WebSpace::getByUuid($key);
        }

        return WebSpace::getByUuidShort($key);
    }
}
