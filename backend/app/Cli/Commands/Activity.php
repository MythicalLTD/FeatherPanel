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
use App\Chat\Database;
use App\Cli\CommandBuilder;
use App\Cli\Support\Output;
use App\Cli\Support\Arguments;
use App\Cli\Support\Subcommands;
use App\Cli\Services\UserManager;

class Activity extends App implements CommandBuilder
{
    public static function execute(array $args): void
    {
        Subcommands::run(null, $args, self::getSubCommands(), ['list' => self::list(...)], ['user', 'name', 'limit'], ['json']);
    }

    public static function getDescription(): string
    {
        return 'Read the account activity log';
    }

    public static function getSubCommands(): array
    {
        return [
            'list' => 'Latest activity first [--user=user] [--name=event] [--limit=25] [--json]',
        ];
    }

    private static function list(Arguments $args): void
    {
        $where = [];
        $params = [];
        if ($args->has('user')) {
            $where[] = 'a.user_uuid = :user_uuid';
            $params['user_uuid'] = UserManager::find((string) $args->get('user'))['uuid'];
        }
        if ($args->has('name')) {
            $where[] = 'a.name = :name';
            $params['name'] = $args->get('name');
        }
        $stmt = Database::getPdoConnection()->prepare(
            'SELECT a.created_at, u.username, a.name, a.context, a.ip_address FROM featherpanel_activity a'
            . ' LEFT JOIN featherpanel_users u ON u.uuid = a.user_uuid'
            . ($where === [] ? '' : ' WHERE ' . implode(' AND ', $where))
            . ' ORDER BY a.id DESC LIMIT ' . $args->int('limit', 25, 1, 1000)
        );
        $stmt->execute($params);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        if ($args->has('json')) {
            Output::json($rows);
        } elseif ($rows === []) {
            Output::line('No activity found.');
        } else {
            Output::table(['when', 'user', 'event', 'details', 'ip'], array_map(array_values(...), $rows));
        }
    }
}
