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
use App\Chat\Node;
use App\Chat\VmNode;
use App\Chat\WebNode;
use App\Chat\Location;
use App\Cli\CommandBuilder;
use App\Cli\Support\Output;
use App\Cli\Support\Prompt;
use App\Cli\Services\Events;
use App\Cli\Support\Arguments;
use App\Cli\Support\Subcommands;
use App\Cli\Support\CliException;
use App\Plugins\Events\Events\LocationsEvent;

class Locations extends App implements CommandBuilder
{
    public static function execute(array $args): void
    {
        Subcommands::run(null, $args, self::getSubCommands(), [
            'list' => self::list(...),
            'create' => self::create(...),
            'delete' => self::delete(...),
        ], ['search', 'type', 'description', 'flag'], ['json', 'yes']);
    }

    public static function getDescription(): string
    {
        return 'Manage node locations';
    }

    public static function getSubCommands(): array
    {
        return [
            'list' => 'List locations [--search=text] [--type=game|vps|web] [--json]',
            'create' => 'Create a location: locations create <name> [--type=game|vps] [--description=text] [--flag=de]',
            'delete' => 'Delete a location without nodes: locations delete <id> [--yes]',
        ];
    }

    private static function list(Arguments $args): void
    {
        $type = $args->get('type');
        if ($type !== null && !Location::isValidType($type)) {
            throw new CliException('--type must be game, vps or web');
        }
        $rows = Location::getAll($args->get('search'), 1000, 0, $type);
        if ($args->has('json')) {
            Output::json($rows);

            return;
        }
        if ($rows === []) {
            Output::line('No locations found.');

            return;
        }
        Output::table(['id', 'name', 'type', 'description'], array_map(
            static fn (array $row): array => [$row['id'], $row['name'], $row['type'], $row['description']],
            $rows
        ));
    }

    private static function create(Arguments $args): void
    {
        $name = trim($args->rest(0));
        if (mb_strlen($name) < 2 || mb_strlen($name) > 255) {
            throw new CliException('The name must be 2 to 255 characters');
        }
        $type = $args->get('type') ?? 'game';
        if (!in_array($type, ['game', 'vps'], true)) {
            throw new CliException('--type must be game or vps (web locations need the alpha notice accepted in the admin area)');
        }
        $flag = $args->get('flag');
        if ($flag !== null && preg_match('/^[A-Za-z0-9_-]{1,16}$/D', $flag) !== 1) {
            throw new CliException('--flag must be a country code such as de');
        }
        $id = Location::create([
            'name' => $name,
            'type' => $type,
            'description' => $args->get('description'),
            'flag_code' => $flag === null ? null : strtolower($flag),
        ]);
        if (!$id) {
            throw new CliException('Failed to create the location');
        }
        Events::emit(LocationsEvent::onLocationCreated(), ['location' => Location::getById($id), 'created_by' => null]);
        Output::success("Created location $name (id $id)");
    }

    private static function delete(Arguments $args): void
    {
        $id = $args->requirePositional(0, 'id');
        $location = ctype_digit($id) ? Location::getById((int) $id) : null;
        if ($location === null) {
            throw new CliException("No location with id \"$id\"");
        }
        $id = (int) $id;
        if (Node::getNodesByLocationId($id) !== [] || VmNode::getByLocationId($id) !== [] || WebNode::getByLocationId($id) !== []) {
            throw new CliException('Nodes are still assigned to this location. Move or delete them first');
        }
        Prompt::confirm("Delete the location {$location['name']}?", $args->has('yes'));
        if (!Location::delete($id)) {
            throw new CliException('Failed to delete the location');
        }
        Events::emit(LocationsEvent::onLocationDeleted(), ['location' => $location, 'deleted_by' => null]);
        Output::success("Deleted location {$location['name']}");
    }
}
