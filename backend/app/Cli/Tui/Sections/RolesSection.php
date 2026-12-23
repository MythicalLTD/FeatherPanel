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

namespace App\Cli\Tui\Sections;

use App\Cli\Tui\Tui;
use App\Chat\Permission;
use App\Cli\Tui\Section;
use App\Cli\Services\Inventory;
use App\Cli\Tui\Modals\InfoModal;

class RolesSection extends Section
{
    public function id(): string
    {
        return 'roles';
    }

    public function title(): string
    {
        return 'Roles';
    }

    public function columns(): array
    {
        return ['ID' => 5, 'Name' => 0, 'Users' => 7, 'Permissions' => 11, 'Notes' => 16];
    }

    public function load(int $page, int $limit, string $search): array
    {
        $rows = Inventory::roles($search);

        return ['rows' => array_slice($rows, ($page - 1) * $limit, $limit), 'total' => count($rows)];
    }

    public function cells(array $row): array
    {
        return [
            (string) $row['id'],
            $row['display_name'],
            (string) $row['users'],
            (string) $row['permissions'],
            $row['full_admin'] ? ['full admin', 'warning'] : [$row['default'] ? 'new accounts' : '', 'muted'],
        ];
    }

    public function open(Tui $tui, array $row): void
    {
        $permissions = array_column(Permission::getPermissionsByRoleId((int) $row['id']), 'permission');
        $tui->open(new InfoModal((string) $row['display_name'], ['permissions' => implode(' ', $permissions)] + $row));
    }
}
