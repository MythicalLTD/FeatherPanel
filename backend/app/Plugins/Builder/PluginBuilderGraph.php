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

namespace App\Plugins\Builder;

use App\Plugins\PluginGraphRuntime;
use Symfony\Component\HttpFoundation\Request;

/**
 * Normalises, validates and compiles Plugin Builder logic graphs.
 */
class PluginBuilderGraph
{
    public const ID_REGEX = '/^[A-Za-z][A-Za-z0-9_-]{0,47}$/';

    /**
     * @return list<array{id: string, name: string, group: string, description: string, exec_in: bool, exec_out: list<string>, data_in: list<string>, data_out: list<string>, fields: list<string>}>
     */
    public static function catalog(): array
    {
        return [
            ['id' => 'route_request', 'name' => 'Route request', 'group' => 'events', 'description' => 'Starts when this route is called.', 'exec_in' => false, 'exec_out' => ['exec'], 'data_in' => [], 'data_out' => ['request', 'method', 'path', 'query', 'body', 'user', 'server'], 'fields' => []],
            ['id' => 'panel_event', 'name' => 'Listen to panel event', 'group' => 'events', 'description' => 'Starts when a FeatherPanel event fires. Pick which event on the node.', 'exec_in' => false, 'exec_out' => ['exec'], 'data_in' => [], 'data_out' => ['event', 'payload'], 'fields' => ['event']],
            ['id' => 'cron_tick', 'name' => 'Cron tick', 'group' => 'events', 'description' => 'Starts when the cron job runs.', 'exec_in' => false, 'exec_out' => ['exec'], 'data_in' => [], 'data_out' => ['now'], 'fields' => []],
            ['id' => 'cli_start', 'name' => 'CLI command start', 'group' => 'events', 'description' => 'Starts when php fuse runs this plugin command. Args come from the terminal.', 'exec_in' => false, 'exec_out' => ['exec'], 'data_in' => [], 'data_out' => ['args'], 'fields' => []],
            ['id' => 'button_click', 'name' => 'Button click', 'group' => 'events', 'description' => 'Starts when a plugin button runs this graph.', 'exec_in' => false, 'exec_out' => ['exec'], 'data_in' => [], 'data_out' => ['payload'], 'fields' => []],
            ['id' => 'server_event', 'name' => 'Server event', 'group' => 'events', 'description' => 'Starts on a server event.', 'exec_in' => false, 'exec_out' => ['exec'], 'data_in' => [], 'data_out' => ['event', 'payload', 'server'], 'fields' => []],
            ['id' => 'branch', 'name' => 'Branch', 'group' => 'flow', 'description' => 'If / else based on a condition.', 'exec_in' => true, 'exec_out' => ['true', 'false'], 'data_in' => ['condition'], 'data_out' => ['value'], 'fields' => []],
            ['id' => 'switch', 'name' => 'Switch', 'group' => 'flow', 'description' => 'Pick a path from a value.', 'exec_in' => true, 'exec_out' => ['default'], 'data_in' => ['value'], 'data_out' => ['value'], 'fields' => ['cases']],
            ['id' => 'sequence', 'name' => 'Sequence', 'group' => 'flow', 'description' => 'Run several paths one after another.', 'exec_in' => true, 'exec_out' => ['then1', 'then2'], 'data_in' => [], 'data_out' => [], 'fields' => ['count']],
            ['id' => 'for_each', 'name' => 'For each', 'group' => 'flow', 'description' => 'Repeat a path for every item.', 'exec_in' => true, 'exec_out' => ['body', 'done'], 'data_in' => ['items'], 'data_out' => ['item', 'index', 'count'], 'fields' => []],
            ['id' => 'try_catch', 'name' => 'Try / catch', 'group' => 'flow', 'description' => 'Catch a failure and keep going.', 'exec_in' => true, 'exec_out' => ['try', 'catch', 'exec'], 'data_in' => [], 'data_out' => ['error'], 'fields' => []],
            ['id' => 'retry', 'name' => 'Retry', 'group' => 'flow', 'description' => 'Retry a path a few times.', 'exec_in' => true, 'exec_out' => ['body', 'exec'], 'data_in' => [], 'data_out' => [], 'fields' => ['attempts']],
            ['id' => 'literal', 'name' => 'Literal', 'group' => 'data', 'description' => 'A fixed value.', 'exec_in' => false, 'exec_out' => [], 'data_in' => [], 'data_out' => ['value'], 'fields' => ['kind', 'value']],
            ['id' => 'var_get', 'name' => 'Get variable', 'group' => 'data', 'description' => 'Read a named variable.', 'exec_in' => false, 'exec_out' => [], 'data_in' => [], 'data_out' => ['value'], 'fields' => ['name']],
            ['id' => 'var_set', 'name' => 'Set variable', 'group' => 'data', 'description' => 'Store a named variable.', 'exec_in' => true, 'exec_out' => ['exec'], 'data_in' => ['value'], 'data_out' => ['value'], 'fields' => ['name']],
            ['id' => 'compare', 'name' => 'Compare', 'group' => 'data', 'description' => 'Compare two values.', 'exec_in' => false, 'exec_out' => [], 'data_in' => ['a', 'b'], 'data_out' => ['value'], 'fields' => ['op']],
            ['id' => 'math', 'name' => 'Math', 'group' => 'data', 'description' => 'Add, subtract, multiply or divide.', 'exec_in' => false, 'exec_out' => [], 'data_in' => ['a', 'b'], 'data_out' => ['value'], 'fields' => ['op']],
            ['id' => 'string_op', 'name' => 'String', 'group' => 'data', 'description' => 'Join or change text.', 'exec_in' => false, 'exec_out' => [], 'data_in' => ['a', 'b'], 'data_out' => ['value'], 'fields' => ['op']],
            ['id' => 'array_op', 'name' => 'Array', 'group' => 'data', 'description' => 'List helpers.', 'exec_in' => false, 'exec_out' => [], 'data_in' => ['items', 'value'], 'data_out' => ['value'], 'fields' => ['op']],
            ['id' => 'object_op', 'name' => 'Object', 'group' => 'data', 'description' => 'Read or write an object field.', 'exec_in' => false, 'exec_out' => [], 'data_in' => ['object', 'key', 'value'], 'data_out' => ['value'], 'fields' => ['op']],
            ['id' => 'log', 'name' => 'Log', 'group' => 'actions', 'description' => 'Write a panel log line.', 'exec_in' => true, 'exec_out' => ['exec'], 'data_in' => ['message'], 'data_out' => ['value'], 'fields' => ['message']],
            ['id' => 'cli_message', 'name' => 'CLI message', 'group' => 'actions', 'description' => 'Print a colored line to the fuse terminal (not the game server console).', 'exec_in' => true, 'exec_out' => ['exec'], 'data_in' => ['text'], 'data_out' => ['value'], 'fields' => ['text', 'color']],
            ['id' => 'cli_table', 'name' => 'CLI table', 'group' => 'actions', 'description' => 'Print rows as an aligned fuse terminal table. Columns is a comma-separated list of keys.', 'exec_in' => true, 'exec_out' => ['exec'], 'data_in' => ['rows'], 'data_out' => ['value'], 'fields' => ['title', 'columns']],
            ['id' => 'settings_read', 'name' => 'Read setting', 'group' => 'actions', 'description' => 'Read a plugin setting.', 'exec_in' => false, 'exec_out' => [], 'data_in' => ['key'], 'data_out' => ['value'], 'fields' => ['key']],
            ['id' => 'settings_write', 'name' => 'Write setting', 'group' => 'actions', 'description' => 'Update a plugin setting.', 'exec_in' => true, 'exec_out' => ['exec'], 'data_in' => ['key', 'value'], 'data_out' => ['value'], 'fields' => ['key']],
            ['id' => 'db_list', 'name' => 'List rows', 'group' => 'actions', 'description' => 'Read rows from a plugin table.', 'exec_in' => false, 'exec_out' => [], 'data_in' => ['limit'], 'data_out' => ['value'], 'fields' => ['table', 'limit']],
            ['id' => 'db_insert', 'name' => 'Insert row', 'group' => 'actions', 'description' => 'Insert a row into a plugin table.', 'exec_in' => true, 'exec_out' => ['exec'], 'data_in' => ['row'], 'data_out' => ['value'], 'fields' => ['table']],
            ['id' => 'http_request', 'name' => 'HTTP request', 'group' => 'actions', 'description' => 'Call an http or https URL. Optional auth_setting reads a plugin secret for Authorization.', 'exec_in' => true, 'exec_out' => ['exec'], 'data_in' => ['url', 'body', 'headers'], 'data_out' => ['value'], 'fields' => ['method', 'url', 'auth_setting']],
            ['id' => 'console', 'name' => 'Server console (Wings)', 'group' => 'actions', 'description' => 'Send a command to the game server console via Wings — not the php fuse terminal.', 'exec_in' => true, 'exec_out' => ['exec'], 'data_in' => ['command'], 'data_out' => ['value'], 'fields' => ['command']],
            ['id' => 'file_list', 'name' => 'List server files', 'group' => 'actions', 'description' => 'List files in a server directory via Wings.', 'exec_in' => true, 'exec_out' => ['exec'], 'data_in' => ['path'], 'data_out' => ['value'], 'fields' => ['path']],
            ['id' => 'file_pull', 'name' => 'Pull file to server', 'group' => 'actions', 'description' => 'Download a remote URL into a server folder (great for .jar installs).', 'exec_in' => true, 'exec_out' => ['exec'], 'data_in' => ['url', 'root', 'file_name'], 'data_out' => ['value'], 'fields' => ['root', 'file_name']],
            ['id' => 'file_write', 'name' => 'Write server file', 'group' => 'actions', 'description' => 'Write text content to a file on the server.', 'exec_in' => true, 'exec_out' => ['exec'], 'data_in' => ['path', 'content'], 'data_out' => ['value'], 'fields' => ['path']],
            ['id' => 'file_delete', 'name' => 'Delete server files', 'group' => 'actions', 'description' => 'Delete one or more files under a server directory.', 'exec_in' => true, 'exec_out' => ['exec'], 'data_in' => ['root', 'files'], 'data_out' => ['value'], 'fields' => ['root']],
            ['id' => 'file_read', 'name' => 'Read server file', 'group' => 'actions', 'description' => 'Read a text file from the server.', 'exec_in' => true, 'exec_out' => ['exec'], 'data_in' => ['path'], 'data_out' => ['value'], 'fields' => ['path']],
            ['id' => 'file_mkdir', 'name' => 'Create directory', 'group' => 'actions', 'description' => 'Create a directory on the server.', 'exec_in' => true, 'exec_out' => ['exec'], 'data_in' => ['path', 'name'], 'data_out' => ['value'], 'fields' => ['path', 'name']],
            ['id' => 'file_rename', 'name' => 'Rename server file', 'group' => 'actions', 'description' => 'Rename a file or folder under a root path.', 'exec_in' => true, 'exec_out' => ['exec'], 'data_in' => ['root', 'from', 'to'], 'data_out' => ['value'], 'fields' => ['root']],
            ['id' => 'file_copy', 'name' => 'Copy server file', 'group' => 'actions', 'description' => 'Copy a file into a destination directory.', 'exec_in' => true, 'exec_out' => ['exec'], 'data_in' => ['source', 'destination', 'name'], 'data_out' => ['value'], 'fields' => []],
            ['id' => 'file_compress', 'name' => 'Compress files', 'group' => 'actions', 'description' => 'Compress files under a root into an archive.', 'exec_in' => true, 'exec_out' => ['exec'], 'data_in' => ['root', 'files', 'name'], 'data_out' => ['value'], 'fields' => ['root', 'extension']],
            ['id' => 'file_decompress', 'name' => 'Decompress archive', 'group' => 'actions', 'description' => 'Extract an archive on the server.', 'exec_in' => true, 'exec_out' => ['exec'], 'data_in' => ['root', 'file'], 'data_out' => ['value'], 'fields' => ['root']],
            ['id' => 'file_search', 'name' => 'Search server files', 'group' => 'actions', 'description' => 'Search files on the server by name.', 'exec_in' => true, 'exec_out' => ['exec'], 'data_in' => ['query', 'directory'], 'data_out' => ['value'], 'fields' => ['directory']],
            ['id' => 'server_power', 'name' => 'Server power', 'group' => 'actions', 'description' => 'Start, stop, restart or kill the server.', 'exec_in' => true, 'exec_out' => ['exec'], 'data_in' => ['action'], 'data_out' => ['value'], 'fields' => ['action']],
            ['id' => 'backup_create', 'name' => 'Create backup', 'group' => 'actions', 'description' => 'Create a Wings backup for the server.', 'exec_in' => true, 'exec_out' => ['exec'], 'data_in' => ['name'], 'data_out' => ['value'], 'fields' => ['name']],
            ['id' => 'backup_restore', 'name' => 'Restore backup', 'group' => 'actions', 'description' => 'Restore a backup by UUID.', 'exec_in' => true, 'exec_out' => ['exec'], 'data_in' => ['backup_uuid'], 'data_out' => ['value'], 'fields' => []],
            ['id' => 'backup_delete', 'name' => 'Delete backup', 'group' => 'actions', 'description' => 'Delete a backup by UUID.', 'exec_in' => true, 'exec_out' => ['exec'], 'data_in' => ['backup_uuid'], 'data_out' => ['value'], 'fields' => []],
            ['id' => 'schedule_list', 'name' => 'List schedules', 'group' => 'actions', 'description' => 'List panel schedules for the server.', 'exec_in' => true, 'exec_out' => ['exec'], 'data_in' => [], 'data_out' => ['value'], 'fields' => []],
            ['id' => 'schedule_create', 'name' => 'Create schedule', 'group' => 'actions', 'description' => 'Create a simple cron schedule on the server.', 'exec_in' => true, 'exec_out' => ['exec'], 'data_in' => ['name', 'cron'], 'data_out' => ['value'], 'fields' => ['name', 'cron']],
            ['id' => 'schedule_delete', 'name' => 'Delete schedule', 'group' => 'actions', 'description' => 'Delete a schedule by id.', 'exec_in' => true, 'exec_out' => ['exec'], 'data_in' => ['schedule_id'], 'data_out' => ['value'], 'fields' => []],
            ['id' => 'server_db_list', 'name' => 'List server databases', 'group' => 'actions', 'description' => 'List databases attached to the server.', 'exec_in' => true, 'exec_out' => ['exec'], 'data_in' => [], 'data_out' => ['value'], 'fields' => []],
            ['id' => 'server_db_create', 'name' => 'Create server database', 'group' => 'actions', 'description' => 'Create a database on the server (name required).', 'exec_in' => true, 'exec_out' => ['exec'], 'data_in' => ['name'], 'data_out' => ['value'], 'fields' => ['name']],
            ['id' => 'server_db_delete', 'name' => 'Delete server database', 'group' => 'actions', 'description' => 'Delete a server database by id.', 'exec_in' => true, 'exec_out' => ['exec'], 'data_in' => ['database_id'], 'data_out' => ['value'], 'fields' => []],
            ['id' => 'firewall_list', 'name' => 'List firewall rules', 'group' => 'actions', 'description' => 'List Wings firewall rules for the server.', 'exec_in' => true, 'exec_out' => ['exec'], 'data_in' => [], 'data_out' => ['value'], 'fields' => []],
            ['id' => 'firewall_create', 'name' => 'Create firewall rule', 'group' => 'actions', 'description' => 'Create a Wings firewall rule from a rule object.', 'exec_in' => true, 'exec_out' => ['exec'], 'data_in' => ['rule'], 'data_out' => ['value'], 'fields' => []],
            ['id' => 'firewall_delete', 'name' => 'Delete firewall rule', 'group' => 'actions', 'description' => 'Delete a Wings firewall rule by id.', 'exec_in' => true, 'exec_out' => ['exec'], 'data_in' => ['rule_id'], 'data_out' => ['value'], 'fields' => []],
            ['id' => 'proxy_create', 'name' => 'Create proxy', 'group' => 'actions', 'description' => 'Create a reverse proxy entry on the server.', 'exec_in' => true, 'exec_out' => ['exec'], 'data_in' => ['config'], 'data_out' => ['value'], 'fields' => []],
            ['id' => 'proxy_delete', 'name' => 'Delete proxy', 'group' => 'actions', 'description' => 'Delete a proxy by domain and port.', 'exec_in' => true, 'exec_out' => ['exec'], 'data_in' => ['domain', 'port'], 'data_out' => ['value'], 'fields' => []],
            ['id' => 'db_get', 'name' => 'Get row', 'group' => 'actions', 'description' => 'Read one plugin table row by id.', 'exec_in' => false, 'exec_out' => [], 'data_in' => ['id'], 'data_out' => ['value'], 'fields' => ['table']],
            ['id' => 'db_update', 'name' => 'Update row', 'group' => 'actions', 'description' => 'Update a plugin table row by id.', 'exec_in' => true, 'exec_out' => ['exec'], 'data_in' => ['id', 'row'], 'data_out' => ['value'], 'fields' => ['table']],
            ['id' => 'db_delete', 'name' => 'Delete row', 'group' => 'actions', 'description' => 'Delete a plugin table row by id.', 'exec_in' => true, 'exec_out' => ['exec'], 'data_in' => ['id'], 'data_out' => ['value'], 'fields' => ['table']],
            ['id' => 'db_query', 'name' => 'Query rows', 'group' => 'actions', 'description' => 'List plugin table rows with an optional column equals filter.', 'exec_in' => false, 'exec_out' => [], 'data_in' => ['column', 'equals', 'limit'], 'data_out' => ['value'], 'fields' => ['table', 'column', 'limit']],
            ['id' => 'modrinth_search', 'name' => 'Modrinth search', 'group' => 'actions', 'description' => 'Search Modrinth with optional loader, game version and pagination.', 'exec_in' => true, 'exec_out' => ['exec'], 'data_in' => ['query', 'page', 'page_size', 'loader', 'game_version'], 'data_out' => ['value'], 'fields' => ['query', 'page_size']],
            ['id' => 'modrinth_versions', 'name' => 'Modrinth versions', 'group' => 'actions', 'description' => 'List Modrinth versions for a project id.', 'exec_in' => true, 'exec_out' => ['exec'], 'data_in' => ['project_id', 'loader', 'game_version'], 'data_out' => ['value'], 'fields' => ['project_id', 'loader', 'game_version']],
            ['id' => 'modrinth_install', 'name' => 'Modrinth install', 'group' => 'actions', 'description' => 'Install the primary jar from a Modrinth version into a server folder.', 'exec_in' => true, 'exec_out' => ['exec'], 'data_in' => ['version_id', 'root'], 'data_out' => ['value'], 'fields' => ['root']],
            ['id' => 'custom_php', 'name' => 'Custom PHP', 'group' => 'actions', 'description' => 'Run a linted PHP snippet. Return a value. Receives $input, $server, $plugin, $ctx.', 'exec_in' => true, 'exec_out' => ['exec'], 'data_in' => ['input'], 'data_out' => ['value'], 'fields' => ['code']],
            ['id' => 'mail', 'name' => 'Send mail', 'group' => 'actions', 'description' => 'Queue a mail message.', 'exec_in' => true, 'exec_out' => ['exec'], 'data_in' => ['to', 'subject', 'body'], 'data_out' => ['value'], 'fields' => []],
            ['id' => 'emit_event', 'name' => 'Emit event', 'group' => 'actions', 'description' => 'Emit a panel event.', 'exec_in' => true, 'exec_out' => ['exec'], 'data_in' => ['event', 'payload'], 'data_out' => ['value'], 'fields' => ['event']],
            ['id' => 'call_graph', 'name' => 'Call graph', 'group' => 'actions', 'description' => 'Run another logic graph and use its result.', 'exec_in' => true, 'exec_out' => ['exec'], 'data_in' => ['input'], 'data_out' => ['value'], 'fields' => ['graph_id']],
            ['id' => 'json_response', 'name' => 'JSON response', 'group' => 'actions', 'description' => 'Finish a route with a JSON body.', 'exec_in' => true, 'exec_out' => [], 'data_in' => ['data', 'message'], 'data_out' => ['value'], 'fields' => ['message', 'status']],
            ['id' => 'return_value', 'name' => 'Return', 'group' => 'actions', 'description' => 'Finish and return a value.', 'exec_in' => true, 'exec_out' => [], 'data_in' => ['value'], 'data_out' => ['value'], 'fields' => []],
            ['id' => 'comment', 'name' => 'Comment', 'group' => 'flow', 'description' => 'A note on the canvas.', 'exec_in' => false, 'exec_out' => [], 'data_in' => [], 'data_out' => [], 'fields' => ['text']],
        ];
    }

