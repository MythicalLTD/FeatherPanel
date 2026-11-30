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
            'handler' => 'custom',
            'config' => ['code' => self::liveServerStatsCode()],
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
                    [['id' => 'cpu', 'type' => 'stat', 'props' => ['label' => 'CPU', 'value' => '—', 'route' => 'stats', 'field' => 'cpu', 'source' => 'route']]],
                    [['id' => 'memory', 'type' => 'stat', 'props' => ['label' => 'Memory', 'value' => '—', 'route' => 'stats', 'field' => 'memory', 'source' => 'route']]],
                    [['id' => 'disk', 'type' => 'stat', 'props' => ['label' => 'Disk', 'value' => '—', 'route' => 'stats', 'field' => 'disk', 'source' => 'route']]],
                    [['id' => 'players', 'type' => 'stat', 'props' => ['label' => 'Players', 'value' => '—', 'route' => 'stats', 'field' => 'players', 'source' => 'route']]],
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
                self::node('email_key', 'literal', 260, 560, ['kind' => 'string', 'value' => 'email']),
                self::node('user_email', 'object_op', 260, 640, ['op' => 'get']),
                self::node('confirm_subject', 'literal', 520, 360, ['kind' => 'string', 'value' => 'We received your ticket']),
                self::node('confirm_body', 'literal', 520, 460, ['kind' => 'string', 'value' => 'Thanks, we received your support ticket and will get back to you shortly.']),
                self::node('confirm', 'mail', 780, 80),
                self::node('done', 'json_response', 1040, 80, ['message' => 'Ticket submitted.', 'status' => 200]),
            ],
            'edges' => [
                self::edge('e1', 'start', 'insert'),
                self::edge('e2', 'start', 'insert', 'body', 'row'),
                self::edge('e3', 'insert', 'mail'),
                self::edge('e4', 'notify', 'mail', 'value', 'to'),
                self::edge('e5', 'subject', 'mail', 'value', 'subject'),
                self::edge('e6', 'body', 'mail', 'value', 'body'),
                self::edge('e7', 'start', 'user_email', 'body', 'object'),
                self::edge('e8', 'email_key', 'user_email', 'value', 'key'),
                self::edge('e9', 'mail', 'confirm'),
                self::edge('e10', 'user_email', 'confirm', 'value', 'to'),
                self::edge('e11', 'confirm_subject', 'confirm', 'value', 'subject'),
                self::edge('e12', 'confirm_body', 'confirm', 'value', 'body'),
                self::edge('e13', 'confirm', 'done'),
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
        return self::webhookGraph('notify_event', 'Notify on event', 'panel_event', 'payload', null);
    }

    /**
     * @return array<string, mixed>
     */
    private static function webhookCronGraph(): array
    {
        return self::webhookGraph('notify_cron', 'Daily heartbeat', 'cron_tick', '', '{"event":"heartbeat"}');
    }

    /**
     * @return array<string, mixed>
     */
    private static function webhookTestGraph(): array
    {
        return self::webhookGraph('test_webhook', 'Test webhook', 'button_click', '', '{"event":"test"}', true);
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
            'handler' => 'custom',
            'config' => ['code' => self::liveServerPlayersCode()],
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
     * @return array<string, mixed>
     */

    /**
     * @return array<string, mixed>
     */
    private static function webhookGraph(string $id, string $name, string $startType, string $payloadPin, ?string $literalPayload, bool $respond = false): array
    {
        $nodes = [
            self::node('start', $startType, 0, 80),
            self::node('enabled', 'settings_read', 0, 200, ['key' => 'enabled']),
            self::node('expected', 'literal', 0, 280, ['kind' => 'string', 'value' => 'true']),
            self::node('ok', 'compare', 0, 360, ['op' => 'eq']),
            self::node('gate', 'branch', 220, 80),
            self::node('url', 'settings_read', 440, 200, ['key' => 'webhook_url']),
            self::node('secret', 'settings_read', 440, 280, ['key' => 'webhook_secret']),
            self::node('secret_key', 'literal', 440, 360, ['kind' => 'string', 'value' => 'secret']),
            self::node('body', 'object_op', 660, 200, ['op' => 'set']),
            self::node('http', 'http_request', 880, 80, ['method' => 'POST']),
            self::node('skip', 'return_value', 440, 20),
        ];
        $edges = [
            self::edge('e1', 'start', 'gate'),
            self::edge('e2', 'enabled', 'ok', 'value', 'a'),
            self::edge('e3', 'expected', 'ok', 'value', 'b'),
            self::edge('e4', 'ok', 'gate', 'value', 'condition'),
            self::edge('e5', 'gate', 'skip', 'false', 'exec'),
            self::edge('e6', 'gate', 'http', 'true', 'exec'),
            self::edge('e7', 'url', 'http', 'value', 'url'),
            self::edge('e8', 'secret', 'body', 'value', 'value'),
            self::edge('e9', 'secret_key', 'body', 'value', 'key'),
            self::edge('e10', 'body', 'http', 'value', 'body'),
        ];
        if ($literalPayload !== null) {
            $nodes[] = self::node('payload', 'literal', 440, 440, ['kind' => 'json', 'value' => $literalPayload]);
            $edges[] = self::edge('e11', 'payload', 'body', 'value', 'object');
        } elseif ($payloadPin !== '') {
            $edges[] = self::edge('e11', 'start', 'body', $payloadPin, 'object');
        }
        if ($respond) {
            $nodes[] = self::node('done', 'json_response', 1100, 80, ['message' => 'Test webhook sent.', 'status' => 200]);
            $edges[] = self::edge('e12', 'http', 'done');
        }

        return ['id' => $id, 'name' => $name, 'nodes' => $nodes, 'edges' => $edges];
    }

    private static function liveServerStatsCode(): string
    {
        return <<<'PHP'
$server = \App\Chat\Server::getServerByUuidShort($uuidShort);
if (!$server) {
    return ApiResponse::error('Server not found', 'NOT_FOUND', 404);
}
$node = \App\Chat\Node::getNodeById((int) $server['node_id']);
if (!$node) {
    return ApiResponse::error('Node not found', 'NODE_NOT_FOUND', 404);
}
$limits = [
    'memory_mb' => max(1, (int) ($server['memory'] ?? 0)),
    'disk_mb' => max(1, (int) ($server['disk'] ?? 0)),
    'cpu' => max(1, (int) ($server['cpu'] ?? 0)),
];
$utilization = [];
$uptime = '';
try {
    $response = \App\Services\Wings\Wings::fromNode($node, 10)->getServer()->getServer((string) $server['uuid']);
    if ($response->isSuccessful()) {
        $data = $response->getData();
        $utilization = is_array($data) && is_array($data['utilization'] ?? null) ? $data['utilization'] : [];
        if (is_array($data) && isset($data['uptime'])) {
            $uptime = (string) $data['uptime'];
        }
    }
} catch (\Throwable $e) {
    $utilization = [];
}
$memoryPct = round(((int) ($utilization['memory_bytes'] ?? 0)) / ($limits['memory_mb'] * 1024 * 1024) * 100, 1);
$diskPct = round(((int) ($utilization['disk_bytes'] ?? 0)) / ($limits['disk_mb'] * 1024 * 1024) * 100, 1);
$cpuPct = round(((float) ($utilization['cpu_absolute'] ?? 0)) / $limits['cpu'] * 100, 1);
$players = isset($utilization['players']) && is_numeric($utilization['players']) ? (int) $utilization['players'] : 0;

return ApiResponse::success([
    'cpu' => $cpuPct,
    'memory' => $memoryPct,
    'disk' => $diskPct,
    'players' => $players,
    'uptime' => $uptime,
    'history' => [['label' => 'now', 'value' => $cpuPct]],
], 'OK');
PHP;
    }

    private static function liveServerPlayersCode(): string
    {
        return <<<'PHP'
$server = \App\Chat\Server::getServerByUuidShort($uuidShort);
if (!$server) {
    return ApiResponse::error('Server not found', 'NOT_FOUND', 404);
}
$node = \App\Chat\Node::getNodeById((int) $server['node_id']);
$players = [];
if ($node) {
    try {
        $response = \App\Services\Wings\Wings::fromNode($node, 10)->getServer()->getServer((string) $server['uuid']);
        if ($response->isSuccessful()) {
            $data = $response->getData();
            $raw = is_array($data) ? ($data['players'] ?? ($data['utilization']['players'] ?? [])) : [];
            if (is_array($raw)) {
                foreach ($raw as $player) {
                    if (is_string($player)) {
                        $players[] = ['name' => $player, 'uuid' => '', 'ping' => null];
                    } elseif (is_array($player)) {
                        $players[] = [
                            'name' => (string) ($player['name'] ?? $player['username'] ?? ''),
                            'uuid' => (string) ($player['uuid'] ?? $player['id'] ?? ''),
                            'ping' => isset($player['ping']) && is_numeric($player['ping']) ? (int) $player['ping'] : null,
                        ];
                    }
                }
            }
        }
    } catch (\Throwable $e) {
        $players = [];
    }
}

return ApiResponse::success(['players' => $players], 'OK');
PHP;
    }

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
