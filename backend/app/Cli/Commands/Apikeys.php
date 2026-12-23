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
use App\Chat\User;
use App\Chat\ApiClient;
use App\Cli\CommandBuilder;
use App\Cli\Support\Output;
use App\Cli\Support\Prompt;
use App\Cli\Support\Arguments;
use App\Cli\Support\Subcommands;
use App\Cli\Services\UserManager;
use App\Cli\Support\CliException;

class Apikeys extends App implements CommandBuilder
{
    public static function execute(array $args): void
    {
        Subcommands::run(null, $args, self::getSubCommands(), [
            'list' => self::list(...),
            'revoke' => self::revoke(...),
        ], ['search', 'user', 'page', 'limit'], ['json', 'yes']);
    }

    public static function getDescription(): string
    {
        return 'Review and revoke API keys';
    }

    public static function getSubCommands(): array
    {
        return [
            'list' => 'List API keys, never the keys themselves [--user=user] [--search=text] [--page=1] [--limit=25] [--json]',
            'revoke' => 'Delete an API key: apikeys revoke <id> [--yes]',
        ];
    }

    private static function list(Arguments $args): void
    {
        $userUuid = $args->has('user') ? (string) UserManager::find((string) $args->get('user'))['uuid'] : null;
        $rows = array_map(static fn (array $key): array => [
            'id' => (int) $key['id'],
            'name' => $key['name'],
            'user' => User::getUserByUuid((string) $key['user_uuid'])['username'] ?? null,
            'last_used_at' => $key['last_used_at'] ?? null,
            'last_used_ip' => $key['last_used_ip'] ?? null,
            'expires_at' => $key['expires_at'] ?? null,
            'created_at' => $key['created_at'],
        ], ApiClient::searchApiClients(
            page: $args->int('page', 1, 1, 1000000),
            limit: $args->int('limit', 25, 1, 500),
            search: $args->get('search') ?? '',
            userUuid: $userUuid
        ));
        if ($args->has('json')) {
            Output::json($rows);
        } elseif ($rows === []) {
            Output::line('No API keys found.');
        } else {
            Output::table(array_keys($rows[0]), array_map(array_values(...), $rows));
        }
    }

    private static function revoke(Arguments $args): void
    {
        $id = $args->requirePositional(0, 'id');
        $key = ctype_digit($id) ? ApiClient::getApiClientById((int) $id) : null;
        if ($key === null) {
            throw new CliException("No API key with id \"$id\"");
        }
        Prompt::confirm("Delete the API key {$key['name']}? Anything using it stops working.", $args->has('yes'));
        if (!ApiClient::deleteApiClient((int) $id)) {
            throw new CliException('Failed to delete the API key');
        }
        Output::success("Deleted API key {$key['name']}");
    }
}
