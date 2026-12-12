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

namespace App;

/**
 * Permission nodes used inside a team.
 *
 * A team role (or a member's custom permissions) holds two kinds of nodes: the team.* nodes
 * below, which control what the member may do with the team itself, and the regular server
 * subuser nodes (SubuserPermissions), which apply to every server shared with the team.
 */
class TeamPermissions
{
    public const SETTINGS_UPDATE = 'team.settings.update';
    public const MEMBERS_INVITE = 'team.members.invite';
    public const MEMBERS_MANAGE = 'team.members.manage';
    public const ROLES_MANAGE = 'team.roles.manage';
    public const SERVERS_MANAGE = 'team.servers.manage';
    public const ACTIVITY_READ = 'team.activity.read';
    public const NETWORKS_MANAGE = 'team.networks.manage';

    /** @var list<string> */
    public const TEAM_PERMISSIONS = [
        self::SETTINGS_UPDATE,
        self::MEMBERS_INVITE,
        self::MEMBERS_MANAGE,
        self::ROLES_MANAGE,
        self::SERVERS_MANAGE,
        self::ACTIVITY_READ,
        self::NETWORKS_MANAGE,
    ];

    /** Read-only server nodes (used by the default Viewer preset). */
    private const READ_SERVER_PERMISSIONS = [
        SubuserPermissions::WEBSOCKET_CONNECT,
        SubuserPermissions::FILE_READ,
        SubuserPermissions::FILE_READ_CONTENT,
        SubuserPermissions::BACKUP_READ,
        SubuserPermissions::ALLOCATION_READ,
        SubuserPermissions::STARTUP_READ,
        SubuserPermissions::DATABASE_READ,
        SubuserPermissions::SCHEDULE_READ,
        SubuserPermissions::ACTIVITY_READ,
    ];

    /**
     * Server nodes a team can grant (core + plugin subuser nodes).
     *
     * @return list<string>
     */
    public static function serverPermissions(): array
    {
        return array_values(array_unique(SubuserPermissions::getAllPermissionValues()));
    }

    /**
     * Every node a team role may hold.
     *
     * @return list<string>
     */
    public static function all(): array
    {
        return array_values(array_unique(array_merge(self::TEAM_PERMISSIONS, self::serverPermissions())));
    }

    /**
     * Grouped catalog for the UI: the "team" group first, then the server subuser groups.
     *
     * @return array<string, array{permissions: list<string>}>
     */
    public static function grouped(): array
    {
        $grouped = ['team' => ['permissions' => self::TEAM_PERMISSIONS]];
        foreach (SubuserPermissions::getGroupedPermissions() as $key => $group) {
            if (!is_array($group) || !isset($group['permissions']) || !is_array($group['permissions'])) {
                continue;
            }
            $grouped[(string) $key] = ['permissions' => array_values(array_filter($group['permissions'], 'is_string'))];
        }

        return $grouped;
    }

    /**
     * Keep only the server nodes of a permission list.
     *
     * @param list<string> $permissions
     *
     * @return list<string>
     */
    public static function onlyServer(array $permissions): array
    {
        return array_values(array_intersect(array_values(array_unique($permissions)), self::serverPermissions()));
    }

    /**
     * Validate a requested permission list: a JSON list of known nodes.
     *
     * @return list<string>|null null when the input is not a list or holds an unknown node
     */
    public static function normalize(mixed $input): ?array
    {
        if (!is_array($input) || !array_is_list($input)) {
            return null;
        }
        $known = self::all();
        $out = [];
        foreach ($input as $node) {
            if (!is_string($node)) {
                return null;
            }
            $node = trim($node);
            if ($node === '') {
                continue;
            }
            if (!in_array($node, $known, true)) {
                return null;
            }
            $out[] = $node;
        }

        return array_values(array_unique($out));
    }

    /**
     * Decode a stored JSON permission list (unreadable values become an empty list).
     *
     * @return list<string>
     */
    public static function decode(mixed $stored): array
    {
        if ($stored === null || $stored === '') {
            return [];
        }
        $decoded = is_array($stored) ? $stored : json_decode((string) $stored, true);
        if (!is_array($decoded)) {
            return [];
        }

        return array_values(array_unique(array_filter($decoded, static fn ($p): bool => is_string($p) && $p !== '')));
    }

    /**
     * Presets created with every new team. Higher priority = higher rank.
     *
     * @return list<array{name: string, priority: int, is_default: bool, permissions: list<string>}>
     */
    public static function defaultRoles(): array
    {
        $server = self::serverPermissions();

        return [
            [
                'name' => 'Manager',
                'priority' => 30,
                'is_default' => false,
                'permissions' => array_values(array_merge([
                    self::MEMBERS_INVITE,
                    self::MEMBERS_MANAGE,
                    self::ROLES_MANAGE,
                    self::SERVERS_MANAGE,
                    self::NETWORKS_MANAGE,
                    self::ACTIVITY_READ,
                ], $server)),
            ],
            [
                'name' => 'Operator',
                'priority' => 20,
                'is_default' => false,
                'permissions' => array_values(array_unique(array_merge([self::ACTIVITY_READ], self::READ_SERVER_PERMISSIONS, [
                    SubuserPermissions::CONTROL_CONSOLE,
                    SubuserPermissions::CONTROL_START,
                    SubuserPermissions::CONTROL_STOP,
                    SubuserPermissions::CONTROL_RESTART,
                    SubuserPermissions::FILE_CREATE,
                    SubuserPermissions::FILE_UPDATE,
                    SubuserPermissions::FILE_DELETE,
                    SubuserPermissions::FILE_ARCHIVE,
                    SubuserPermissions::FILE_SFTP,
                    SubuserPermissions::BACKUP_CREATE,
                ]))),
            ],
            [
                'name' => 'Viewer',
                'priority' => 10,
                'is_default' => true,
                'permissions' => self::READ_SERVER_PERMISSIONS,
            ],
        ];
    }
}
