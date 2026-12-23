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
use App\Cli\Services\ServerManager;

class Servers extends App implements CommandBuilder
{
    public static function execute(array $args): void
    {
        $power = static fn (string $action): \Closure => static function (Arguments $args) use ($action): void {
            $server = self::server($args);
            if ($action === 'kill') {
                Prompt::confirm("Kill {$server['name']}? Unsaved data is lost.", $args->has('yes'));
            }
            ServerManager::power($server, $action);
            Output::success("Sent $action to {$server['name']}");
        };

        Subcommands::run('servers', $args, self::getSubCommands(), [
            'list' => self::list(...),
            'show' => self::show(...),
            'status' => self::status(...),
            'suspend' => self::suspend(...),
            'unsuspend' => self::unsuspend(...),
            'start' => $power('start'),
            'stop' => $power('stop'),
            'restart' => $power('restart'),
            'kill' => $power('kill'),
            'command' => self::command(...),
            'logs' => self::logs(...),
            'reinstall' => self::reinstall(...),
        ], ['search', 'owner', 'node', 'page', 'limit', 'reason', 'lines'], ['json', 'yes']);
    }

    public static function getDescription(): string
    {
        return 'Manage game servers: full-screen UI, or subcommands for scripts';
    }

    public static function getSubCommands(): array
    {
        return [
            'list' => 'List servers [--search=text] [--owner=user] [--node=node] [--page=1] [--limit=25] [--json]',
            'show' => 'Show one server: servers show <server> [--json]',
            'status' => 'Live state and usage from the node: servers status <server> [--json]',
            'suspend' => 'Suspend and stop a server: servers suspend <server> --reason=text',
            'unsuspend' => 'Unsuspend a server: servers unsuspend <server>',
            'start' => 'Start a server: servers start <server>',
            'stop' => 'Stop a server: servers stop <server>',
            'restart' => 'Restart a server: servers restart <server>',
            'kill' => 'Force stop a server: servers kill <server> [--yes]',
            'command' => 'Send a console command: servers command <server> <command>',
            'logs' => 'Show the latest console lines: servers logs <server> [--lines=50, up to 100]',
            'reinstall' => 'Run the install script again, files are kept unless the script replaces them: servers reinstall <server> [--yes]',
        ];
    }

    private static function list(Arguments $args): void
    {
        $page = $args->int('page', 1, 1, 1000000);
        $limit = $args->int('limit', 25, 1, 500);
        $ownerId = $args->has('owner') ? (int) UserManager::find((string) $args->get('owner'))['id'] : null;
        $nodeId = $args->has('node') ? NodeFleet::findId('game', (string) $args->get('node')) : null;
        ['rows' => $rows, 'total' => $total] = ServerManager::search($page, $limit, $args->get('search') ?? '', $ownerId, $nodeId);

        if ($args->has('json')) {
            Output::json($rows);

            return;
        }
        if ($rows === []) {
            Output::line('No servers found.');

            return;
        }
        Output::table(['id', 'short', 'name', 'owner', 'node', 'status'], array_map(static fn (array $server): array => [
            $server['id'], $server['uuid_short'], $server['name'], $server['owner'], $server['node'],
            $server['suspended'] ? 'suspended' : $server['status'],
        ], $rows));
        if ($page * $limit < $total) {
            Output::line("$total servers in total, more with --page=" . ($page + 1));
        }
    }

    private static function show(Arguments $args): void
    {
        $server = ServerManager::details(self::server($args));
        $args->has('json') ? Output::json($server) : Output::details($server);
    }

    private static function suspend(Arguments $args): void
    {
        $server = self::server($args);
        ServerManager::suspend($server, $args->get('reason') ?? ($args->rest(1) ?: Prompt::ask('Reason', '--reason')));
        Output::success("Suspended {$server['name']}");
    }

    private static function unsuspend(Arguments $args): void
    {
        $server = self::server($args);
        ServerManager::unsuspend($server);
        Output::success("Unsuspended {$server['name']}");
    }

    private static function status(Arguments $args): void
    {
        $status = ServerManager::status(self::server($args));
        $args->has('json') ? Output::json($status) : Output::details($status);
    }

    private static function command(Arguments $args): void
    {
        $server = self::server($args);
        ServerManager::sendCommand($server, $args->rest(1));
        Output::success("Sent to {$server['name']}");
    }

    private static function logs(Arguments $args): void
    {
        Output::log(ServerManager::logs(self::server($args), $args->int('lines', 50, 1, 100)));
    }

    private static function reinstall(Arguments $args): void
    {
        $server = self::server($args);
        Prompt::confirm("Reinstall {$server['name']}? It is stopped and the install script may overwrite files.", $args->has('yes'));
        ServerManager::reinstall($server);
        Output::success("Reinstalling {$server['name']}");
    }

    /** @return array<string, mixed> */
    private static function server(Arguments $args): array
    {
        return ServerManager::find($args->requirePositional(0, 'server'));
    }
}