    /**
     * @return array<string, true>
     */
    public static function typeIds(): array
    {
        $ids = [];
        foreach (self::catalog() as $item) {
            $ids[$item['id']] = true;
        }

        return $ids;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function normalizeList(mixed $graphs): array
    {
        if (!is_array($graphs)) {
            return [];
        }
        $out = [];
        foreach ($graphs as $graph) {
            if (is_array($graph)) {
                $out[] = self::normalize($graph);
            }
        }

        return array_slice($out, 0, 50);
    }

    /**
     * @param array<string, mixed> $raw
     *
     * @return array<string, mixed>
     */
    public static function normalize(array $raw): array
    {
        $nodes = [];
        foreach (is_array($raw['nodes'] ?? null) ? $raw['nodes'] : [] as $node) {
            if (!is_array($node)) {
                continue;
            }
            $data = is_array($node['data'] ?? null) ? $node['data'] : [];
            $position = is_array($node['position'] ?? null) ? $node['position'] : [];
            $nodes[] = [
                'id' => self::id($node['id'] ?? ''),
                'type' => self::str($node['type'] ?? '', 40),
                'position' => [
                    'x' => (float) ($position['x'] ?? 0),
                    'y' => (float) ($position['y'] ?? 0),
                ],
                'data' => self::normalizeData($data),
            ];
        }
        $edges = [];
        foreach (is_array($raw['edges'] ?? null) ? $raw['edges'] : [] as $i => $edge) {
            if (!is_array($edge)) {
                continue;
            }
            $edges[] = [
                'id' => self::id($edge['id'] ?? ('e' . $i)),
                'source' => self::id($edge['source'] ?? ''),
                'sourceHandle' => self::handle($edge['sourceHandle'] ?? 'value'),
                'target' => self::id($edge['target'] ?? ''),
                'targetHandle' => self::handle($edge['targetHandle'] ?? 'value'),
            ];
        }
        $viewport = is_array($raw['viewport'] ?? null) ? $raw['viewport'] : [];

        return [
            'id' => self::slug($raw['id'] ?? 'graph'),
            'name' => self::str($raw['name'] ?? 'Graph', 80),
            'nodes' => array_slice($nodes, 0, 200),
            'edges' => array_slice($edges, 0, 400),
            'viewport' => [
                'x' => (float) ($viewport['x'] ?? 0),
                'y' => (float) ($viewport['y'] ?? 0),
                'zoom' => max(0.2, min(2.0, (float) ($viewport['zoom'] ?? 1))),
            ],
        ];
    }

    /**
     * @param array<string, mixed> $spec
     *
     * @return list<string>
     */
    public static function validate(array $spec): array
    {
        $errors = [];
        $ids = [];
        $types = self::typeIds();
        foreach ($spec['graphs'] ?? [] as $i => $graph) {
            $label = 'Graph #' . ($i + 1);
            if (!is_array($graph)) {
                continue;
            }
            if (preg_match(PluginBuilderSpec::SLUG_REGEX, (string) ($graph['id'] ?? '')) !== 1 || isset($ids[$graph['id']])) {
                $errors[] = "{$label}: id must be unique lowercase letters, digits and \"_\".";
                continue;
            }
            $ids[$graph['id']] = true;
            $nodeIds = [];
            $hasEntry = false;
            foreach ($graph['nodes'] ?? [] as $node) {
                $nid = (string) ($node['id'] ?? '');
                if ($nid === '' || isset($nodeIds[$nid])) {
                    $errors[] = "{$label}: each node needs a unique id.";
                    continue;
                }
                $nodeIds[$nid] = true;
                $type = (string) ($node['type'] ?? '');
                if (!isset($types[$type])) {
                    $errors[] = "{$label}: unknown node type \"{$type}\".";
                }
                if (in_array($type, PluginGraphRuntime::ENTRY_TYPES, true)) {
                    $hasEntry = true;
                }
            }
            if (!$hasEntry && ($graph['nodes'] ?? []) !== []) {
                $errors[] = "{$label}: add a start node (route, event, cron, CLI or button).";
            }
            foreach ($graph['edges'] ?? [] as $edge) {
                if (!isset($nodeIds[$edge['source'] ?? '']) || !isset($nodeIds[$edge['target'] ?? ''])) {
                    $errors[] = "{$label}: an edge points at a missing node.";
                }
            }
            foreach ($graph['nodes'] ?? [] as $node) {
                if (($node['type'] ?? '') !== 'call_graph') {
                    continue;
                }
                $target = (string) (($node['data']['graph_id'] ?? '') ?: '');
                if ($target === '') {
                    $errors[] = "{$label}: call_graph nodes need a graph_id.";
                } elseif ($target === ($graph['id'] ?? '')) {
                    $errors[] = "{$label}: call_graph cannot target its own graph.";
                }
            }
        }

        $graphIds = $ids;
        foreach ($spec['graphs'] ?? [] as $graph) {
            if (!is_array($graph)) {
                continue;
            }
            $label = 'Graph "' . ($graph['id'] ?? '') . '"';
            foreach ($graph['nodes'] ?? [] as $node) {
                if (($node['type'] ?? '') !== 'call_graph') {
                    continue;
                }
                $target = (string) (($node['data']['graph_id'] ?? '') ?: '');
                if ($target !== '' && !isset($graphIds[$target])) {
                    $errors[] = "{$label}: call_graph targets missing graph \"{$target}\".";
                }
            }
        }
        foreach ($spec['routes'] ?? [] as $i => $route) {
            if (($route['handler'] ?? '') !== 'graph') {
                continue;
            }
            $label = 'Route #' . ($i + 1);
            $gid = (string) ($route['config']['graph_id'] ?? '');
            if ($gid === '' || !isset($graphIds[$gid])) {
                $errors[] = "{$label}: pick a logic graph.";
                continue;
            }
            if (($route['area'] ?? '') === 'public') {
                $errors = array_merge($errors, self::publicGraphErrors($spec, $gid, $label));
            }
        }
        foreach (['events' => 'Event hook', 'crons' => 'Cron job', 'commands' => 'CLI command'] as $key => $title) {
            foreach ($spec[$key] ?? [] as $i => $item) {
                if (($item['action'] ?? '') !== 'graph') {
                    continue;
                }
                $label = $title . ' #' . ($i + 1);
                $gid = (string) ($item['graph_id'] ?? '');
                if ($gid === '' || !isset($graphIds[$gid])) {
                    $errors[] = "{$label}: pick a logic graph.";
                }
            }
        }

        return $errors;
    }

    /**
     * @param array<string, mixed> $spec
     *
     * @return list<string>
     */
    public static function publicGraphErrors(array $spec, string $graphId, string $label): array
    {
        $graph = self::find($spec, $graphId);
        if ($graph === null) {
            return [];
        }
        $errors = [];
        foreach ($graph['nodes'] as $node) {
            $type = (string) ($node['type'] ?? '');
            if (in_array($type, PluginGraphRuntime::PUBLIC_BLOCKED_TYPES, true)) {
                $errors[] = "{$label}: public routes cannot use the {$type} node.";
            }
        }

        return $errors;
    }

    /**
     * @param array<string, mixed> $spec
     *
     * @return array<string, mixed>|null
     */
    public static function find(array $spec, string $id): ?array
    {
        foreach ($spec['graphs'] ?? [] as $graph) {
            if (is_array($graph) && ($graph['id'] ?? '') === $id) {
                return $graph;
            }
        }

        return null;
    }

    /**
     * PHP body for a route, event or cron method.
     *
     * @param array<string, mixed> $spec
     */
    public static function compile(array $spec, string $graphId, string $mode): string
    {
        $graph = self::find($spec, $graphId);
        if ($graph === null) {
            return "            throw new \\RuntimeException('Logic graph not found.');";
        }
        $plugin = (string) ($spec['meta']['identifier'] ?? '');
        $tables = [];
        $columns = [];
        foreach ($spec['tables'] ?? [] as $table) {
            if (!is_array($table) || ($table['name'] ?? '') === '') {
                continue;
            }
            $tables[] = $table['name'];
            $columns[$table['name']] = array_values(array_filter(array_map(
                static fn (mixed $c): string => is_array($c) ? (string) ($c['name'] ?? '') : '',
                is_array($table['columns'] ?? null) ? $table['columns'] : []
            )));
        }
        $entry = match ($mode) {
            'event' => 'panel_event',
            'cron' => 'cron_tick',
            'cli' => 'cli_start',
            'button' => 'button_click',
            default => 'route_request',
        };
        $exported = var_export($graph, true);
        $tablesExport = var_export($tables, true);
        $columnsExport = var_export($columns, true);
        $pluginExport = var_export($plugin, true);
        $entryExport = var_export($entry, true);
        $graphsById = [];
        foreach ($spec['graphs'] ?? [] as $item) {
            if (is_array($item) && is_string($item['id'] ?? null) && $item['id'] !== '') {
                $graphsById[$item['id']] = $item;
            }
        }
        $graphsExport = var_export($graphsById, true);
        $payloadExpr = $mode === 'event'
            ? '\\App\\Plugins\\PluginGraphRuntime::eventPayload($args ?? null)'
            : '$args ?? ($value ?? null)';
        $serverExpr = $mode === 'event'
            ? '$uuidShort ?? \\App\\Plugins\\PluginGraphRuntime::eventServer($args ?? null)'
            : '$uuidShort ?? null';
        $ctx = "[\n"
            . "                'entry' => {$entryExport},\n"
            . "                'request' => \$request ?? null,\n"
            . "                'server' => {$serverExpr},\n"
            . "                'payload' => {$payloadExpr},\n"
            . "                'args' => \$args ?? [],\n"
            . "                'tables' => {$tablesExport},\n"
            . "                'columns' => {$columnsExport},\n"
            . "                'graphs' => {$graphsExport},\n"
            . '            ]';

        $run = "            \$run = \\App\\Plugins\\PluginGraphRuntime::run({$pluginExport}, {$exported}, {$ctx});\n"
            . "            if (\$run['error'] !== null) {\n"
            . "                throw new \\RuntimeException(\$run['error']);\n"
            . "            }\n";

        if ($mode === 'route') {
            return $run
                . "            if (\$run['response'] instanceof \\Symfony\\Component\\HttpFoundation\\Response) {\n"
                . "                return \$run['response'];\n"
                . "            }\n"
                . "            \$payload = is_array(\$run['result']) ? \$run['result'] : ['value' => \$run['result']];\n"
                . "            return \\App\\Helpers\\ApiResponse::success(\$payload, 'OK');";
        }
        if ($mode === 'event') {
            return $run . "            return \$run['result'];";
        }

        return $run;
    }

    /**
     * @param array<string, mixed> $spec
     * @param array<string, mixed> $input
     *
     * @return array{result: mixed, trace: list<array<string, mixed>>, error: ?string, response: mixed}
     */
    public static function dryRun(array $spec, string $graphId, array $input = []): array
    {
        $graph = self::find($spec, $graphId);
        if ($graph === null) {
            return ['result' => null, 'trace' => [], 'error' => 'Logic graph not found.', 'response' => null];
        }
        $plugin = (string) ($spec['meta']['identifier'] ?? 'preview');
        $request = null;
        if (isset($input['method']) || isset($input['path']) || isset($input['query']) || isset($input['body'])) {
            $request = Request::create(
                (string) ($input['path'] ?? '/'),
                (string) ($input['method'] ?? 'GET'),
                is_array($input['query'] ?? null) ? $input['query'] : [],
                [],
                [],
                [],
                is_string($input['body'] ?? null) ? $input['body'] : (isset($input['body']) ? (string) json_encode($input['body']) : '')
            );
            // Request::create() puts the parameters in the request bag for POST and other methods;
            // query parameters always belong in the query bag, as on a real request.
            if (is_array($input['query'] ?? null)) {
                $request->query->replace($input['query']);
                if ($request->getMethod() !== 'GET') {
                    $request->request->replace([]);
                }
            }
        }
        $tables = array_values(array_filter(array_map(
            static fn (mixed $t): string => is_array($t) ? (string) ($t['name'] ?? '') : '',
            $spec['tables'] ?? []
        )));
        $graphsById = [];
        foreach ($spec['graphs'] ?? [] as $item) {
            if (is_array($item) && is_string($item['id'] ?? null) && $item['id'] !== '') {
                $graphsById[$item['id']] = $item;
            }
        }
        $ctx = [
            'entry' => $input['entry'] ?? null,
            'request' => $request,
            'server' => $input['server'] ?? null,
            'payload' => $input['payload'] ?? null,
            'args' => $input['args'] ?? [],
            'event' => $input['event'] ?? null,
            'now' => $input['now'] ?? gmdate('c'),
            'tables' => $tables,
            'vars' => is_array($input['vars'] ?? null) ? $input['vars'] : [],
            'graphs' => $graphsById,
        ];

        return PluginGraphRuntime::run($plugin, $graph, $ctx, true);
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private static function normalizeData(array $data): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            if (preg_match('/^[A-Za-z][A-Za-z0-9_]{0,47}$/', $key) !== 1) {
                continue;
            }
            if (is_scalar($value) || $value === null) {
                $out[$key] = is_string($value) ? self::str($value, 4000) : $value;
            } elseif (is_array($value)) {
                $out[$key] = array_slice($value, 0, 50);
            }
        }

        return $out;
    }

    private static function slug(string $value): string
    {
        $value = strtolower(trim($value));
        $value = preg_replace('/[^a-z0-9_]+/', '_', $value) ?? '';

        return substr($value, 0, 48) ?: 'graph';
    }

    private static function id(string $value): string
    {
        $value = trim($value);
        if (preg_match(self::ID_REGEX, $value) === 1) {
            return substr($value, 0, 48);
        }
        $value = preg_replace('/[^A-Za-z0-9_-]+/', '_', $value) ?? '';
        if ($value === '' || preg_match('/^[0-9]/', $value) === 1) {
            $value = 'n' . $value;
        }

        return substr($value, 0, 48);
    }

    private static function handle(string $value): string
    {
        $value = preg_replace('/[^A-Za-z0-9_]/', '', $value) ?? 'value';

        return $value !== '' ? substr($value, 0, 32) : 'value';
    }

    private static function str(mixed $value, int $max): string
    {
        $text = is_scalar($value) ? (string) $value : '';

        return substr($text, 0, $max);
    }
}
