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
            'json_api_hello' => [
                'id' => 'json_api_hello',
                'name' => 'JSON API hello',
                'description' => 'Example admin API route that returns JSON from a logic graph. Easy starter for custom endpoints.',
                'group' => 'Examples',
                'featured' => true,
                'icon' => 'code',
                'spec' => self::jsonApiHelloSpec(),
            ],
            'power_on_command' => [
                'id' => 'power_on_command',
                'name' => 'Power on → console command',
                'description' => 'When someone presses Start on a server, automatically send a console command (configurable).',
                'group' => 'Examples',
                'featured' => true,
                'icon' => 'zap',
                'spec' => self::powerOnCommandSpec(),
            ],
            'mc_plugin_installer' => [
                'id' => 'mc_plugin_installer',
                'name' => 'Minecraft plugin installer',
                'description' => 'List /plugins, install a .jar from a URL (Modrinth/Hangar/direct), and delete jars — powered by Wings file nodes.',
                'group' => 'Gallery',
                'featured' => true,
                'icon' => 'box',
                'spec' => self::mcPluginInstallerSpec(),
            ],
            'restart_after_pull' => [
                'id' => 'restart_after_pull',
                'name' => 'Restart after pull',
                'description' => 'Pull a remote file into a server folder, then restart the server.',
                'group' => 'Gallery',
                'featured' => true,
                'icon' => 'refresh-cw',
                'spec' => self::restartAfterPullSpec(),
            ],
            'modrinth_browser' => [
                'id' => 'modrinth_browser',
                'name' => 'Modrinth browser',
                'description' => 'Search Modrinth, list versions, and install a jar into /plugins.',
                'group' => 'Gallery',
                'featured' => true,
                'icon' => 'search',
                'spec' => self::modrinthBrowserSpec(),
            ],
            'backup_on_schedule' => [
                'id' => 'backup_on_schedule',
                'name' => 'Backup on schedule',
                'description' => 'Create a Wings backup now, or register a simple server schedule for backups.',
                'group' => 'Gallery',
                'featured' => true,
                'icon' => 'archive',
                'spec' => self::backupOnScheduleSpec(),
            ],
            'power_guard' => [
                'id' => 'power_guard',
                'name' => 'Power guard',
                'description' => 'Confirm before kill (and optionally other power actions) via the Power SDK.',
                'group' => 'Gallery',
                'featured' => true,
                'icon' => 'shield',
                'spec' => self::powerGuardSpec(),
            ],
            'mc_plugin_manager' => [
                'id' => 'mc_plugin_manager',
                'name' => 'Minecraft Plugin Manager',
                'description' => 'React marketplace UI: Browse/Installed tabs, filters, pagination, version picker, DB installs + update checks (Modrinth-complete).',
                'group' => 'Gallery',
                'featured' => true,
                'icon' => 'package',
                'spec' => self::mcPluginManagerSpec(),
            ],
            'cli_cron_toolkit' => [
                'id' => 'cli_cron_toolkit',
                'name' => 'CLI + cron toolkit',
                'description' => 'Logic graphs for a fuse CLI table printer and a cron tick that logs plugin table rows.',
                'group' => 'Gallery',
                'featured' => true,
                'icon' => 'terminal',
                'spec' => self::cliCronToolkitSpec(),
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
    private static function jsonApiHelloSpec(): array
    {
        $spec = self::base(
            'jsonapihello',
            'JSON API Hello',
            'Creates an admin API route that returns JSON from a logic graph. Open the admin page and press the button, or call the route directly.'
        );
        $spec['permissions'] = [
            ['name' => 'hello', 'display_name' => 'Call hello API', 'description' => 'Call the example JSON hello endpoint.'],
        ];
        $spec['graphs'] = [[
            'id' => 'hello',
            'name' => 'Hello JSON',
            'nodes' => [
                self::node('start', 'route_request', 0, 80),
                self::node('note', 'comment', 0, 200, ['text' => 'This graph runs when the API route is called.']),
                self::node('payload', 'literal', 220, 200, [
                    'kind' => 'json',
                    'value' => '{"hello":"world","from":"plugin-builder","tip":"Edit this literal node to change the JSON."}',
                ]),
                self::node('done', 'json_response', 480, 80, [
                    'message' => 'Hello from your plugin',
                    'status' => 200,
                ]),
            ],
            'edges' => [
                self::edge('e1', 'start', 'done'),
                self::edge('e2', 'payload', 'done', 'value', 'data'),
            ],
        ]];
        $spec['routes'] = [[
            'id' => 'hello',
            'area' => 'admin',
            'method' => 'GET',
            'path' => 'hello',
            'permission' => 'hello',
            'subuser_permission' => '',
            'handler' => 'graph',
            'config' => ['graph_id' => 'hello'],
        ]];
        $spec['pages'] = [[
            'id' => 'demo',
            'title' => 'JSON API demo',
            'area' => 'admin',
            'path' => '/json-api-demo',
            'icon' => 'code',
            'description' => 'Try the example JSON route.',
            'group' => 'Examples',
            'permission' => 'hello',
            'blocks' => [
                ['id' => 'head', 'type' => 'heading', 'props' => ['text' => 'JSON API hello', 'level' => 1]],
                ['id' => 'help', 'type' => 'text', 'props' => [
                    'text' => "This plugin adds a GET admin route wired to a logic graph.\n\n1. Open the Logic tab and look at the Hello JSON graph.\n2. Press the button below to call the route.\n3. Change the literal JSON node, generate, and try again.",
                ]],
                ['id' => 'run', 'type' => 'button', 'props' => [
                    'label' => 'Call hello API',
                    'action' => 'route',
                    'route' => 'hello',
                    'message' => 'API responded.',
                    'variant' => 'primary',
                    'output' => 'result',
                ]],
                ['id' => 'result', 'type' => 'code', 'props' => [
                    'title' => 'API response',
                    'text' => 'Press the button to see JSON here.',
                    'source' => 'static',
                ]],
            ],
        ]];
        $spec['assets'] = ['css' => '', 'js' => ''];

        return $spec;
    }

    /**
     * @return array<string, mixed>
     */
    private static function mcPluginInstallerSpec(): array
    {
        $spec = self::base(
            'mcplugininstaller',
            'Minecraft Plugin Installer',
            'Install Minecraft plugins by pulling .jar URLs into /plugins, list what is installed, and delete jars.'
        );
        $spec['meta']['icon'] = 'box';
        $spec['settings'] = [
            [
                'name' => 'install_root',
                'display_name' => 'Install folder',
                'type' => 'text',
                'description' => 'Server folder where jars are installed (usually /plugins).',
                'required' => true,
                'default' => '/plugins',
                'scope' => 'server',
                'options' => [],
                'validation' => [],
            ],
            [
                'name' => 'restart_after_install',
                'display_name' => 'Restart after install',
                'type' => 'boolean',
                'description' => 'Restart the server after a successful jar pull.',
                'required' => false,
                'default' => 'false',
                'scope' => 'server',
                'options' => [],
                'validation' => [],
            ],
        ];
        $spec['subuser_permissions'] = [
            ['name' => 'plugins.manage', 'display_name' => 'Manage plugins', 'description' => 'Install, list and delete Minecraft plugins on this server.'],
        ];
        $spec['graphs'] = [
            [
                'id' => 'list_plugins',
                'name' => 'List plugins',
                'nodes' => [
                    self::node('start', 'route_request', 0, 80),
                    self::node('note', 'comment', 0, 200, [
                        'text' => 'Lists the install folder from the install_root setting (default /plugins).',
                    ]),
                    self::node('root', 'settings_read', 220, 200, ['key' => 'install_root']),
                    self::node('list', 'file_list', 440, 80, ['path' => '/plugins']),
                    self::node('done', 'json_response', 680, 80, [
                        'message' => 'Installed plugins',
                        'status' => 200,
                    ]),
                ],
                'edges' => [
                    self::edge('e1', 'start', 'list'),
                    self::edge('e2', 'root', 'list', 'value', 'path'),
                    self::edge('e3', 'list', 'done'),
                    self::edge('e4', 'list', 'done', 'value', 'data'),
                ],
            ],
            [
                'id' => 'install_plugin',
                'name' => 'Install plugin',
                'nodes' => [
                    self::node('start', 'route_request', 0, 80),
                    self::node('note', 'comment', 0, 220, [
                        'text' => 'POST body: { "url": "https://…/Foo.jar", "file_name": "Foo.jar" }. Optional restart via setting.',
                    ]),
                    self::node('url', 'object_op', 220, 200, ['op' => 'get', 'key' => 'url']),
                    self::node('name', 'object_op', 220, 280, ['op' => 'get', 'key' => 'file_name']),
                    self::node('root', 'settings_read', 220, 360, ['key' => 'install_root']),
                    self::node('pull', 'file_pull', 480, 80, ['root' => '/plugins']),
                    self::node('restart_flag', 'settings_read', 480, 220, ['key' => 'restart_after_install']),
                    self::node('want', 'literal', 480, 300, ['kind' => 'string', 'value' => 'true']),
                    self::node('match', 'compare', 680, 220, ['op' => 'eq']),
                    self::node('gate', 'branch', 880, 80),
                    self::node('power', 'server_power', 1080, 160, ['action' => 'restart']),
                    self::node('done', 'json_response', 1280, 80, [
                        'message' => 'Plugin install started',
                        'status' => 200,
                    ]),
                ],
                'edges' => [
                    self::edge('e1', 'start', 'pull'),
                    self::edge('e2', 'start', 'url', 'body', 'object'),
                    self::edge('e3', 'start', 'name', 'body', 'object'),
                    self::edge('e4', 'url', 'pull', 'value', 'url'),
                    self::edge('e5', 'name', 'pull', 'value', 'file_name'),
                    self::edge('e6', 'root', 'pull', 'value', 'root'),
                    self::edge('e7', 'pull', 'gate'),
                    self::edge('e8', 'restart_flag', 'match', 'value', 'a'),
                    self::edge('e9', 'want', 'match', 'value', 'b'),
                    self::edge('e10', 'match', 'gate', 'value', 'condition'),
                    self::edge('e11', 'gate', 'done', 'false', 'exec'),
                    self::edge('e12', 'gate', 'power', 'true', 'exec'),
                    self::edge('e13', 'power', 'done'),
                    self::edge('e14', 'pull', 'done', 'value', 'data'),
                ],
            ],
            [
                'id' => 'modrinth_search',
                'name' => 'Modrinth search',
                'nodes' => [
                    self::node('start', 'route_request', 0, 80),
                    self::node('q', 'object_op', 220, 200, ['op' => 'get', 'key' => 'query']),
                    self::node('search', 'modrinth_search', 440, 80),
                    self::node('done', 'json_response', 680, 80, ['message' => 'Modrinth results', 'status' => 200]),
                ],
                'edges' => [
                    self::edge('e1', 'start', 'search'),
                    self::edge('e2', 'start', 'q', 'query', 'object'),
                    self::edge('e3', 'start', 'q', 'body', 'object'),
                    self::edge('e4', 'q', 'search', 'value', 'query'),
                    self::edge('e5', 'search', 'done'),
                    self::edge('e6', 'search', 'done', 'value', 'data'),
                ],
            ],
            [
                'id' => 'modrinth_versions',
                'name' => 'Modrinth versions',
                'nodes' => [
                    self::node('start', 'route_request', 0, 80),
                    self::node('pid', 'object_op', 220, 200, ['op' => 'get', 'key' => 'project_id']),
                    self::node('versions', 'modrinth_versions', 440, 80),
                    self::node('done', 'json_response', 680, 80, ['message' => 'OK', 'status' => 200]),
                ],
                'edges' => [
                    self::edge('e1', 'start', 'versions'),
                    self::edge('e2', 'start', 'pid', 'query', 'object'),
                    self::edge('e3', 'start', 'pid', 'body', 'object'),
                    self::edge('e4', 'pid', 'versions', 'value', 'project_id'),
                    self::edge('e5', 'versions', 'done'),
                    self::edge('e6', 'versions', 'done', 'value', 'data'),
                ],
            ],
            [
                'id' => 'modrinth_install',
                'name' => 'Modrinth install',
                'nodes' => [
                    self::node('start', 'route_request', 0, 80),
                    self::node('vid', 'object_op', 220, 200, ['op' => 'get', 'key' => 'version_id']),
                    self::node('root', 'settings_read', 220, 280, ['key' => 'install_root']),
                    self::node('install', 'modrinth_install', 480, 80, ['root' => '/plugins']),
                    self::node('done', 'json_response', 720, 80, ['message' => 'Modrinth install started', 'status' => 200]),
                ],
                'edges' => [
                    self::edge('e1', 'start', 'install'),
                    self::edge('e2', 'start', 'vid', 'body', 'object'),
                    self::edge('e3', 'vid', 'install', 'value', 'version_id'),
                    self::edge('e4', 'root', 'install', 'value', 'root'),
                    self::edge('e5', 'install', 'done'),
                    self::edge('e6', 'install', 'done', 'value', 'data'),
                ],
            ],
            [
                'id' => 'delete_plugin',
                'name' => 'Delete plugin',
                'nodes' => [
                    self::node('start', 'route_request', 0, 80),
                    self::node('note', 'comment', 0, 220, [
                        'text' => 'POST body: { "file_name": "Foo.jar" }',
                    ]),
                    self::node('name', 'object_op', 220, 200, ['op' => 'get', 'key' => 'file_name']),
                    self::node('root', 'settings_read', 220, 280, ['key' => 'install_root']),
                    self::node('del', 'file_delete', 480, 80, ['root' => '/plugins']),
                    self::node('done', 'json_response', 720, 80, [
                        'message' => 'Plugin deleted',
                        'status' => 200,
                    ]),
                ],
                'edges' => [
                    self::edge('e1', 'start', 'del'),
                    self::edge('e2', 'start', 'name', 'body', 'object'),
                    self::edge('e3', 'name', 'del', 'value', 'files'),
                    self::edge('e4', 'root', 'del', 'value', 'root'),
                    self::edge('e5', 'del', 'done'),
                    self::edge('e6', 'del', 'done', 'value', 'data'),
                ],
            ],
        ];
        $spec['routes'] = [
            [
                'id' => 'list',
                'area' => 'server',
                'method' => 'GET',
                'path' => 'list',
                'permission' => '',
                'subuser_permission' => 'plugins.manage',
                'handler' => 'graph',
                'config' => ['graph_id' => 'list_plugins'],
            ],
            [
                'id' => 'install',
                'area' => 'server',
                'method' => 'POST',
                'path' => 'install',
                'permission' => '',
                'subuser_permission' => 'plugins.manage',
                'handler' => 'graph',
                'config' => ['graph_id' => 'install_plugin'],
            ],
            [
                'id' => 'modrinth_search',
                'area' => 'server',
                'method' => 'GET',
                'path' => 'modrinth-search',
                'permission' => '',
                'subuser_permission' => 'plugins.manage',
                'handler' => 'graph',
                'config' => ['graph_id' => 'modrinth_search'],
            ],
            [
                'id' => 'modrinth_versions',
                'area' => 'server',
                'method' => 'GET',
                'path' => 'modrinth-versions',
                'permission' => '',
                'subuser_permission' => 'plugins.manage',
                'handler' => 'graph',
                'config' => ['graph_id' => 'modrinth_versions'],
            ],
            [
                'id' => 'modrinth_install',
                'area' => 'server',
                'method' => 'POST',
                'path' => 'modrinth-install',
                'permission' => '',
                'subuser_permission' => 'plugins.manage',
                'handler' => 'graph',
                'config' => ['graph_id' => 'modrinth_install'],
            ],
            [
                'id' => 'delete',
                'area' => 'server',
                'method' => 'POST',
                'path' => 'delete',
                'permission' => '',
                'subuser_permission' => 'plugins.manage',
                'handler' => 'graph',
                'config' => ['graph_id' => 'delete_plugin'],
            ],
        ];
        $spec['pages'] = [[
            'id' => 'plugins',
            'title' => 'Plugins',
            'area' => 'server',
            'path' => '/mc-plugins',
            'icon' => 'box',
            'description' => 'Install and manage Minecraft plugins on this server.',
            'group' => 'Tools',
            'blocks' => [
                ['id' => 'head', 'type' => 'heading', 'props' => ['text' => 'Minecraft plugins', 'level' => 2]],
                ['id' => 'help', 'type' => 'text', 'props' => [
                    'text' => 'Search Modrinth, paste a project id to load versions, then press Install on a row. Delete installed jars from the table. Optional restart after URL installs.',
                ]],
                ['id' => 'alert', 'type' => 'alert', 'props' => [
                    'tone' => 'info',
                    'title' => 'How this works',
                    'text' => 'Tables can search routes and run row actions that POST mapped ids (version_id, file_name).',
                ]],
                ['id' => 'installed', 'type' => 'table', 'props' => [
                    'route' => 'list',
                    'field' => '',
                    'empty' => 'No files in the plugins folder yet.',
                    'columns' => [
                        ['key' => 'name', 'label' => 'Name'],
                        ['key' => 'directory', 'label' => 'Folder'],
                        ['key' => 'size', 'label' => 'Size'],
                    ],
                    'row_actions' => [[
                        'id' => 'delete',
                        'label' => 'Delete',
                        'route' => 'delete',
                        'confirm' => 'Delete this jar from /plugins?',
                        'map' => ['file_name' => 'name'],
                    ]],
                ]],
                ['id' => 'search_results', 'type' => 'table', 'props' => [
                    'route' => 'modrinth_search',
                    'empty' => 'Search Modrinth to see plugins.',
                    'columns' => [
                        ['key' => 'title', 'label' => 'Name'],
                        ['key' => 'id', 'label' => 'Project id'],
                        ['key' => 'downloads', 'label' => 'Downloads'],
                    ],
                    'search' => [
                        'enabled' => true,
                        'param' => 'query',
                        'placeholder' => 'EssentialsX, LuckPerms…',
                    ],
                ]],
                ['id' => 'versions_form', 'type' => 'form', 'props' => [
                    'title' => 'Load versions for a project',
                    'submit' => 'Load versions',
                    'target' => 'route',
                    'route' => '',
                    'refresh_table' => 'versions',
                    'fields' => [
                        ['name' => 'project_id', 'label' => 'Project id', 'type' => 'text', 'required' => true, 'placeholder' => 'Paste a project id from search'],
                    ],
                ]],
                ['id' => 'versions', 'type' => 'table', 'props' => [
                    'route' => 'modrinth_versions',
                    'empty' => 'Load a project id to list versions.',
                    'columns' => [
                        ['key' => 'name', 'label' => 'Name'],
                        ['key' => 'version_number', 'label' => 'Version'],
                        ['key' => 'id', 'label' => 'Version id'],
                    ],
                    'search' => [
                        'enabled' => true,
                        'param' => 'project_id',
                        'placeholder' => 'Project id',
                    ],
                    'row_actions' => [[
                        'id' => 'install',
                        'label' => 'Install',
                        'route' => 'modrinth_install',
                        'confirm' => 'Install this version into /plugins?',
                        'map' => ['version_id' => 'id'],
                    ]],
                ]],
                ['id' => 'install_form', 'type' => 'form', 'props' => [
                    'title' => 'Install from URL',
                    'submit' => 'Install plugin',
                    'target' => 'route',
                    'route' => 'install',
                    'fields' => [
                        ['name' => 'url', 'label' => 'Jar URL', 'type' => 'text', 'required' => true, 'placeholder' => 'https://cdn.modrinth.com/data/…/….jar'],
                        ['name' => 'file_name', 'label' => 'File name (optional)', 'type' => 'text', 'required' => false, 'placeholder' => 'EssentialsX.jar'],
                    ],
                ]],
            ],
        ]];
        $spec['assets'] = ['css' => '', 'js' => ''];

        return $spec;
    }

    /**
     * @return array<string, mixed>
     */
    private static function restartAfterPullSpec(): array
    {
        $spec = self::base(
            'restartafterpull',
            'Restart After Pull',
            'Download a remote file into a server folder, then restart the server.'
        );
        $spec['subuser_permissions'] = [
            ['name' => 'pull.manage', 'display_name' => 'Pull and restart', 'description' => 'Pull files and restart this server.'],
        ];
        $spec['graphs'] = [[
            'id' => 'pull_restart',
            'name' => 'Pull then restart',
            'nodes' => [
                self::node('start', 'route_request', 0, 80),
                self::node('url', 'object_op', 220, 200, ['op' => 'get', 'key' => 'url']),
                self::node('name', 'object_op', 220, 280, ['op' => 'get', 'key' => 'file_name']),
                self::node('root', 'object_op', 220, 360, ['op' => 'get', 'key' => 'root']),
                self::node('pull', 'file_pull', 480, 80, ['root' => '/']),
                self::node('power', 'server_power', 720, 80, ['action' => 'restart']),
                self::node('done', 'json_response', 960, 80, ['message' => 'File pulled; restart requested', 'status' => 200]),
            ],
            'edges' => [
                self::edge('e1', 'start', 'pull'),
                self::edge('e2', 'start', 'url', 'body', 'object'),
                self::edge('e3', 'start', 'name', 'body', 'object'),
                self::edge('e4', 'start', 'root', 'body', 'object'),
                self::edge('e5', 'url', 'pull', 'value', 'url'),
                self::edge('e6', 'name', 'pull', 'value', 'file_name'),
                self::edge('e7', 'root', 'pull', 'value', 'root'),
                self::edge('e8', 'pull', 'power'),
                self::edge('e9', 'power', 'done'),
                self::edge('e10', 'pull', 'done', 'value', 'data'),
            ],
        ]];
        $spec['routes'] = [[
            'id' => 'pull',
            'area' => 'server',
            'method' => 'POST',
            'path' => 'pull-restart',
            'permission' => '',
            'subuser_permission' => 'pull.manage',
            'handler' => 'graph',
            'config' => ['graph_id' => 'pull_restart'],
        ]];
        $spec['pages'] = [[
            'id' => 'pull',
            'title' => 'Pull & restart',
            'area' => 'server',
            'path' => '/pull-restart',
            'icon' => 'refresh-cw',
            'description' => 'Pull a remote file then restart.',
            'group' => 'Tools',
            'blocks' => [
                ['id' => 'head', 'type' => 'heading', 'props' => ['text' => 'Pull file and restart', 'level' => 2]],
                ['id' => 'form', 'type' => 'form', 'props' => [
                    'title' => 'Download into the server',
                    'submit' => 'Pull & restart',
                    'target' => 'route',
                    'route' => 'pull',
                    'fields' => [
                        ['name' => 'url', 'label' => 'URL', 'type' => 'text', 'required' => true, 'placeholder' => 'https://…'],
                        ['name' => 'root', 'label' => 'Folder', 'type' => 'text', 'required' => false, 'placeholder' => '/plugins'],
                        ['name' => 'file_name', 'label' => 'File name', 'type' => 'text', 'required' => false, 'placeholder' => 'optional.jar'],
                    ],
                ]],
            ],
        ]];

        return $spec;
    }

    /**
     * @return array<string, mixed>
     */
    private static function modrinthBrowserSpec(): array
    {
        $spec = self::base(
            'modrinthbrowser',
            'Modrinth Browser',
            'Search Modrinth projects, inspect versions, and install jars into /plugins.'
        );
        $spec['subuser_permissions'] = [
            ['name' => 'modrinth.manage', 'display_name' => 'Browse Modrinth', 'description' => 'Search and install from Modrinth.'],
        ];
        $spec['graphs'] = [
            [
                'id' => 'search',
                'name' => 'Search',
                'nodes' => [
                    self::node('start', 'route_request', 0, 80),
                    self::node('q', 'object_op', 220, 200, ['op' => 'get', 'key' => 'query']),
                    self::node('search', 'modrinth_search', 440, 80),
                    self::node('done', 'json_response', 680, 80, ['message' => 'OK', 'status' => 200]),
                ],
                'edges' => [
                    self::edge('e1', 'start', 'search'),
                    self::edge('e2', 'start', 'q', 'query', 'object'),
                    self::edge('e3', 'start', 'q', 'body', 'object'),
                    self::edge('e4', 'q', 'search', 'value', 'query'),
                    self::edge('e5', 'search', 'done'),
                    self::edge('e6', 'search', 'done', 'value', 'data'),
                ],
            ],
            [
                'id' => 'versions',
                'name' => 'Versions',
                'nodes' => [
                    self::node('start', 'route_request', 0, 80),
                    self::node('pid', 'object_op', 220, 200, ['op' => 'get', 'key' => 'project_id']),
                    self::node('versions', 'modrinth_versions', 440, 80),
                    self::node('done', 'json_response', 680, 80, ['message' => 'OK', 'status' => 200]),
                ],
                'edges' => [
                    self::edge('e1', 'start', 'versions'),
                    self::edge('e2', 'start', 'pid', 'query', 'object'),
                    self::edge('e3', 'start', 'pid', 'body', 'object'),
                    self::edge('e4', 'pid', 'versions', 'value', 'project_id'),
                    self::edge('e5', 'versions', 'done'),
                    self::edge('e6', 'versions', 'done', 'value', 'data'),
                ],
            ],
            [
                'id' => 'install',
                'name' => 'Install',
                'nodes' => [
                    self::node('start', 'route_request', 0, 80),
                    self::node('vid', 'object_op', 220, 200, ['op' => 'get', 'key' => 'version_id']),
                    self::node('install', 'modrinth_install', 440, 80, ['root' => '/plugins']),
                    self::node('done', 'json_response', 680, 80, ['message' => 'Install started', 'status' => 200]),
                ],
                'edges' => [
                    self::edge('e1', 'start', 'install'),
                    self::edge('e2', 'start', 'vid', 'body', 'object'),
                    self::edge('e3', 'vid', 'install', 'value', 'version_id'),
                    self::edge('e4', 'install', 'done'),
                    self::edge('e5', 'install', 'done', 'value', 'data'),
                ],
            ],
        ];
        $spec['routes'] = [
            [
                'id' => 'search',
                'area' => 'server',
                'method' => 'GET',
                'path' => 'search',
                'permission' => '',
                'subuser_permission' => 'modrinth.manage',
                'handler' => 'graph',
                'config' => ['graph_id' => 'search'],
            ],
            [
                'id' => 'versions',
                'area' => 'server',
                'method' => 'GET',
                'path' => 'versions',
                'permission' => '',
                'subuser_permission' => 'modrinth.manage',
                'handler' => 'graph',
                'config' => ['graph_id' => 'versions'],
            ],
            [
                'id' => 'install',
                'area' => 'server',
                'method' => 'POST',
                'path' => 'install',
                'permission' => '',
                'subuser_permission' => 'modrinth.manage',
                'handler' => 'graph',
                'config' => ['graph_id' => 'install'],
            ],
        ];
        $spec['pages'] = [[
            'id' => 'browser',
            'title' => 'Modrinth',
            'area' => 'server',
            'path' => '/modrinth',
            'icon' => 'search',
            'description' => 'Browse and install from Modrinth.',
            'group' => 'Tools',
            'blocks' => [
                ['id' => 'head', 'type' => 'heading', 'props' => ['text' => 'Modrinth browser', 'level' => 2]],
                ['id' => 'help', 'type' => 'text', 'props' => [
                    'text' => 'Search projects, paste a project id to load versions, then press Install on a row.',
                ]],
                ['id' => 'results', 'type' => 'table', 'props' => [
                    'route' => 'search',
                    'empty' => 'Search to list Modrinth plugins.',
                    'columns' => [
                        ['key' => 'title', 'label' => 'Name'],
                        ['key' => 'id', 'label' => 'Project id'],
                        ['key' => 'downloads', 'label' => 'Downloads'],
                    ],
                    'search' => [
                        'enabled' => true,
                        'param' => 'query',
                        'placeholder' => 'LuckPerms',
                    ],
                ]],
                ['id' => 'versions_form', 'type' => 'form', 'props' => [
                    'title' => 'Load versions',
                    'submit' => 'Load versions',
                    'target' => 'route',
                    'route' => '',
                    'refresh_table' => 'versions',
                    'fields' => [
                        ['name' => 'project_id', 'label' => 'Project id', 'type' => 'text', 'required' => true],
                    ],
                ]],
                ['id' => 'versions', 'type' => 'table', 'props' => [
                    'route' => 'versions',
                    'empty' => 'No versions loaded yet.',
                    'columns' => [
                        ['key' => 'name', 'label' => 'Name'],
                        ['key' => 'version_number', 'label' => 'Version'],
                        ['key' => 'id', 'label' => 'Version id'],
                    ],
                    'search' => [
                        'enabled' => true,
                        'param' => 'project_id',
                        'placeholder' => 'Project id',
                    ],
                    'row_actions' => [[
                        'id' => 'install',
                        'label' => 'Install',
                        'route' => 'install',
                        'confirm' => 'Install this version into /plugins?',
                        'map' => ['version_id' => 'id'],
                    ]],
                ]],
            ],
        ]];

        return $spec;
    }

    /**
     * @return array<string, mixed>
     */
    private static function backupOnScheduleSpec(): array
    {
        $spec = self::base(
            'backuponschedule',
            'Backup On Schedule',
            'Create a Wings backup now, or register a simple server schedule.'
        );
        $spec['subuser_permissions'] = [
            ['name' => 'backup.manage', 'display_name' => 'Manage backups', 'description' => 'Create backups and schedules.'],
        ];
        $spec['graphs'] = [
            [
                'id' => 'create_backup',
                'name' => 'Create backup',
                'nodes' => [
                    self::node('start', 'route_request', 0, 80),
                    self::node('name', 'object_op', 220, 200, ['op' => 'get', 'key' => 'name']),
                    self::node('backup', 'backup_create', 440, 80, ['name' => 'studio-backup']),
                    self::node('done', 'json_response', 680, 80, ['message' => 'Backup requested', 'status' => 200]),
                ],
                'edges' => [
                    self::edge('e1', 'start', 'backup'),
                    self::edge('e2', 'start', 'name', 'body', 'object'),
                    self::edge('e3', 'name', 'backup', 'value', 'name'),
                    self::edge('e4', 'backup', 'done'),
                    self::edge('e5', 'backup', 'done', 'value', 'data'),
                ],
            ],
            [
                'id' => 'create_schedule',
                'name' => 'Create schedule',
                'nodes' => [
                    self::node('start', 'route_request', 0, 80),
                    self::node('name', 'object_op', 220, 200, ['op' => 'get', 'key' => 'name']),
                    self::node('cron', 'object_op', 220, 280, ['op' => 'get', 'key' => 'cron']),
                    self::node('sched', 'schedule_create', 440, 80, ['name' => 'Nightly backup', 'cron' => '0 3 * * *']),
                    self::node('done', 'json_response', 680, 80, ['message' => 'Schedule created', 'status' => 200]),
                ],
                'edges' => [
                    self::edge('e1', 'start', 'sched'),
                    self::edge('e2', 'start', 'name', 'body', 'object'),
                    self::edge('e3', 'start', 'cron', 'body', 'object'),
                    self::edge('e4', 'name', 'sched', 'value', 'name'),
                    self::edge('e5', 'cron', 'sched', 'value', 'cron'),
                    self::edge('e6', 'sched', 'done'),
                    self::edge('e7', 'sched', 'done', 'value', 'data'),
                ],
            ],
            [
                'id' => 'list_schedules',
                'name' => 'List schedules',
                'nodes' => [
                    self::node('start', 'route_request', 0, 80),
                    self::node('list', 'schedule_list', 220, 80),
                    self::node('done', 'json_response', 440, 80, ['message' => 'OK', 'status' => 200]),
                ],
                'edges' => [
                    self::edge('e1', 'start', 'list'),
                    self::edge('e2', 'list', 'done'),
                    self::edge('e3', 'list', 'done', 'value', 'data'),
                ],
            ],
        ];
        $spec['routes'] = [
            [
                'id' => 'backup',
                'area' => 'server',
                'method' => 'POST',
                'path' => 'backup',
                'permission' => '',
                'subuser_permission' => 'backup.manage',
                'handler' => 'graph',
                'config' => ['graph_id' => 'create_backup'],
            ],
            [
                'id' => 'schedule',
                'area' => 'server',
                'method' => 'POST',
                'path' => 'schedule',
                'permission' => '',
                'subuser_permission' => 'backup.manage',
                'handler' => 'graph',
                'config' => ['graph_id' => 'create_schedule'],
            ],
            [
                'id' => 'schedules',
                'area' => 'server',
                'method' => 'GET',
                'path' => 'schedules',
                'permission' => '',
                'subuser_permission' => 'backup.manage',
                'handler' => 'graph',
                'config' => ['graph_id' => 'list_schedules'],
            ],
        ];
        $spec['pages'] = [[
            'id' => 'backups',
            'title' => 'Backups',
            'area' => 'server',
            'path' => '/studio-backups',
            'icon' => 'archive',
            'description' => 'Create backups and schedules.',
            'group' => 'Tools',
            'blocks' => [
                ['id' => 'head', 'type' => 'heading', 'props' => ['text' => 'Backup on schedule', 'level' => 2]],
                ['id' => 'list', 'type' => 'table', 'props' => [
                    'route' => 'schedules',
                    'field' => '',
                    'empty' => 'No schedules yet.',
                    'columns' => [
                        ['key' => 'name', 'label' => 'Name'],
                        ['key' => 'cron', 'label' => 'Cron'],
                    ],
                ]],
                ['id' => 'backup', 'type' => 'form', 'props' => [
                    'title' => 'Create backup now',
                    'submit' => 'Backup',
                    'target' => 'route',
                    'route' => 'backup',
                    'fields' => [
                        ['name' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => false, 'placeholder' => 'studio-backup'],
                    ],
                ]],
                ['id' => 'schedule', 'type' => 'form', 'props' => [
                    'title' => 'Create schedule',
                    'submit' => 'Schedule',
                    'target' => 'route',
                    'route' => 'schedule',
                    'fields' => [
                        ['name' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => true, 'placeholder' => 'Nightly backup'],
                        ['name' => 'cron', 'label' => 'Cron', 'type' => 'text', 'required' => true, 'placeholder' => '0 3 * * *'],
                    ],
                ]],
            ],
        ]];

        return $spec;
    }

    /**
     * @return array<string, mixed>
     */
    private static function powerGuardSpec(): array
    {
        $spec = self::base(
            'powerguard',
            'Power Guard',
            'Ask for confirmation before dangerous server power actions (kill by default).'
        );
        $spec['power_actions'] = [[
            'id' => 'confirm_kill',
            'target' => 'fp:server:power',
            'when' => 'kill',
            'cancel_message' => 'Really kill this server? Unsaved progress may be lost.',
        ]];
        $spec['pages'] = [[
            'id' => 'about',
            'title' => 'Power guard',
            'area' => 'admin',
            'path' => '/power-guard',
            'icon' => 'shield',
            'description' => 'Confirms kill via Power SDK.',
            'group' => 'Examples',
            'blocks' => [
                ['id' => 'head', 'type' => 'heading', 'props' => ['text' => 'Power guard', 'level' => 1]],
                ['id' => 'help', 'type' => 'text', 'props' => [
                    'text' => 'Architecture → Power SDK guards registers a FeatherPanel action on fp:server:power. When the action matches "kill", the browser asks for confirmation before continuing.',
                ]],
                ['id' => 'alert', 'type' => 'alert', 'props' => [
                    'tone' => 'info',
                    'title' => 'Try it',
                    'text' => 'Install this plugin, open a server, and press Kill — you should see a confirm dialog.',
                ]],
            ],
        ]];
        $spec['assets'] = ['css' => '', 'js' => ''];

        return $spec;
    }

    /**
     * @return array<string, mixed>
     */
    private static function mcPluginManagerSpec(): array
    {
        $spec = self::base(
            'mcpluginmgr',
            'Minecraft Plugin Manager',
            'Browse Modrinth (and provider hooks), install jars, track installs in a DB table, and check for updates.'
        );
        $spec['frontend'] = ['mode' => 'react'];
        $spec['meta']['icon'] = 'package';
        $spec['settings'] = [
            [
                'name' => 'install_root',
                'display_name' => 'Install folder',
                'type' => 'text',
                'description' => 'Server folder for jars.',
                'required' => true,
                'default' => '/plugins',
                'scope' => 'server',
                'options' => [],
                'validation' => [],
            ],
            [
                'name' => 'curseforge_api_key',
                'display_name' => 'CurseForge API key',
                'type' => 'secret',
                'description' => 'Optional. Required only when provider=curseforge.',
                'required' => false,
                'default' => '',
                'scope' => 'global',
                'options' => [],
                'validation' => [],
            ],
            [
                'name' => 'restart_after_install',
                'display_name' => 'Restart after install',
                'type' => 'boolean',
                'description' => 'Restart the server after a successful install.',
                'required' => false,
                'default' => 'false',
                'scope' => 'server',
                'options' => [],
                'validation' => [],
            ],
        ];
        $spec['subuser_permissions'] = [
            ['name' => 'plugins.manage', 'display_name' => 'Manage plugins', 'description' => 'Browse, install, update and delete plugins.'],
        ];
        $spec['tables'] = [[
            'name' => 'installed_plugins',
            'timestamps' => true,
            'columns' => [
                ['name' => 'plugin_id', 'type' => 'varchar', 'length' => 191, 'nullable' => false],
                ['name' => 'provider', 'type' => 'varchar', 'length' => 32, 'nullable' => false],
                ['name' => 'plugin_name', 'type' => 'varchar', 'length' => 191, 'nullable' => false],
                ['name' => 'version_id', 'type' => 'varchar', 'length' => 191, 'nullable' => false],
                ['name' => 'version_name', 'type' => 'varchar', 'length' => 191, 'nullable' => false],
                ['name' => 'file_path', 'type' => 'varchar', 'length' => 255, 'nullable' => false],
                ['name' => 'update_version_id', 'type' => 'varchar', 'length' => 191, 'nullable' => true],
                ['name' => 'update_version_name', 'type' => 'varchar', 'length' => 191, 'nullable' => true],
            ],
        ]];
        $spec['graphs'] = [
            [
                'id' => 'search',
                'name' => 'Search marketplace',
                'nodes' => [
                    self::node('start', 'route_request', 0, 80),
                    self::node('q', 'object_op', 200, 200, ['op' => 'get', 'key' => 'query']),
                    self::node('page', 'object_op', 200, 280, ['op' => 'get', 'key' => 'page']),
                    self::node('size', 'object_op', 200, 360, ['op' => 'get', 'key' => 'page_size']),
                    self::node('loader', 'object_op', 200, 440, ['op' => 'get', 'key' => 'loader']),
                    self::node('mc', 'object_op', 200, 520, ['op' => 'get', 'key' => 'game_version']),
                    self::node('search', 'modrinth_search', 460, 80),
                    self::node('done', 'json_response', 700, 80, ['message' => 'OK', 'status' => 200]),
                ],
                'edges' => [
                    self::edge('e1', 'start', 'search'),
                    self::edge('e2', 'start', 'q', 'query', 'object'),
                    self::edge('e3', 'start', 'page', 'query', 'object'),
                    self::edge('e4', 'start', 'size', 'query', 'object'),
                    self::edge('e5', 'start', 'loader', 'query', 'object'),
                    self::edge('e6', 'start', 'mc', 'query', 'object'),
                    self::edge('e7', 'q', 'search', 'value', 'query'),
                    self::edge('e8', 'page', 'search', 'value', 'page'),
                    self::edge('e9', 'size', 'search', 'value', 'page_size'),
                    self::edge('e10', 'loader', 'search', 'value', 'loader'),
                    self::edge('e11', 'mc', 'search', 'value', 'game_version'),
                    self::edge('e12', 'search', 'done'),
                    self::edge('e13', 'search', 'done', 'value', 'data'),
                ],
            ],
            [
                'id' => 'versions',
                'name' => 'Versions',
                'nodes' => [
                    self::node('start', 'route_request', 0, 80),
                    self::node('pid', 'object_op', 220, 200, ['op' => 'get', 'key' => 'project_id']),
                    self::node('loader', 'object_op', 220, 280, ['op' => 'get', 'key' => 'loader']),
                    self::node('mc', 'object_op', 220, 360, ['op' => 'get', 'key' => 'game_version']),
                    self::node('versions', 'modrinth_versions', 440, 80),
                    self::node('done', 'json_response', 680, 80, ['message' => 'OK', 'status' => 200]),
                ],
                'edges' => [
                    self::edge('e1', 'start', 'versions'),
                    self::edge('e2', 'start', 'pid', 'query', 'object'),
                    self::edge('e3', 'start', 'loader', 'query', 'object'),
                    self::edge('e4', 'start', 'mc', 'query', 'object'),
                    self::edge('e5', 'pid', 'versions', 'value', 'project_id'),
                    self::edge('e6', 'loader', 'versions', 'value', 'loader'),
                    self::edge('e7', 'mc', 'versions', 'value', 'game_version'),
                    self::edge('e8', 'versions', 'done'),
                    self::edge('e9', 'versions', 'done', 'value', 'data'),
                ],
            ],
            [
                'id' => 'install',
                'name' => 'Install version',
                'nodes' => [
                    self::node('start', 'route_request', 0, 80),
                    self::node('vid', 'object_op', 200, 200, ['op' => 'get', 'key' => 'version_id']),
                    self::node('root', 'settings_read', 200, 280, ['key' => 'install_root']),
                    self::node('install', 'modrinth_install', 420, 80, ['root' => '/plugins']),
                    self::node('record', 'custom_php', 640, 80, [
                        'code' => self::mcRecordInstallCode(),
                    ]),
                    self::node('done', 'json_response', 880, 80, ['message' => 'Installed', 'status' => 200]),
                ],
                'edges' => [
                    self::edge('e1', 'start', 'install'),
                    self::edge('e2', 'start', 'vid', 'body', 'object'),
                    self::edge('e3', 'vid', 'install', 'value', 'version_id'),
                    self::edge('e4', 'root', 'install', 'value', 'root'),
                    self::edge('e5', 'install', 'record'),
                    self::edge('e6', 'install', 'record', 'value', 'input'),
                    self::edge('e8', 'record', 'done'),
                    self::edge('e9', 'record', 'done', 'value', 'data'),
                ],
            ],
            [
                'id' => 'installed',
                'name' => 'List installed',
                'nodes' => [
                    self::node('start', 'route_request', 0, 80),
                    self::node('list', 'db_list', 220, 80, ['table' => 'installed_plugins', 'limit' => 200]),
                    self::node('done', 'json_response', 440, 80, ['message' => 'OK', 'status' => 200]),
                ],
                'edges' => [
                    self::edge('e1', 'start', 'done'),
                    self::edge('e2', 'list', 'done', 'value', 'data'),
                ],
            ],
            [
                'id' => 'delete_installed',
                'name' => 'Delete installed',
                'nodes' => [
                    self::node('start', 'route_request', 0, 80),
                    self::node('code', 'custom_php', 240, 80, ['code' => self::mcDeleteInstalledCode()]),
                    self::node('done', 'json_response', 480, 80, ['message' => 'Deleted', 'status' => 200]),
                ],
                'edges' => [
                    self::edge('e1', 'start', 'code'),
                    self::edge('e2', 'start', 'code', 'body', 'input'),
                    self::edge('e3', 'code', 'done'),
                    self::edge('e4', 'code', 'done', 'value', 'data'),
                ],
            ],
            [
                'id' => 'check_updates',
                'name' => 'Check updates',
                'nodes' => [
                    self::node('start', 'route_request', 0, 80),
                    self::node('code', 'custom_php', 240, 80, ['code' => self::mcCheckUpdatesCode()]),
                    self::node('done', 'json_response', 480, 80, ['message' => 'OK', 'status' => 200]),
                ],
                'edges' => [
                    self::edge('e1', 'start', 'code'),
                    self::edge('e2', 'code', 'done'),
                    self::edge('e3', 'code', 'done', 'value', 'data'),
                ],
            ],
            [
                'id' => 'apply_update',
                'name' => 'Apply update',
                'nodes' => [
                    self::node('start', 'route_request', 0, 80),
                    self::node('vid', 'object_op', 200, 200, ['op' => 'get', 'key' => 'version_id']),
                    self::node('root', 'settings_read', 200, 280, ['key' => 'install_root']),
                    self::node('install', 'modrinth_install', 420, 80, ['root' => '/plugins']),
                    self::node('record', 'custom_php', 640, 80, ['code' => self::mcApplyUpdateCode()]),
                    self::node('done', 'json_response', 880, 80, ['message' => 'Updated', 'status' => 200]),
                ],
                'edges' => [
                    self::edge('e1', 'start', 'install'),
                    self::edge('e2', 'start', 'vid', 'body', 'object'),
                    self::edge('e3', 'vid', 'install', 'value', 'version_id'),
                    self::edge('e4', 'root', 'install', 'value', 'root'),
                    self::edge('e5', 'install', 'record'),
                    self::edge('e6', 'install', 'record', 'value', 'input'),
                    self::edge('e7', 'record', 'done'),
                    self::edge('e8', 'record', 'done', 'value', 'data'),
                ],
            ],
        ];
        $spec['routes'] = [
            self::serverGraphRoute('search', 'GET', 'search', 'search'),
            self::serverGraphRoute('versions', 'GET', 'versions', 'versions'),
            self::serverGraphRoute('install', 'POST', 'install', 'install'),
            self::serverGraphRoute('installed', 'GET', 'installed', 'installed'),
            self::serverGraphRoute('delete_installed', 'POST', 'delete', 'delete_installed'),
            self::serverGraphRoute('check_updates', 'POST', 'check-updates', 'check_updates'),
            self::serverGraphRoute('apply_update', 'POST', 'update', 'apply_update'),
        ];
        $spec['pages'] = [[
            'id' => 'manager',
            'title' => 'Plugin Manager',
            'area' => 'server',
            'path' => '/plugin-manager',
            'icon' => 'package',
            'description' => 'Browse and manage Minecraft plugins.',
            'group' => 'Tools',
            'blocks' => [
                ['id' => 'head', 'type' => 'heading', 'props' => ['text' => 'Minecraft Plugin Manager', 'level' => 1]],
                ['id' => 'intro', 'type' => 'text', 'props' => [
                    'text' => 'Browse Modrinth with filters, pick a version to install, and track installs with update checks. CurseForge uses the API key setting when you extend the provider switch.',
                ]],
                [
                    'id' => 'main_tabs',
                    'type' => 'tabs',
                    'props' => [
                        'tabs' => [
                            ['id' => 'browse', 'label' => 'Browse'],
                            ['id' => 'installed', 'label' => 'Installed'],
                        ],
                    ],
                    'children' => [
                        [
                            ['id' => 'filters', 'type' => 'filter_bar', 'props' => [
                                'target_table' => 'results',
                                'submit' => 'Search',
                                'fields' => [
                                    ['name' => 'provider', 'label' => 'Provider', 'type' => 'select', 'options' => ['modrinth', 'curseforge', 'hangar', 'polymart', 'spigotmc']],
                                    ['name' => 'query', 'label' => 'Search', 'type' => 'text', 'placeholder' => 'LuckPerms'],
                                    ['name' => 'loader', 'label' => 'Loader', 'type' => 'select', 'options' => ['paper', 'spigot', 'purpur', 'folia', 'velocity', 'bungeecord']],
                                    ['name' => 'game_version', 'label' => 'MC version', 'type' => 'text', 'placeholder' => '1.21.1'],
                                    ['name' => 'page_size', 'label' => 'Page size', 'type' => 'select', 'options' => ['10', '25', '50']],
                                ],
                            ]],
                            ['id' => 'results', 'type' => 'data_table', 'props' => [
                                'route' => 'search',
                                'icon_key' => 'icon_url',
                                'pagination' => true,
                                'detail_panel' => 'picker',
                                'empty' => 'Search for plugins to get started.',
                                'columns' => [
                                    ['key' => 'name', 'label' => 'Name'],
                                    ['key' => 'description', 'label' => 'Description'],
                                    ['key' => 'downloads', 'label' => 'Downloads'],
                                ],
                            ]],
                            ['id' => 'picker', 'type' => 'detail_panel', 'props' => [
                                'title' => 'Install',
                                'versions_route' => 'versions',
                                'install_route' => 'install',
                                'map' => ['project_id' => 'id'],
                                'version_id_key' => 'id',
                                'version_label_key' => 'name',
                                'install_map' => ['version_id' => 'id'],
                                'install_label' => 'Install',
                                'empty' => 'Select a plugin to choose a version.',
                            ]],
                        ],
                        [
                            ['id' => 'installed_table', 'type' => 'data_table', 'props' => [
                                'route' => 'installed',
                                'pagination' => false,
                                'empty' => 'No tracked installs yet.',
                                'columns' => [
                                    ['key' => 'plugin_name', 'label' => 'Plugin'],
                                    ['key' => 'provider', 'label' => 'Provider'],
                                    ['key' => 'version_name', 'label' => 'Version'],
                                    ['key' => 'update_version_name', 'label' => 'Update'],
                                ],
                                'row_actions' => [
                                    [
                                        'id' => 'update',
                                        'label' => 'Update',
                                        'route' => 'apply_update',
                                        'confirm' => 'Install the newer version?',
                                        'map' => ['id' => 'id', 'version_id' => 'update_version_id'],
                                    ],
                                    [
                                        'id' => 'delete',
                                        'label' => 'Delete',
                                        'route' => 'delete_installed',
                                        'confirm' => 'Delete this plugin from disk and the install log?',
                                        'map' => ['id' => 'id'],
                                    ],
                                ],
                            ]],
                            ['id' => 'upd_hint', 'type' => 'alert', 'props' => [
                                'title' => 'Updates',
                                'text' => 'Check for updates to fill the Update column, then use Update on a row.',
                            ]],
                            ['id' => 'check', 'type' => 'button', 'props' => [
                                'label' => 'Check for updates',
                                'variant' => 'outline',
                                'action' => 'route',
                                'route' => 'check_updates',
                                'message' => 'Update check finished',
                                'refresh_table' => 'installed_table',
                            ]],
                        ],
                    ],
                ],
            ],
        ]];
        $spec['assets'] = ['css' => '', 'js' => ''];

        return $spec;
    }

    /**
     * @return array<string, mixed>
     */
    private static function serverGraphRoute(string $id, string $method, string $path, string $graphId): array
    {
        return [
            'id' => $id,
            'area' => 'server',
            'method' => $method,
            'path' => $path,
            'permission' => '',
            'subuser_permission' => 'plugins.manage',
            'handler' => 'graph',
            'config' => ['graph_id' => $graphId],
        ];
    }

    private static function mcRecordInstallCode(): string
    {
        return <<<'PHP'
$pull = is_array($input) ? $input : [];
$request = $ctx['request'] ?? null;
$body = [];
if ($request instanceof \Symfony\Component\HttpFoundation\Request) {
    $decoded = json_decode((string) $request->getContent(), true);
    $body = is_array($decoded) ? $decoded : $request->request->all();
}
$pluginId = (string) ($body['plugin_id'] ?? '');
$provider = (string) ($body['provider'] ?? 'modrinth');
$name = (string) ($body['plugin_name'] ?? $pluginId);
$versionId = (string) ($body['version_id'] ?? ($pull['version_id'] ?? ''));
$versionName = (string) ($body['version_name'] ?? $versionId);
$file = (string) ($pull['file_name'] ?? ($body['file_name'] ?? ''));
$root = (string) ($pull['root'] ?? ($body['root'] ?? '/plugins'));
$path = rtrim($root, '/') . '/' . ltrim($file, '/');
if ($pluginId === '' || $versionId === '') {
    return ['recorded' => false, 'reason' => 'missing ids', 'pull' => $pull];
}
$model = 'App\\Addons\\' . $plugin . '\\Chat\\InstalledPlugins';
if (!class_exists($model)) {
    return ['recorded' => false, 'reason' => 'model missing', 'pull' => $pull];
}
$id = $model::create([
    'plugin_id' => $pluginId,
    'provider' => $provider,
    'plugin_name' => $name,
    'version_id' => $versionId,
    'version_name' => $versionName,
    'file_path' => $path,
    'update_version_id' => null,
    'update_version_name' => null,
]);
return ['recorded' => true, 'id' => $id, 'file_path' => $path, 'pull' => $pull];
PHP;
    }

    private static function mcDeleteInstalledCode(): string
    {
        return <<<'PHP'
$body = is_array($input) ? $input : [];
$id = (int) ($body['id'] ?? 0);
$model = 'App\\Addons\\' . $plugin . '\\Chat\\InstalledPlugins';
if ($id < 1 || !class_exists($model)) {
    throw new RuntimeException('Installed plugin not found.');
}
$row = $model::getById($id);
if (!$row) {
    throw new RuntimeException('Installed plugin not found.');
}
$file = basename((string) ($row['file_path'] ?? ''));
$root = dirname((string) ($row['file_path'] ?? '/plugins/x'));
if ($file !== '' && $server) {
    // Best-effort Wings delete via graph helper is unavailable here; leave file if Wings fails.
    try {
        $node = \App\Chat\Node::getNodeById((int) ($server['node_id'] ?? 0));
        if ($node) {
            \App\Services\Wings\Wings::fromNode($node, 30)->getServer()->deleteFiles((string) $server['uuid'], $root === '.' ? '/plugins' : $root, [$file]);
        }
    } catch (\Throwable $e) {
    }
}
$model::delete($id);
return ['deleted' => true, 'id' => $id, 'file' => $file];
PHP;
    }

    private static function mcCheckUpdatesCode(): string
    {
        return <<<'PHP'
$model = 'App\\Addons\\' . $plugin . '\\Chat\\InstalledPlugins';
if (!class_exists($model)) {
    return ['updates' => 0, 'rows' => []];
}
$rows = $model::getAll(200);
$updates = 0;
foreach ($rows as $row) {
    if (($row['provider'] ?? '') !== 'modrinth') {
        continue;
    }
    $projectId = (string) ($row['plugin_id'] ?? '');
    if ($projectId === '') {
        continue;
    }
    try {
        $ch = curl_init('https://api.modrinth.com/v2/project/' . rawurlencode($projectId) . '/version');
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_HTTPHEADER => ['Accept: application/json', 'User-Agent: FeatherPanel-Studio']]);
        $raw = curl_exec($ch);
        curl_close($ch);
        $versions = json_decode((string) $raw, true);
        if (!is_array($versions) || !isset($versions[0]) || !is_array($versions[0])) {
            continue;
        }
        $latest = $versions[0];
        $latestId = (string) ($latest['id'] ?? '');
        $latestName = (string) ($latest['name'] ?? ($latest['version_number'] ?? $latestId));
        if ($latestId !== '' && $latestId !== (string) ($row['version_id'] ?? '')) {
            $model::update((int) $row['id'], [
                'update_version_id' => $latestId,
                'update_version_name' => $latestName,
            ]);
            $updates++;
        } else {
            $model::update((int) $row['id'], [
                'update_version_id' => null,
                'update_version_name' => null,
            ]);
        }
    } catch (\Throwable $e) {
    }
}
return ['updates' => $updates, 'rows' => $model::getAll(200)];
PHP;
    }

    private static function mcApplyUpdateCode(): string
    {
        return <<<'PHP'
$pull = is_array($input) ? $input : [];
$request = $ctx['request'] ?? null;
$body = [];
if ($request instanceof \Symfony\Component\HttpFoundation\Request) {
    $decoded = json_decode((string) $request->getContent(), true);
    $body = is_array($decoded) ? $decoded : $request->request->all();
}
$id = (int) ($body['id'] ?? 0);
$versionId = (string) ($body['version_id'] ?? ($pull['version_id'] ?? ''));
$model = 'App\\Addons\\' . $plugin . '\\Chat\\InstalledPlugins';
if ($id < 1 || $versionId === '' || !class_exists($model)) {
    throw new RuntimeException('Update target missing.');
}
$row = $model::getById($id);
if (!$row) {
    throw new RuntimeException('Installed plugin not found.');
}
$oldFile = basename((string) ($row['file_path'] ?? ''));
$oldRoot = dirname((string) ($row['file_path'] ?? '/plugins/x'));
if ($oldRoot === '.' || $oldRoot === '') {
    $oldRoot = '/plugins';
}
$newFile = (string) ($pull['file_name'] ?? '');
$newRoot = (string) ($pull['root'] ?? $oldRoot);
$path = rtrim($newRoot, '/') . '/' . ltrim($newFile !== '' ? $newFile : $oldFile, '/');
$versionName = (string) ($body['version_name'] ?? ($pull['version_name'] ?? $versionId));
if ($oldFile !== '' && $newFile !== '' && $oldFile !== $newFile && $server) {
    try {
        $node = \App\Chat\Node::getNodeById((int) ($server['node_id'] ?? 0));
        if ($node) {
            \App\Services\Wings\Wings::fromNode($node, 30)->getServer()->deleteFiles((string) $server['uuid'], $oldRoot, [$oldFile]);
        }
    } catch (\Throwable $e) {
    }
}
$model::update($id, [
    'version_id' => $versionId,
    'version_name' => $versionName,
    'file_path' => $path,
    'update_version_id' => null,
    'update_version_name' => null,
]);
return ['updated' => true, 'id' => $id, 'version_id' => $versionId, 'file_path' => $path, 'pull' => $pull];
PHP;
    }

    /**
     * @return array<string, mixed>
     */
    private static function cliCronToolkitSpec(): array
    {
        $spec = self::base(
            'clicron',
            'CLI + Cron Toolkit',
            'Print plugin table rows from php fuse, and log a heartbeat on a cron tick.'
        );
        $spec['meta']['icon'] = 'terminal';
        $spec['tables'] = [[
            'name' => 'items',
            'timestamps' => true,
            'columns' => [
                ['name' => 'name', 'type' => 'varchar', 'length' => 191, 'nullable' => false],
                ['name' => 'status', 'type' => 'varchar', 'length' => 32, 'nullable' => false],
            ],
        ]];
        $spec['graphs'] = [
            [
                'id' => 'cli_list',
                'name' => 'CLI list items',
                'nodes' => [
                    self::node('start', 'cli_start', 0, 80),
                    self::node('list', 'db_list', 220, 200, ['table' => 'items', 'limit' => 50]),
                    self::node('table', 'cli_table', 440, 80, [
                        'title' => 'Items',
                        'columns' => 'id, name, status',
                    ]),
                    self::node('done', 'cli_message', 680, 80, [
                        'text' => 'Done. Tip: php fuse items',
                        'color' => 'a',
                    ]),
                ],
                'edges' => [
                    self::edge('e1', 'start', 'table'),
                    self::edge('e2', 'list', 'table', 'value', 'rows'),
                    self::edge('e3', 'table', 'done'),
                ],
            ],
            [
                'id' => 'cron_heartbeat',
                'name' => 'Cron heartbeat',
                'nodes' => [
                    self::node('start', 'cron_tick', 0, 80),
                    self::node('log', 'log', 280, 80, ['message' => 'CLI+cron toolkit tick']),
                ],
                'edges' => [
                    self::edge('e1', 'start', 'log'),
                ],
            ],
        ];
        $spec['crons'] = [[
            'id' => 'heartbeat',
            'interval' => '1H',
            'description' => 'Log a heartbeat once an hour via cron_tick graph.',
            'action' => 'graph',
            'message' => '',
            'code' => '',
            'graph_id' => 'cron_heartbeat',
        ]];
        $spec['commands'] = [[
            'id' => 'items',
            'name' => 'items',
            'description' => 'List plugin items as a fuse terminal table.',
            'action' => 'graph',
            'code' => '',
            'graph_id' => 'cli_list',
        ]];
        $spec['pages'] = [[
            'id' => 'about',
            'title' => 'CLI + Cron',
            'area' => 'admin',
            'path' => '/cli-cron',
            'icon' => 'terminal',
            'description' => 'How to run the fuse command and cron graph.',
            'group' => 'Tools',
            'blocks' => [
                ['id' => 'h', 'type' => 'heading', 'props' => ['text' => 'CLI + cron toolkit', 'level' => 1]],
                ['id' => 't', 'type' => 'text', 'props' => [
                    'text' => 'Run php fuse items to print the items table. Cron heartbeat uses a logic graph with cron_tick → log. Add rows via SQL/migrations or extend with db_insert graphs.',
                ]],
            ],
        ]];

        return $spec;
    }

    /**
     * @return array<string, mixed>
     */
    private static function powerOnCommandSpec(): array
    {
        $spec = self::base(
            'poweroncmd',
            'Power On Command',
            'When a server is started from the panel, send a console command automatically.'
        );
        $spec['settings'] = [
            [
                'name' => 'command',
                'display_name' => 'Console command',
                'type' => 'text',
                'description' => 'Sent to the server console after Start (power action = start).',
                'required' => true,
                'default' => 'say Hello from FeatherPanel plugin',
                'scope' => 'global',
                'options' => [],
                'validation' => [],
            ],
            [
                'name' => 'enabled',
                'display_name' => 'Enabled',
                'type' => 'boolean',
                'description' => 'Run the command when Start is pressed.',
                'required' => false,
                'default' => 'true',
                'scope' => 'global',
                'options' => [],
                'validation' => [],
            ],
        ];
        $spec['permissions'] = [
            ['name' => 'manage', 'display_name' => 'Manage power-on command', 'description' => 'Change the auto command settings.'],
        ];
        $spec['graphs'] = [[
            'id' => 'on_power',
            'name' => 'On power action',
            'nodes' => [
                self::node('start', 'panel_event', 0, 100, ['event' => 'featherpanel:server:power:action']),
                self::node('note', 'comment', 0, 220, [
                    'text' => 'Listens for featherpanel:server:power:action. Only continues when action is start.',
                ]),
                self::node('action', 'object_op', 220, 220, ['op' => 'get', 'key' => 'action']),
                self::node('want', 'literal', 220, 320, ['kind' => 'string', 'value' => 'start']),
                self::node('match', 'compare', 420, 220, ['op' => 'eq']),
                self::node('gate', 'branch', 620, 100),
                self::node('enabled', 'settings_read', 620, 240, ['key' => 'enabled']),
                self::node('true', 'literal', 620, 320, ['kind' => 'string', 'value' => 'true']),
                self::node('enabled_ok', 'compare', 820, 240, ['op' => 'eq']),
                self::node('enabled_gate', 'branch', 1020, 100),
                self::node('cmd', 'settings_read', 1020, 240, ['key' => 'command']),
                self::node('send', 'console', 1220, 100),
                self::node('skip', 'return_value', 820, 20),
            ],
            'edges' => [
                self::edge('e1', 'start', 'gate'),
                self::edge('e2', 'start', 'action', 'payload', 'object'),
                self::edge('e3', 'action', 'match', 'value', 'a'),
                self::edge('e4', 'want', 'match', 'value', 'b'),
                self::edge('e5', 'match', 'gate', 'value', 'condition'),
                self::edge('e6', 'gate', 'skip', 'false', 'exec'),
                self::edge('e7', 'gate', 'enabled_gate', 'true', 'exec'),
                self::edge('e8', 'enabled', 'enabled_ok', 'value', 'a'),
                self::edge('e9', 'true', 'enabled_ok', 'value', 'b'),
                self::edge('e10', 'enabled_ok', 'enabled_gate', 'value', 'condition'),
                self::edge('e11', 'enabled_gate', 'skip', 'false', 'exec'),
                self::edge('e12', 'enabled_gate', 'send', 'true', 'exec'),
                self::edge('e13', 'cmd', 'send', 'value', 'command'),
            ],
        ]];
        $spec['events'] = [[
            'id' => 'power',
            'event' => 'featherpanel:server:power:action',
            'mode' => 'listen',
            'action' => 'graph',
            'message' => '',
            'code' => '',
            'graph_id' => 'on_power',
        ]];
        $spec['pages'] = [[
            'id' => 'setup',
            'title' => 'Power-on command',
            'area' => 'admin',
            'path' => '/power-on-command',
            'icon' => 'zap',
            'description' => 'Configure the console command sent after Start.',
            'group' => 'Examples',
            'permission' => 'manage',
            'blocks' => [
                ['id' => 'head', 'type' => 'heading', 'props' => ['text' => 'Power on → console command', 'level' => 1]],
                ['id' => 'help', 'type' => 'text', 'props' => [
                    'text' => "How it works:\n1. Someone presses Start on a server.\n2. FeatherPanel emits the power action event.\n3. This plugin checks that the action is start and that the setting is enabled.\n4. It sends your console command to that server.\n\nOpen Architecture → Events to see the listener, and Logic → On power action for the graph.",
                ]],
                ['id' => 'alert', 'type' => 'alert', 'props' => [
                    'tone' => 'info',
                    'title' => 'Try it',
                    'text' => 'Set the command below (plugin settings), install/generate the plugin, then start a server and watch the console.',
                ]],
            ],
        ]];
        $spec['assets'] = ['css' => '', 'js' => ''];

        return $spec;
    }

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
