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
use App\Cli\CommandBuilder;
use App\Cli\Support\Output;
use App\Cli\Support\Prompt;
use App\Cli\Support\Arguments;
use App\Cli\Services\NodeFleet;
use App\Cli\Support\Subcommands;
use App\Cli\Services\UserManager;
use App\Cli\Services\WebspaceManager;

class Webspaces extends App implements CommandBuilder
{
    private const COLUMNS = ['id', 'uuid_short', 'name', 'owner', 'node', 'status', 'state'];

    public static function execute(array $args): void
    {
        $power = static fn (string $action): \Closure => static function (Arguments $args) use ($action): void {
            $item = self::find($args);
            if ($action === 'kill') {
                Prompt::confirm("Kill {$item['name']}? Unsaved data is lost.", $args->has('yes'));
            }
            WebspaceManager::power($item, $action);
            Output::success("Sent $action to {$item['name']}");
        };

        Subcommands::run('webspaces', $args, self::getSubCommands(), [
            'list' => self::list(...),
            'show' => self::show(...),
            'start' => $power('start'),
            'stop' => $power('stop'),
            'restart' => $power('restart'),
            'kill' => $power('kill'),
            'suspend' => self::suspend(...),
            'unsuspend' => self::unsuspend(...),
            'logs' => self::logs(...),
        ], ['search', 'owner', 'node', 'page', 'limit', 'lines'], ['json', 'yes', 'install']);
    }

    public static function getDescription(): string
    {
        return 'Manage webspaces: full-screen UI, or subcommands for scripts';
    }

    public static function getSubCommands(): array
    {
        return [
            'list' => 'List webspaces [--search=text] [--owner=user] [--node=node] [--page=1] [--limit=25] [--json]',
            'show' => 'Show one webspace: webspaces show <webspace> [--json]. Use an id, uuid or short uuid',
            'start' => 'Start a webspace: webspaces start <webspace>',
            'stop' => 'Stop a webspace: webspaces stop <webspace>',
            'restart' => 'Restart a webspace: webspaces restart <webspace>',
            'kill' => 'Kill a webspace: webspaces kill <webspace> [--yes]',
            'suspend' => 'Stop and block a webspace: webspaces suspend <webspace> [--yes]',
            'unsuspend' => 'Lift a suspension: webspaces unsuspend <webspace>',
            'logs' => 'Read the log of a webspace: webspaces logs <webspace> [--lines=100] [--install for the install log]',
        ];
    }

    private static function list(Arguments $args): void
    {
        $page = $args->int('page', 1, 1, 1000000);
        $limit = $args->int('limit', 25, 1, 200);
        $nodeId = $args->has('node') ? NodeFleet::findId('web', (string) $args->get('node')) : null;
        $ownerId = $args->has('owner') ? (int) UserManager::find((string) $args->get('owner'))['id'] : null;
        ['rows' => $rows, 'total' => $total] = WebspaceManager::search($page, $limit, $args->get('search') ?? '', $ownerId, $nodeId);
        if ($args->has('json')) {
            Output::json($rows);

            return;
        }
        if ($rows === []) {
            Output::line('No webspaces found.');

            return;
        }
        Output::table(self::COLUMNS, array_map(
            static fn (array $row): array => array_map(static fn (string $column): mixed => $row[$column], self::COLUMNS),
            $rows
        ));
        if ($page * $limit < $total) {
            Output::line("$total webspaces in total, more with --page=" . ($page + 1));
        }
    }

    private static function show(Arguments $args): void
    {
        $item = WebspaceManager::describe(self::find($args));
        $args->has('json') ? Output::json($item) : Output::details($item);
    }

    private static function suspend(Arguments $args): void
    {
        $item = self::find($args);
        Prompt::confirm("Suspend {$item['name']}? Its sites go offline.", $args->has('yes'));
        WebspaceManager::suspend($item);
        Output::success("Suspended {$item['name']}");
    }

    private static function unsuspend(Arguments $args): void
    {
        $item = self::find($args);
        WebspaceManager::unsuspend($item);
        Output::success("Unsuspended {$item['name']}");
    }

    private static function logs(Arguments $args): void
    {
        Output::log(WebspaceManager::logs(self::find($args), $args->int('lines', 100, 1, 1000), $args->has('install')));
    }

    /** @return array<string, mixed> */
    private static function find(Arguments $args): array
    {
        return WebspaceManager::find($args->requirePositional(0, 'webspace'));
    }
}
