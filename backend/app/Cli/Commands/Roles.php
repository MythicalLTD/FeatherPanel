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

namespace App\Cli\Commands;

use App\Cli\App;
use App\Permissions;
use App\Cli\CommandBuilder;
use App\Cli\Support\Output;
use App\Cli\Support\Prompt;
use App\Cli\Support\Arguments;
use App\Cli\Services\Inventory;
use App\Helpers\RoleSafeguards;
use App\Cli\Support\Subcommands;
use App\Cli\Services\RoleManager;
use App\Cli\Services\UserManager;

class Roles extends App implements CommandBuilder
{
    private const COLUMNS = ['id', 'name', 'display_name', 'users', 'permissions', 'full_admin', 'default'];

    public static function execute(array $args): void
    {
        Subcommands::run('roles', $args, self::getSubCommands(), [
            'list' => self::list(...),
            'show' => self::show(...),
            'create' => self::create(...),
            'grant' => self::grant(...),
            'revoke' => self::revoke(...),
            'permissions' => self::permissions(...),
            'delete' => self::delete(...),
        ], ['search', 'display-name', 'color', 'move-to'], ['json', 'yes', 'force']);
    }

    public static function getDescription(): string
    {
        return 'Manage roles and their permissions: full-screen UI, or subcommands for scripts';
    }

    public static function getSubCommands(): array
    {
        return [
            'list' => 'List roles [--search=text] [--json]',
            'show' => 'Show a role and its permissions: roles show <role> [--json]',
            'create' => 'Create a role: roles create <name> [--display-name=text] [--color=#5B8DEF]',
            'grant' => 'Give a role a permission: roles grant <role> <permission> [--force for a plugin permission]',
            'revoke' => 'Take a permission from a role: roles revoke <role> <permission>',
            'permissions' => 'List the permissions the panel knows [--search=text] [--json]',
            'delete' => 'Delete a role: roles delete <role> [--move-to=role for its users] [--yes]',
        ];
    }

    private static function list(Arguments $args): void
    {
        $rows = Inventory::roles($args->get('search') ?? '');
        if ($args->has('json')) {
            Output::json($rows);

            return;
        }
        if ($rows === []) {
            Output::line('No roles found.');

            return;
        }
        Output::table(self::COLUMNS, array_map(
            static fn (array $row): array => array_map(static fn (string $column): mixed => $row[$column], self::COLUMNS),
            $rows
        ));
    }

    private static function show(Arguments $args): void
    {
        $role = UserManager::findRole($args->requirePositional(0, 'role'));
        $permissions = RoleSafeguards::rolePermissions((int) $role['id']);
        if ($args->has('json')) {
            Output::json($role + ['permissions' => $permissions]);

            return;
        }
        Output::details([
            'id' => $role['id'],
            'name' => $role['name'],
            'display_name' => $role['display_name'],
            'color' => $role['color'],
            'users' => RoleSafeguards::roleUserCount((int) $role['id']),
        ]);
        Output::line();
        Output::line($permissions === [] ? 'No permissions.' : implode(PHP_EOL, array_map(Output::clean(...), $permissions)));
    }

    private static function create(Arguments $args): void
    {
        $name = $args->requirePositional(0, 'name');
        $role = RoleManager::create($name, $args->get('display-name') ?? ucfirst($name), $args->get('color') ?? '#5B8DEF');
        Output::success("Created role {$role['display_name']} (id {$role['id']})");
    }

    private static function grant(Arguments $args): void
    {
        $role = UserManager::findRole($args->requirePositional(0, 'role'));
        $permission = $args->requirePositional(1, 'permission');
        RoleManager::grant($role, $permission, $args->has('force'));
        Output::success("{$role['display_name']} now has $permission");
    }

    private static function revoke(Arguments $args): void
    {
        $role = UserManager::findRole($args->requirePositional(0, 'role'));
        $permission = $args->requirePositional(1, 'permission');
        RoleManager::revoke($role, $permission);
        Output::success("{$role['display_name']} no longer has $permission");
    }

    private static function permissions(Arguments $args): void
    {
        $search = strtolower($args->get('search') ?? '');
        $rows = array_values(array_filter(
            Permissions::getAll(),
            static fn (array $row): bool => $search === '' || str_contains(strtolower($row['value'] . ' ' . $row['description']), $search)
        ));
        $args->has('json')
            ? Output::json($rows)
            : Output::table(['permission', 'description'], array_map(static fn (array $row): array => [$row['value'], $row['description']], $rows));
    }

    private static function delete(Arguments $args): void
    {
        $role = UserManager::findRole($args->requirePositional(0, 'role'));
        $target = $args->has('move-to') ? UserManager::findRole((string) $args->get('move-to')) : null;
        Prompt::confirm("Delete the role {$role['display_name']} (id {$role['id']})?", $args->has('yes'));
        $moved = RoleManager::delete($role, $target);
        Output::success("Deleted role {$role['display_name']}" . ($moved > 0 ? ", moved $moved user(s) to {$target['display_name']}" : ''));
    }
}
