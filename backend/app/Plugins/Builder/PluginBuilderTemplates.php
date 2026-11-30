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

/**
 * Ready-made Plugin Builder specs that install and run end to end.
 */
class PluginBuilderTemplates
{
    /**
     * @return array<string, array<string, mixed>>
     */
    public static function presets(): array
    {
        return [
            'server_stats' => [
                'id' => 'server_stats',
                'name' => 'Server stats widget',
                'description' => 'CPU, memory, disk and player counts on the server console, with a usage chart.',
                'group' => 'Gallery',
                'featured' => true,
                'icon' => 'activity',
                'spec' => self::serverStatsSpec(),
            ],
            'ticket_form' => [
                'id' => 'ticket_form',
                'name' => 'Ticket form',
                'description' => 'A signed-in ticket form, an admin inbox, a database table and a mail template.',
                'group' => 'Gallery',
                'featured' => true,
                'icon' => 'mail',
                'spec' => self::ticketFormSpec(),
            ],
            'webhook_notifier' => [
                'id' => 'webhook_notifier',
                'name' => 'Webhook notifier',
                'description' => 'POST panel events to a webhook URL, with a secret setting and a test button.',
                'group' => 'Gallery',
                'featured' => true,
                'icon' => 'bell',
                'spec' => self::webhookNotifierSpec(),
            ],
            'player_list' => [
                'id' => 'player_list',
                'name' => 'Player list',
                'description' => 'A live player table on the server page, plus a files context-menu hook.',
                'group' => 'Gallery',
                'featured' => true,
                'icon' => 'users',
                'spec' => self::playerListSpec(),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function base(string $identifier, string $name, string $description): array
    {
        return [
            'meta' => [
                'identifier' => $identifier,
                'name' => $name,
                'version' => '1.0.0',
                'description' => $description,
                'authors' => ['Plugin Builder'],
                'website' => '',
                'icon' => 'https://github.com/featherpanel-com.png',
                'min_panel_version' => '1.5.6',
                'max_panel_version' => '',
                'flags' => ['hasEvents'],
                'dependencies' => [['type' => 'php', 'value' => '8.3'], ['type' => 'php-ext', 'value' => 'pdo']],
            ],
            'settings' => [],
            'permissions' => [],
            'subuser_permissions' => [],
            'pages' => [],
            'widgets' => [],
            'routes' => [],
            'events' => [],
            'crons' => [],
            'graphs' => [],
            'tables' => [],
            'hooks' => [],
            'mail_templates' => [],
            'assets' => ['css' => '', 'js' => ''],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function serverStatsSpec(): array
    {
        $spec = self::base('serverstats', 'Server Stats', 'CPU, memory, disk and player counts for the current server.');
        $spec['subuser_permissions'] = [
            ['name' => 'stats.view', 'display_name' => 'View server stats', 'description' => 'See the server stats widget.'],
        ];
        $spec['routes'] = [[
            'id' => 'stats',
            'area' => 'server',
            'method' => 'GET',
            'path' => 'stats',
            'permission' => '',
            'subuser_permission' => 'stats.view',
            'handler' => 'json',
            'config' => ['json' => '{"cpu":24,"memory":61,"disk":44,"players":12,"uptime":"3h 12m","history":[{"label":"10m","value":18},{"label":"8m","value":22},{"label":"6m","value":27},{"label":"4m","value":21},{"label":"2m","value":24},{"label":"now","value":24}]}'],
        ]];
        $spec['widgets'] = [[
            'id' => 'stats_card',
            'title' => 'Server stats',
            'page' => 'server-console',
            'location' => 'after-header',
            'size' => 'full',
            'card' => true,
            'min_height' => 280,
            'priority' => 40,
            'blocks' => [
                ['id' => 'title', 'type' => 'heading', 'props' => ['text' => 'Server stats', 'level' => 3]],
                ['id' => 'kpis', 'type' => 'grid', 'props' => ['columns' => 4], 'children' => [
                    [['id' => 'cpu', 'type' => 'stat', 'props' => ['label' => 'CPU', 'value' => '24%', 'route' => 'stats', 'field' => 'cpu']]],
                    [['id' => 'memory', 'type' => 'stat', 'props' => ['label' => 'Memory', 'value' => '61%', 'route' => 'stats', 'field' => 'memory']]],
                    [['id' => 'disk', 'type' => 'stat', 'props' => ['label' => 'Disk', 'value' => '44%', 'route' => 'stats', 'field' => 'disk']]],
                    [['id' => 'players', 'type' => 'stat', 'props' => ['label' => 'Players', 'value' => '12', 'route' => 'stats', 'field' => 'players']]],
                ]],
                ['id' => 'chart', 'type' => 'chart', 'props' => ['chart' => 'line', 'title' => 'CPU over time', 'route' => 'stats', 'field' => 'history', 'label_key' => 'label', 'value_key' => 'value']],
            ],
        ]];
        $spec['hooks'] = [[
            'id' => 'console_slot',
            'kind' => 'slot',
            'target' => 'toolbar.server-console',
            'label' => 'Server stats',
            'graph_id' => '',
            'route_id' => 'stats',
            'widget_id' => 'stats_card',
        ]];
        $spec['assets'] = [
            'css' => ".serverstats-compact .fp-stat { padding: 0.75rem; }\n",
            'js' => '',
        ];

        return $spec;
    }

    /**
     * @return array<string, mixed>
     */
    private static function ticketFormSpec(): array
    {
        $spec = self::base('ticketform', 'Ticket Form', 'Collect support tickets from a form, store them, and send a confirmation mail.');
        $spec['settings'] = [
            ['name' => 'notify_email', 'display_name' => 'Notification email', 'type' => 'email', 'description' => 'Where new tickets are mailed.', 'required' => true, 'default' => '', 'scope' => 'global', 'options' => [], 'validation' => []],
        ];
        $spec['permissions'] = [
            ['name' => 'view', 'display_name' => 'View tickets', 'description' => 'Open the ticket inbox.'],
            ['name' => 'manage', 'display_name' => 'Manage tickets', 'description' => 'Change ticket settings.'],
        ];
        $spec['tables'] = [[
            'name' => 'tickets',
            'timestamps' => true,
            'columns' => [
                ['name' => 'subject', 'type' => 'varchar', 'length' => 191, 'nullable' => false, 'default' => '', 'unique' => false, 'index' => true],
                ['name' => 'message', 'type' => 'text', 'length' => 191, 'nullable' => false, 'default' => '', 'unique' => false, 'index' => false],
                ['name' => 'email', 'type' => 'varchar', 'length' => 191, 'nullable' => false, 'default' => '', 'unique' => false, 'index' => false],
                ['name' => 'status', 'type' => 'varchar', 'length' => 32, 'nullable' => false, 'default' => 'open', 'unique' => false, 'index' => true],
            ],
        ]];
        $spec['graphs'] = [self::ticketSubmitGraph()];
        $spec['routes'] = [
            [
                'id' => 'list',
                'area' => 'admin',
                'method' => 'GET',
                'path' => 'tickets',
                'permission' => 'view',
                'subuser_permission' => '',
                'handler' => 'db_list',
                'config' => ['table' => 'tickets', 'limit' => 50],
            ],
            [
                'id' => 'submit',
                'area' => 'user',
                'method' => 'POST',
                'path' => 'tickets',
                'permission' => '',
                'subuser_permission' => '',
                'handler' => 'graph',
                'config' => ['graph_id' => 'submit_ticket'],
            ],
        ];
        $spec['pages'] = [
            [
                'id' => 'inbox',
                'title' => 'Tickets',
                'area' => 'admin',
                'path' => '/tickets',
                'icon' => 'mail',
                'description' => 'Tickets submitted from the public form.',
                'group' => 'Support',
                'permission' => 'view',
                'blocks' => [
                    ['id' => 'head', 'type' => 'heading', 'props' => ['text' => 'Support tickets', 'level' => 1]],
                    ['id' => 'intro', 'type' => 'text', 'props' => ['text' => 'New tickets appear here after someone submits the public form.']],
                    ['id' => 'table', 'type' => 'table', 'props' => [
                        'route' => 'list',
                        'empty' => 'No tickets yet.',
                        'columns' => [
                            ['key' => 'subject', 'label' => 'Subject'],
                            ['key' => 'email', 'label' => 'Email'],
                            ['key' => 'status', 'label' => 'Status'],
                            ['key' => 'created_at', 'label' => 'Created'],
                        ],
                    ]],
                ],
            ],
            [
                'id' => 'form',
                'title' => 'Contact',
                'area' => 'client',
                'path' => '/support',
                'icon' => 'mail',
                'description' => 'Send a support ticket.',
                'group' => '',
                'permission' => '',
                'blocks' => [
                    ['id' => 'head', 'type' => 'heading', 'props' => ['text' => 'Contact support', 'level' => 1]],
                    ['id' => 'help', 'type' => 'text', 'props' => ['text' => 'Tell us what you need help with. We will email you when we reply.']],
                    ['id' => 'form', 'type' => 'form', 'props' => [
                        'title' => 'New ticket',
                        'submit' => 'Send ticket',
                        'target' => 'route',
                        'route' => 'submit',
                        'fields' => [
                            ['name' => 'email', 'label' => 'Email', 'type' => 'email', 'required' => true],
                            ['name' => 'subject', 'label' => 'Subject', 'type' => 'text', 'required' => true],
                            ['name' => 'message', 'label' => 'Message', 'type' => 'textarea', 'required' => true],
                        ],
                    ]],
                ],
            ],
        ];
        $spec['mail_templates'] = [[
            'name' => 'ticketform_received',
            'subject' => 'We received your ticket: {subject}',
            'body' => "{component:default_header}\n<p>Hello,</p>\n<p>We received your ticket <strong>{subject}</strong> and will get back to you shortly.</p>\n<pre>{message}</pre>\n{component:support_box}\n{component:default_footer}\n",
            'locked' => false,
        ]];
        $spec['assets'] = [
            'css' => '',
            'js' => '',
        ];

        return $spec;
    }

    /**
     * @return array<string, mixed>
     */
    private static function ticketSubmitGraph(): array
    {
        return [
            'id' => 'submit_ticket',
            'name' => 'Submit ticket',
            'nodes' => [
                self::node('start', 'route_request', 0, 80),
                self::node('insert', 'db_insert', 260, 80, ['table' => 'tickets']),
                self::node('notify', 'settings_read', 260, 260, ['key' => 'notify_email']),
                self::node('subject', 'literal', 260, 360, ['kind' => 'string', 'value' => 'New support ticket']),
                self::node('body', 'literal', 260, 460, ['kind' => 'string', 'value' => 'A new support ticket was submitted.']),
                self::node('mail', 'mail', 520, 80),
                self::node('done', 'json_response', 780, 80, ['message' => 'Ticket submitted.', 'status' => 200]),
            ],
            'edges' => [
                self::edge('e1', 'start', 'insert'),
                self::edge('e2', 'start', 'insert', 'body', 'row'),
                self::edge('e3', 'insert', 'mail'),
                self::edge('e4', 'notify', 'mail', 'value', 'to'),
                self::edge('e5', 'subject', 'mail', 'value', 'subject'),
                self::edge('e6', 'body', 'mail', 'value', 'body'),
                self::edge('e7', 'mail', 'done'),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function webhookNotifierSpec(): array
    {
        $spec = self::base('webhooknotifier', 'Webhook Notifier', 'Send a POST request when a user signs in, on a daily heartbeat, or when you press Test.');
        $spec['settings'] = [
            ['name' => 'webhook_url', 'display_name' => 'Webhook URL', 'type' => 'url', 'description' => 'HTTPS endpoint that receives event payloads.', 'required' => true, 'default' => '', 'scope' => 'global', 'options' => [], 'validation' => []],
            ['name' => 'webhook_secret', 'display_name' => 'Webhook secret', 'type' => 'secret', 'description' => 'Shared secret stored encrypted and sent in the payload.', 'required' => false, 'default' => '', 'scope' => 'global', 'options' => [], 'validation' => []],
            ['name' => 'enabled', 'display_name' => 'Enabled', 'type' => 'boolean', 'description' => 'Send webhooks when events fire.', 'required' => false, 'default' => 'true', 'scope' => 'global', 'options' => [], 'validation' => []],
        ];
        $spec['permissions'] = [
            ['name' => 'manage', 'display_name' => 'Manage webhooks', 'description' => 'Change webhook settings and send a test request.'],
        ];
        $spec['graphs'] = [
            self::webhookEventGraph(),
            self::webhookCronGraph(),
            self::webhookTestGraph(),
        ];
        $spec['routes'] = [[
            'id' => 'test',
            'area' => 'admin',
            'method' => 'POST',
            'path' => 'test',
            'permission' => 'manage',
            'subuser_permission' => '',
            'handler' => 'graph',
            'config' => ['graph_id' => 'test_webhook'],
        ]];
        $spec['events'] = [[
            'id' => 'login',
            'event' => 'onAuthLoginSuccess',
            'mode' => 'listen',
            'action' => 'graph',
            'message' => '',
            'code' => '',
            'graph_id' => 'notify_event',
        ]];
        $spec['crons'] = [[
            'id' => 'heartbeat',
            'interval' => '1D',
            'description' => 'Daily webhook heartbeat',
            'action' => 'graph',
            'message' => '',
            'code' => '',
            'graph_id' => 'notify_cron',
        ]];
        $spec['pages'] = [[
            'id' => 'setup',
            'title' => 'Webhooks',
            'area' => 'admin',
            'path' => '/webhooks',
            'icon' => 'bell',
            'description' => 'Configure the outbound webhook.',
            'group' => 'Integrations',
            'permission' => 'manage',
            'blocks' => [
                ['id' => 'head', 'type' => 'heading', 'props' => ['text' => 'Webhook notifier', 'level' => 1]],
                ['id' => 'help', 'type' => 'text', 'props' => ['text' => 'Set a webhook URL and optional secret, then send a test request. Login events and a daily heartbeat use the same destination.']],
                ['id' => 'test', 'type' => 'button', 'props' => [
                    'label' => 'Send test webhook',
                    'action' => 'graph',
                    'graph_id' => 'test_webhook',
                    'message' => 'Test webhook sent.',
                    'variant' => 'primary',
                ]],
            ],
        ]];
        $spec['assets'] = ['css' => '', 'js' => ''];

        return $spec;
    }

    /**
     * @return array<string, mixed>
     */
    private static function webhookEventGraph(): array
    {
        return [
            'id' => 'notify_event',
            'name' => 'Notify on event',
            'nodes' => [
                self::node('start', 'panel_event', 0, 80),
                self::node('url', 'settings_read', 0, 240, ['key' => 'webhook_url']),
                self::node('http', 'http_request', 280, 80, ['method' => 'POST']),
            ],
            'edges' => [
                self::edge('e1', 'start', 'http'),
                self::edge('e2', 'url', 'http', 'value', 'url'),
                self::edge('e3', 'start', 'http', 'payload', 'body'),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function webhookCronGraph(): array
    {
        return [
            'id' => 'notify_cron',
            'name' => 'Daily heartbeat',
            'nodes' => [
                self::node('start', 'cron_tick', 0, 80),
                self::node('url', 'settings_read', 0, 240, ['key' => 'webhook_url']),
                self::node('payload', 'literal', 0, 340, ['kind' => 'json', 'value' => '{"event":"heartbeat"}']),
                self::node('http', 'http_request', 280, 80, ['method' => 'POST']),
            ],
            'edges' => [
                self::edge('e1', 'start', 'http'),
                self::edge('e2', 'url', 'http', 'value', 'url'),
                self::edge('e3', 'payload', 'http', 'value', 'body'),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function webhookTestGraph(): array
    {
        return [
            'id' => 'test_webhook',
            'name' => 'Test webhook',
            'nodes' => [
                self::node('start', 'button_click', 0, 80),
                self::node('url', 'settings_read', 0, 240, ['key' => 'webhook_url']),
                self::node('payload', 'literal', 0, 340, ['kind' => 'json', 'value' => '{"event":"test"}']),
                self::node('http', 'http_request', 280, 80, ['method' => 'POST']),
                self::node('done', 'json_response', 560, 80, ['message' => 'Test webhook sent.', 'status' => 200]),
            ],
            'edges' => [
                self::edge('e1', 'start', 'http'),
                self::edge('e2', 'url', 'http', 'value', 'url'),
                self::edge('e3', 'payload', 'http', 'value', 'body'),
                self::edge('e4', 'http', 'done'),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function playerListSpec(): array
    {
        $spec = self::base('playerlist', 'Player List', 'Show who is online on this server and add a files context-menu action.');
        $spec['subuser_permissions'] = [
            ['name' => 'players.view', 'display_name' => 'View players', 'description' => 'See the online player list.'],
        ];
        $spec['routes'] = [[
            'id' => 'players',
            'area' => 'server',
            'method' => 'GET',
            'path' => 'players',
            'permission' => '',
            'subuser_permission' => 'players.view',
            'handler' => 'json',
            'config' => ['json' => '{"players":[{"name":"Steve","uuid":"8667ba71-b85a-4004-af54-457a9734eed7","ping":32},{"name":"Alex","uuid":"069a79f4-44e9-4726-a5be-fca90e38aaf5","ping":48},{"name":"Noor","uuid":"4d8d3c56-2080-4c14-8c47-0d0c3c6b1e11","ping":21}]}'],
        ]];
        $spec['pages'] = [[
            'id' => 'roster',
            'title' => 'Players',
            'area' => 'server',
            'path' => '/players',
            'icon' => 'users',
            'description' => 'Who is online on this server.',
            'group' => 'Tools',
            'permission' => '',
            'blocks' => [
                ['id' => 'head', 'type' => 'heading', 'props' => ['text' => 'Online players', 'level' => 2]],
                ['id' => 'table', 'type' => 'table', 'props' => [
                    'route' => 'players',
                    'field' => 'players',
                    'empty' => 'Nobody is online.',
                    'columns' => [
                        ['key' => 'name', 'label' => 'Name'],
                        ['key' => 'uuid', 'label' => 'UUID'],
                        ['key' => 'ping', 'label' => 'Ping'],
                    ],
                ]],
            ],
        ]];
        $spec['widgets'] = [[
            'id' => 'roster_card',
            'title' => 'Players',
            'page' => 'server-console',
            'location' => 'after-header',
            'size' => 'full',
            'card' => true,
            'min_height' => 200,
            'priority' => 60,
            'blocks' => [
                ['id' => 'title', 'type' => 'heading', 'props' => ['text' => 'Online players', 'level' => 3]],
                ['id' => 'list', 'type' => 'list', 'props' => ['route' => 'players', 'field' => 'players', 'title_key' => 'name', 'subtitle_key' => 'ping', 'empty' => 'Nobody is online.']],
            ],
        ]];
        $spec['hooks'] = [
            [
                'id' => 'console_slot',
                'kind' => 'slot',
                'target' => 'toolbar.server-console',
                'label' => 'Player list',
                'graph_id' => '',
                'route_id' => 'players',
                'widget_id' => 'roster_card',
            ],
            [
                'id' => 'files_players',
                'kind' => 'action',
                'target' => 'fp:files:contextmenu',
                'label' => 'Online players',
                'graph_id' => '',
                'route_id' => 'players',
                'widget_id' => '',
            ],
        ];
        $spec['assets'] = ['css' => '', 'js' => ''];

        return $spec;
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private static function node(string $id, string $type, int $x, int $y, array $data = []): array
    {
        return [
            'id' => $id,
            'type' => $type,
            'position' => ['x' => $x, 'y' => $y],
            'data' => $data,
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function edge(string $id, string $source, string $target, string $sourceHandle = 'exec', string $targetHandle = 'exec'): array
    {
        return [
            'id' => $id,
            'source' => $source,
            'sourceHandle' => $sourceHandle,
            'target' => $target,
            'targetHandle' => $targetHandle,
        ];
    }
}
