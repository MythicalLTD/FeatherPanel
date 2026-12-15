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
    /** Team nodes for a shared VDS are its subuser permissions with this prefix ("vds.power"). */
    public const VDS_PREFIX = 'vds.';

    /** Team nodes for a shared WebSpace are its subuser permissions with this prefix ("webspace.file.read"). */
    public const WEBSPACE_PREFIX = 'webspace.';

    /** VDS subuser permissions (the same list the VDS users page offers). */
    public const VDS_SUBUSER_PERMISSIONS = [
        'power',
        'console',
        'backup',
        'snapshot',
        'reinstall',
        'settings',
        'iso.upload',
        'firewall',
        'schedules',
        'activity.read',
    ];

    private const READ_VDS_PERMISSIONS = ['activity.read'];

    private const OPERATE_VDS_PERMISSIONS = ['power', 'console', 'backup', 'activity.read'];

    private const READ_WEBSPACE_PERMISSIONS = [
        WebSpaceSubuserPermissions::FILE_READ,
        WebSpaceSubuserPermissions::FILE_READ_CONTENT,
        WebSpaceSubuserPermissions::CONSOLE_OUTPUT,
        WebSpaceSubuserPermissions::BACKUP_READ,
        WebSpaceSubuserPermissions::ACTIVITY_READ,
        WebSpaceSubuserPermissions::SETTINGS_READ,
        WebSpaceSubuserPermissions::SCHEDULE_READ,
        WebSpaceSubuserPermissions::DATABASE_READ,
        WebSpaceSubuserPermissions::DNS_READ,
    ];

    private const OPERATE_WEBSPACE_PERMISSIONS = [
        WebSpaceSubuserPermissions::CONTROL_START,
        WebSpaceSubuserPermissions::CONTROL_STOP,
        WebSpaceSubuserPermissions::CONTROL_RESTART,
        WebSpaceSubuserPermissions::CONSOLE_SEND,
        WebSpaceSubuserPermissions::FILE_CREATE,
        WebSpaceSubuserPermissions::FILE_UPDATE,
        WebSpaceSubuserPermissions::FILE_DELETE,
        WebSpaceSubuserPermissions::FILE_SFTP,
        WebSpaceSubuserPermissions::BACKUP_CREATE,
    ];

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
        return array_values(array_unique(array_merge(self::TEAM_PERMISSIONS, self::serverPermissions(), self::vdsPermissions(), self::webspacePermissions())));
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
        $grouped['vds'] = ['permissions' => self::vdsPermissions()];
        $grouped['webspace'] = ['permissions' => self::webspacePermissions()];

        return $grouped;
    }

    /**
     * Keep only the server nodes of a permission list.
     *
     * @return list<string>
     */
    /**
     * Team nodes for shared VDS ("vds.power", ...).
     *
     * @return list<string>
     */
    public static function vdsPermissions(): array
    {
        return self::prefixed(self::VDS_PREFIX, self::VDS_SUBUSER_PERMISSIONS);
    }

    /**
     * Team nodes for shared WebSpaces ("webspace.file.read", ...).
     *
     * @return list<string>
     */
    public static function webspacePermissions(): array
    {
        return self::prefixed(self::WEBSPACE_PREFIX, WebSpaceSubuserPermissions::PERMISSIONS);
    }

    /**
     * The VDS subuser permissions among team nodes, without the prefix.
     *
     * @param list<string> $permissions
     *
     * @return list<string>
     */
    public static function onlyVds(array $permissions): array
    {
        return self::unprefixed(self::VDS_PREFIX, $permissions, self::VDS_SUBUSER_PERMISSIONS);
    }

    /**
     * The WebSpace subuser permissions among team nodes, without the prefix.
     *
     * @param list<string> $permissions
     *
     * @return list<string>
     */
    public static function onlyWebspace(array $permissions): array
    {
        return self::unprefixed(self::WEBSPACE_PREFIX, $permissions, WebSpaceSubuserPermissions::PERMISSIONS);
    }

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
                ], $server, self::vdsPermissions(), self::webspacePermissions())),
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
                ], self::prefixed(self::VDS_PREFIX, self::OPERATE_VDS_PERMISSIONS), self::prefixed(self::WEBSPACE_PREFIX, array_merge(self::READ_WEBSPACE_PERMISSIONS, self::OPERATE_WEBSPACE_PERMISSIONS))))),
            ],
            [
                'name' => 'Viewer',
                'priority' => 10,
                'is_default' => true,
                'permissions' => array_values(array_merge(self::READ_SERVER_PERMISSIONS, self::prefixed(self::VDS_PREFIX, self::READ_VDS_PERMISSIONS), self::prefixed(self::WEBSPACE_PREFIX, self::READ_WEBSPACE_PERMISSIONS))),
            ],
        ];
    }

    /**
     * @param list<string> $nodes
     *
     * @return list<string>
     */
    private static function prefixed(string $prefix, array $nodes): array
    {
        return array_values(array_unique(array_map(static fn (string $node): string => $prefix . $node, $nodes)));
    }

    /**
     * @param list<string> $permissions
     * @param list<string> $known
     *
     * @return list<string>
     */
    private static function unprefixed(string $prefix, array $permissions, array $known): array
    {
        $out = [];
        foreach ($permissions as $permission) {
            if (str_starts_with($permission, $prefix) && in_array($node = substr($permission, strlen($prefix)), $known, true)) {
                $out[] = $node;
            }
        }

        return array_values(array_unique($out));
    }
}
