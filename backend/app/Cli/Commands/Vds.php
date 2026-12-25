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
use App\Cli\Services\VdsManager;
use App\Cli\Support\Subcommands;

class Vds extends App implements CommandBuilder
{
    private const COLUMNS = ['id', 'hostname', 'owner', 'node', 'type', 'status', 'suspended', 'ip_address'];

    public static function execute(array $args): void
    {
        $power = static fn (string $action): \Closure => static function (Arguments $args) use ($action): void {
            $item = self::find($args);
            VdsManager::power($item, $action);
            Output::success("Sent $action to {$item['hostname']}");
        };

        Subcommands::run('vds', $args, self::getSubCommands(), [
            'list' => self::list(...),
            'show' => self::show(...),
            'start' => $power('start'),
            'stop' => $power('stop'),
            'reboot' => $power('reboot'),
            'suspend' => self::suspend(...),
            'unsuspend' => self::unsuspend(...),
            'status' => self::status(...),
        ], ['search', 'node', 'page', 'limit', 'reason'], ['json']);
    }

    public static function getDescription(): string
    {
        return 'Manage VDS: full-screen UI, or subcommands for scripts';
    }

    public static function getSubCommands(): array
    {
        return [
            'list' => 'List VDS [--search=text] [--node=node] [--page=1] [--limit=25] [--json]',
            'show' => 'Show one VDS: vds show <vds> [--json]. Use an id or hostname',
            'start' => 'Start a VDS: vds start <vds>',
            'stop' => 'Stop a VDS: vds stop <vds>',
            'reboot' => 'Reboot a VDS: vds reboot <vds>',
            'suspend' => 'Stop and block a VDS: vds suspend <vds> [--reason=text]',
            'unsuspend' => 'Lift a suspension: vds unsuspend <vds>',
            'status' => 'Live state and usage from Proxmox: vds status <vds> [--json]',
        ];
    }

    private static function list(Arguments $args): void
    {
        $page = $args->int('page', 1, 1, 1000000);
        $limit = $args->int('limit', 25, 1, 200);
        $nodeId = $args->has('node') ? NodeFleet::findId('vds', (string) $args->get('node')) : null;
        ['rows' => $rows, 'total' => $total] = VdsManager::search($page, $limit, $args->get('search') ?? '', $nodeId);
        if ($args->has('json')) {
            Output::json($rows);

            return;
        }
        if ($rows === []) {
            Output::line('No VDS found.');

            return;
        }
        Output::table(self::COLUMNS, array_map(
            static fn (array $row): array => array_map(static fn (string $column): mixed => $row[$column], self::COLUMNS),
            $rows
        ));
        if ($page * $limit < $total) {
            Output::line("$total VDS in total, more with --page=" . ($page + 1));
        }
    }

    private static function show(Arguments $args): void
    {
        $item = VdsManager::describe(self::find($args));
        $args->has('json') ? Output::json($item) : Output::details($item);
    }

    private static function suspend(Arguments $args): void
    {
        $item = self::find($args);
        VdsManager::suspend($item, $args->get('reason') ?? Prompt::ask('Reason', '--reason'));
        Output::success("Suspended {$item['hostname']}");
    }

    private static function unsuspend(Arguments $args): void
    {
        $item = self::find($args);
        VdsManager::unsuspend($item);
        Output::success("Unsuspended {$item['hostname']}");
    }

    private static function status(Arguments $args): void
    {
        $status = VdsManager::status(self::find($args));
        $args->has('json') ? Output::json($status) : Output::details($status);
    }

    /** @return array<string, mixed> */
    private static function find(Arguments $args): array
    {
        return VdsManager::find($args->requirePositional(0, 'vds'));
    }
}
