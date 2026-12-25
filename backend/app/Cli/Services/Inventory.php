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

use App\Chat\Node;
use App\Chat\Role;
use App\Chat\User;
use App\Chat\Server;
use App\Chat\VmNode;
use App\Chat\WebNode;
use App\Chat\WebSpace;
use App\Chat\Permission;
use App\Chat\VmInstance;
use App\Helpers\RoleSafeguards;

/**
 * Read-only lists shared by the scriptable commands and the TUI.
 */
class Inventory
{
    /**
     * @return list<array<string, mixed>>
     */
    public static function roles(string $search = ''): array
    {
        $default = RoleSafeguards::defaultRegistrationRoleId();
        $rows = [];
        foreach (Role::getAllRoles() as $role) {
            if ($search !== '' && !str_contains(strtolower($role['name'] . ' ' . $role['display_name']), strtolower($search))) {
                continue;
            }
            $id = (int) $role['id'];
            $rows[] = [
                'id' => $id,
                'name' => $role['name'],
                'display_name' => $role['display_name'],
                'users' => RoleSafeguards::roleUserCount($id),
                'permissions' => Permission::getCountByRoleId($id),
                'full_admin' => RoleSafeguards::roleGrantsRoot($id),
                'default' => $id === $default,
            ];
        }

        return $rows;
    }

    /** @return array<string, int> */
    public static function totals(): array
    {
        $pdo = \App\Chat\Database::getPdoConnection();

        return [
            'users' => User::getCount(''),
            'banned' => (int) $pdo->query("SELECT COUNT(*) FROM featherpanel_users WHERE banned = 'true' AND deleted = 'false'")->fetchColumn(),
            'servers' => Server::getCount(),
            'suspended' => (int) $pdo->query('SELECT COUNT(*) FROM featherpanel_servers WHERE suspended = 1')->fetchColumn(),
            'vds' => VmInstance::countAll(),
            'webspaces' => WebSpace::countAll(),
            'game_nodes' => Node::getNodesCount(),
            'vds_nodes' => VmNode::getVmNodesCount(),
            'web_nodes' => WebNode::getWebNodesCount(),
            'roles' => Role::getCount(),
        ];
    }
}
