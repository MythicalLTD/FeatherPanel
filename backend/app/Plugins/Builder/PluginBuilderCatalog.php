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

use App\Plugins\PluginFlags;

/**
 * Static catalogs the builder UI needs: component types, widget slots,
 * events, flags and starter presets.
 */
class PluginBuilderCatalog
{
    /**
     * @return array<string, mixed>
     */
    public static function all(): array
    {
        return [
            'version' => PluginBuilderSpec::VERSION,
            'components' => self::components(),
            'page_areas' => self::pageAreas(),
            'widget_pages' => self::widgetPages(),
            'widget_locations' => self::widgetLocations(),
            'widget_sizes' => PluginBuilderSpec::WIDGET_SIZES,
            'setting_types' => PluginBuilderSpec::SETTING_TYPES,
            'column_types' => PluginBuilderSpec::COLUMN_TYPES,
            'route_areas' => PluginBuilderSpec::ROUTE_AREAS,
            'route_methods' => PluginBuilderSpec::ROUTE_METHODS,
            'route_handlers' => self::routeHandlers(),
            'graph_nodes' => PluginBuilderGraph::catalog(),
            'flags' => self::flags(),
            'dependency_types' => PluginBuilderSpec::DEPENDENCY_TYPES,
            'events' => self::events(),
            'cron_intervals' => self::cronIntervals(),
            'icons' => self::icons(),
            'hook_kinds' => PluginBuilderSpec::HOOK_KINDS,
            'hook_targets' => self::hookTargets(),
            'presets' => array_values(array_map(static function (array $preset): array {
                return [
                    'id' => $preset['id'],
                    'name' => $preset['name'],
                    'description' => $preset['description'],
                    'group' => $preset['group'] ?? 'Starter',
                    'featured' => (bool) ($preset['featured'] ?? false),
                    'icon' => $preset['icon'] ?? 'puzzle',
                ];
            }, self::presets())),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function preset(string $id): ?array
    {
        return self::presets()[$id] ?? null;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function presets(): array
    {
        $starters = [
            'blank' => [
                'id' => 'blank',
                'name' => 'Blank plugin',
                'description' => 'Metadata only. Start from an empty canvas.',
                'group' => 'Starter',
                'featured' => false,
                'icon' => 'puzzle',
                'spec' => self::baseSpec('blankplugin', 'Blank Plugin', 'A blank starter plugin.'),
            ],
            'server_utility' => [
                'id' => 'server_utility',
                'name' => 'Server utility widget',
                'description' => 'A console widget with live stats and a command button.',
                'group' => 'Starter',
                'featured' => false,
                'icon' => 'terminal',
                'spec' => self::serverUtilitySpec(),
            ],
            'admin_dashboard' => [
                'id' => 'admin_dashboard',
                'name' => 'Admin dashboard + settings',
                'description' => 'An admin page, plugin settings and a simple API.',
                'group' => 'Starter',
                'featured' => false,
                'icon' => 'layout-dashboard',
                'spec' => self::adminDashboardSpec(),
            ],
            'command_runner' => [
                'id' => 'command_runner',
                'name' => 'Server console command runner',
                'description' => 'A server page with a form that sends commands to the console.',
                'group' => 'Starter',
                'featured' => false,
                'icon' => 'play',
                'spec' => self::commandRunnerSpec(),
            ],
        ];

        return $starters + PluginBuilderTemplates::presets();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function events(): array
    {
        $out = [
            ['id' => 'onMailSending', 'label' => 'onMailSending', 'group' => 'Mail', 'mode' => 'filter', 'class' => '', 'method' => ''],
            ['id' => 'onMailSent', 'label' => 'onMailSent', 'group' => 'Mail', 'mode' => 'listen', 'class' => '', 'method' => ''],
        ];
        $seen = [
            'onMailSending' => true,
            'onMailSent' => true,
        ];
        $dir = dirname(__DIR__) . '/Events/Events';
        foreach (glob($dir . '/*Event.php') ?: [] as $file) {
            $class = 'App\\Plugins\\Events\\Events\\' . basename($file, '.php');
            if (!class_exists($class)) {
                continue;
            }
            $reflection = new \ReflectionClass($class);
            if ($reflection->isInterface()) {
                continue;
            }
            foreach ($reflection->getMethods(\ReflectionMethod::IS_PUBLIC | \ReflectionMethod::IS_STATIC) as $method) {
                if ($method->getDeclaringClass()->getName() !== $class || $method->getNumberOfParameters() > 0) {
                    continue;
                }
                $id = $method->invoke(null);
                if (!is_string($id) || $id === '' || isset($seen[$id])) {
                    continue;
                }
                $seen[$id] = true;
                $out[] = [
                    'id' => $id,
                    'label' => $reflection->getShortName() . '::' . $method->getName() . '()',
                    'group' => $reflection->getShortName(),
                    'mode' => 'listen',
                    'class' => $class,
                    'method' => $method->getName(),
                ];
            }
        }
        usort($out, static fn (array $a, array $b): int => [$a['group'], $a['label']] <=> [$b['group'], $b['label']]);

        return $out;
    }

    /**
     * @return list<array{id: string, name: string, group: string, description: string, has_children: bool}>
     */
    private static function components(): array
    {
        return [
            ['id' => 'section', 'name' => 'Section / card', 'group' => 'Layout', 'description' => 'A titled card that can hold other blocks.', 'has_children' => true],
            ['id' => 'grid', 'name' => 'Grid', 'group' => 'Layout', 'description' => 'Place blocks in two to four columns.', 'has_children' => true],
            ['id' => 'stack', 'name' => 'Stack', 'group' => 'Layout', 'description' => 'A vertical or horizontal stack of blocks.', 'has_children' => true],
            ['id' => 'tabs', 'name' => 'Tabs', 'group' => 'Layout', 'description' => 'Switch between panels of blocks.', 'has_children' => true],
            ['id' => 'heading', 'name' => 'Heading', 'group' => 'Display', 'description' => 'A page or card title.', 'has_children' => false],
            ['id' => 'text', 'name' => 'Text / Markdown', 'group' => 'Display', 'description' => 'Paragraphs, bold, italic, code and links.', 'has_children' => false],
            ['id' => 'stat', 'name' => 'Stat / KPI card', 'group' => 'Display', 'description' => 'A large number, from a route or a logic graph.', 'has_children' => false],
            ['id' => 'badges', 'name' => 'Badge row', 'group' => 'Display', 'description' => 'Status chips in a row.', 'has_children' => false],
            ['id' => 'table', 'name' => 'Table', 'group' => 'Display', 'description' => 'Rows loaded from a plugin route or a logic graph.', 'has_children' => false],
            ['id' => 'data_table', 'name' => 'Data table (rich)', 'group' => 'Rich UI', 'description' => 'Paginated table with icons, row click → detail panel, and row actions. Best with React mode.', 'has_children' => false],
            ['id' => 'filter_bar', 'name' => 'Filter bar', 'group' => 'Rich UI', 'description' => 'Search and filter controls that refresh a data table.', 'has_children' => false],
            ['id' => 'detail_panel', 'name' => 'Detail / version picker', 'group' => 'Rich UI', 'description' => 'After a row click, load versions and install by id.', 'has_children' => false],
            ['id' => 'list', 'name' => 'List', 'group' => 'Display', 'description' => 'A compact list bound to a route or a logic graph.', 'has_children' => false],
            ['id' => 'keyvalue', 'name' => 'Key-value info', 'group' => 'Display', 'description' => 'A compact list of labels and values.', 'has_children' => false],
            ['id' => 'alert', 'name' => 'Alert / notice', 'group' => 'Display', 'description' => 'A short notice with a tone.', 'has_children' => false],
            ['id' => 'divider', 'name' => 'Divider', 'group' => 'Layout', 'description' => 'A horizontal rule.', 'has_children' => false],
            ['id' => 'spacer', 'name' => 'Spacer', 'group' => 'Layout', 'description' => 'Vertical space between blocks.', 'has_children' => false],
            ['id' => 'code', 'name' => 'Code / console', 'group' => 'Display', 'description' => 'A monospace box, optionally filled by a route or graph.', 'has_children' => false],
            ['id' => 'embed', 'name' => 'Embed / iframe', 'group' => 'Display', 'description' => 'Embed another page in a frame.', 'has_children' => false],
            ['id' => 'image', 'name' => 'Image', 'group' => 'Display', 'description' => 'Show an image by URL.', 'has_children' => false],
            ['id' => 'chart', 'name' => 'Chart', 'group' => 'Display', 'description' => 'A bar, line or pie chart bound to a route or graph.', 'has_children' => false],
            ['id' => 'button', 'name' => 'Button', 'group' => 'Interactive', 'description' => 'Call an API, run a logic graph, send a command or show a toast.', 'has_children' => false],
            ['id' => 'form', 'name' => 'Form', 'group' => 'Interactive', 'description' => 'Submit fields to an API or save plugin settings.', 'has_children' => false],
            ['id' => 'toggle', 'name' => 'Toggle / switch', 'group' => 'Interactive', 'description' => 'A switch bound to a setting or an API.', 'has_children' => false],
            ['id' => 'select', 'name' => 'Select dropdown', 'group' => 'Interactive', 'description' => 'A dropdown bound to a setting or an API.', 'has_children' => false],
            ['id' => 'modal', 'name' => 'Modal', 'group' => 'Interactive', 'description' => 'A button that opens a dialog of blocks.', 'has_children' => true],
            ['id' => 'file', 'name' => 'File picker', 'group' => 'Interactive', 'description' => 'Choose a file and send it to a route, setting or graph.', 'has_children' => false],
        ];
    }

    /**
     * @return list<array{id: string, name: string}>
     */
    private static function pageAreas(): array
    {
        return [
            ['id' => 'admin', 'name' => 'Admin'],
            ['id' => 'client', 'name' => 'Client'],
            ['id' => 'server', 'name' => 'Server'],
            ['id' => 'vds', 'name' => 'VDS'],
            ['id' => 'webspace', 'name' => 'WebSpace'],
            ['id' => 'public', 'name' => 'Public'],
        ];
    }

    /**
     * @return list<array{id: string, name: string, group: string}>
     */
    private static function widgetPages(): array
    {
        $pages = [
            'Admin' => ['admin-home', 'admin-users', 'admin-users-create', 'admin-users-edit', 'admin-users-servers', 'admin-servers', 'admin-servers-create', 'admin-servers-edit', 'admin-nodes', 'admin-nodes-create', 'admin-nodes-edit', 'admin-locations', 'admin-spells', 'admin-spells-create', 'admin-spells-edit', 'admin-realms', 'admin-roles', 'admin-roles-create', 'admin-roles-edit', 'admin-settings', 'admin-plugins', 'admin-tickets', 'admin-tickets-view', 'admin-tickets-categories', 'admin-tickets-priorities', 'admin-tickets-statuses', 'admin-webhooks', 'admin-mail-templates', 'admin-mail-hosts', 'admin-database-hosts', 'admin-allocations', 'admin-mounts', 'admin-images', 'admin-subdomains', 'admin-translations', 'admin-rate-limits', 'admin-audit-logs', 'admin-dev-plugins', 'admin-dev-plugins-create', 'admin-vm-instances', 'admin-vm-instances-create', 'admin-vm-instance-edit', 'admin-vm-nodes', 'admin-vds-nodes-create', 'admin-vds-node-edit', 'admin-webspaces', 'admin-web-nodes', 'admin-web-nodes-create', 'admin-web-node-edit', 'admin-webplates', 'admin-webplates-create', 'admin-webplates-edit'],
            'Dashboard' => ['dashboard', 'dashboard-account', 'dashboard-servers', 'dashboard-tickets-list', 'dashboard-tickets-create', 'dashboard-tickets-view', 'dashboard-knowledgebase', 'dashboard-knowledgebase-category', 'dashboard-knowledgebase-article', 'dashboard-status', 'dashboard-webspaces'],
            'Server' => ['server-console', 'server-files', 'server-file-editor', 'server-startup', 'server-settings', 'server-databases', 'server-databases-new', 'server-backups', 'server-backups-new', 'server-schedules', 'server-schedules-new', 'server-schedules-edit', 'server-users', 'server-activities', 'server-allocations', 'server-firewall', 'server-subdomains', 'server-subdomains-new', 'server-tasks', 'server-tasks-new', 'server-tasks-edit', 'server-proxy', 'server-proxy-new', 'server-import', 'server-import-new', 'server-fastdl', 'server-lifecycle-hooks', 'server-plugin-page'],
            'VDS' => ['vds-console', 'vds-settings', 'vds-network', 'vds-users', 'vds-backups', 'vds-activities', 'vds-plugin-page'],
            'WebSpace' => ['webspace-console', 'webspace-plugin-page'],
            'Auth' => ['auth-login', 'auth-register', 'auth-forgot-password', 'auth-reset-password', 'auth-setup-2fa', 'auth-verify-2fa'],
        ];
        $out = [];
        foreach ($pages as $group => $ids) {
            foreach ($ids as $id) {
                $out[] = ['id' => $id, 'name' => self::labelize($id), 'group' => $group];
            }
        }

        return $out;
    }

    /**
     * @return list<array{id: string, name: string}>
     */
    private static function widgetLocations(): array
    {
        $ids = [
            'top-of-page', 'after-header', 'bottom-of-page', 'before-content', 'before-list', 'after-search-bar', 'after-filters', 'after-tabs', 'after-toolbar', 'sidebar-top', 'sidebar-bottom',
            'before-terminal', 'after-terminal', 'after-server-info', 'under-server-info-cards', 'after-resource-usage', 'after-sftp-details', 'after-files-list', 'before-files-list',
            'after-startup-command', 'after-variables', 'after-docker-image', 'after-spell-selection', 'after-warning-banner', 'after-delete-server', 'after-server-actions',
            'before-databases-list', 'after-databases-list', 'backup-header', 'backup-bottom', 'after-schedules-list', 'before-subusers-list', 'after-subusers-list',
            'activity-top', 'activity-bottom', 'allocation-header', 'allocation-bottom', 'before-rules-list', 'after-rules-list', 'before-subdomains-list', 'after-subdomains-list',
            'before-tasks-list', 'after-tasks-list', 'before-proxies-list', 'after-proxies-list', 'before-imports-list', 'after-imports-list',
            'before-tickets-list', 'after-tickets-list', 'after-attachments', 'after-messages', 'before-categories-list', 'after-categories-list', 'before-article-content', 'after-article-content', 'after-articles-list',
            'before-server-list', 'after-server-list', 'before-node-list', 'after-node-list', 'after-individual-nodes', 'after-wings-status', 'before-global-stats', 'after-global-stats', 'before-performance', 'after-performance', 'before-widgets-grid', 'after-widgets-grid', 'after-profile-card',
            'auth-login-top', 'auth-login-before-form', 'auth-login-after-form', 'auth-register-top', 'auth-register-before-form', 'auth-register-after-form', 'auth-register-bottom',
            'toolbar.server-header', 'toolbar.server-console', 'toolbar.vds-header', 'toolbar.vds-console', 'shell.topbar-actions', 'shell.user-menu',
        ];
        $out = [];
        foreach ($ids as $id) {
            $out[] = ['id' => $id, 'name' => self::labelize($id)];
        }

        return $out;
    }

    /**
     * @return list<array{id: string, name: string, description: string}>
     */
    private static function routeHandlers(): array
    {
        return [
            ['id' => 'json', 'name' => 'Return JSON', 'description' => 'Respond with a fixed JSON payload.'],
            ['id' => 'settings_read', 'name' => 'Read settings', 'description' => 'Return one or more plugin settings.'],
            ['id' => 'settings_write', 'name' => 'Write settings', 'description' => 'Save plugin or server settings from the request body.'],
            ['id' => 'console', 'name' => 'Run console command', 'description' => 'Send a command to the current server.'],
            ['id' => 'db_list', 'name' => 'List table rows', 'description' => 'Return rows from a plugin table.'],
            ['id' => 'db_insert', 'name' => 'Insert a table row', 'description' => 'Insert a row into a plugin table.'],
            ['id' => 'custom', 'name' => 'Custom PHP', 'description' => 'A PHP snippet that returns an ApiResponse.'],
            ['id' => 'graph', 'name' => 'Logic graph', 'description' => 'Run a visual logic graph and return its result.'],
        ];
    }

    /**
     * @return list<array{id: string, name: string}>
     */
    private static function flags(): array
    {
        $ids = array_values(array_unique(array_merge(PluginBuilderSpec::FLAGS, array_map('strval', PluginFlags::getFlags()))));
        $out = [];
        foreach ($ids as $id) {
            $out[] = ['id' => $id, 'name' => self::labelize($id)];
        }

        return $out;
    }

    /**
     * @return list<array{id: string, name: string}>
     */
    private static function cronIntervals(): array
    {
        return [
            ['id' => '1M', 'name' => 'Every minute'],
            ['id' => '5M', 'name' => 'Every 5 minutes'],
            ['id' => '15M', 'name' => 'Every 15 minutes'],
            ['id' => '30M', 'name' => 'Every 30 minutes'],
            ['id' => '1H', 'name' => 'Every hour'],
            ['id' => '6H', 'name' => 'Every 6 hours'],
            ['id' => '12H', 'name' => 'Every 12 hours'],
            ['id' => '1D', 'name' => 'Every day'],
            ['id' => '1W', 'name' => 'Every week'],
        ];
    }

    /**
     * @return list<string>
     */
    private static function icons(): array
    {
        return ['puzzle', 'sparkles', 'box', 'settings', 'terminal', 'database', 'activity', 'shield', 'users', 'server', 'globe', 'mail', 'bell', 'clock', 'code', 'layout-dashboard', 'chart-bar', 'hammer', 'wrench', 'play', 'folder', 'file-text', 'cpu', 'hard-drive'];
    }

    /**
     * @return array<string, mixed>
     */
    private static function baseSpec(string $identifier, string $name, string $description): array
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
            'tables' => [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function serverUtilitySpec(): array
    {
        $spec = self::baseSpec('serverutility', 'Server Utility', 'A console widget with live stats and a quick command button.');
        $spec['subuser_permissions'] = [
            ['name' => 'widget.view', 'display_name' => 'View utility widget', 'description' => 'See the server utility widget.'],
        ];
        $spec['routes'] = [
            [
                'id' => 'overview',
                'area' => 'server',
                'method' => 'GET',
                'path' => 'overview',
                'permission' => '',
                'subuser_permission' => 'widget.view',
                'handler' => 'json',
                'config' => ['json' => '{"players":12,"tps":20,"uptime":"3h"}'],
            ],
        ];
        $spec['widgets'] = [[
            'id' => 'console_card',
            'title' => 'Server utility',
            'page' => 'server-console',
            'location' => 'after-header',
            'size' => 'full',
            'card' => true,
            'min_height' => 180,
            'priority' => 80,
            'blocks' => [
                ['id' => 'title', 'type' => 'heading', 'props' => ['text' => 'Server utility', 'level' => 3]],
                ['id' => 'stats', 'type' => 'grid', 'children' => [
                    [['id' => 'players', 'type' => 'stat', 'props' => ['label' => 'Players', 'value' => '—', 'route' => 'overview', 'field' => 'players']]],
                    [['id' => 'tps', 'type' => 'stat', 'props' => ['label' => 'TPS', 'value' => '—', 'route' => 'overview', 'field' => 'tps']]],
                ]],
                ['id' => 'save', 'type' => 'button', 'props' => ['label' => 'Save the world', 'action' => 'console', 'command' => 'save-all', 'confirm' => 'Send save-all to this server?', 'message' => 'Save command sent.', 'variant' => 'primary']],
            ],
        ]];

        return $spec;
    }

    /**
     * @return array<string, mixed>
     */
    private static function adminDashboardSpec(): array
    {
        $spec = self::baseSpec('admindash', 'Admin Dashboard', 'An admin page with settings and a status API.');
        $spec['settings'] = [
            ['name' => 'welcome_message', 'display_name' => 'Welcome message', 'type' => 'textarea', 'description' => 'Shown on the admin page.', 'required' => true, 'default' => 'Welcome to your custom admin page.', 'scope' => 'global', 'options' => [], 'validation' => []],
            ['name' => 'show_banner', 'display_name' => 'Show banner', 'type' => 'boolean', 'description' => 'Toggle the welcome banner.', 'required' => false, 'default' => 'true', 'scope' => 'global', 'options' => [], 'validation' => []],
            ['name' => 'theme_mode', 'display_name' => 'Theme mode', 'type' => 'select', 'description' => 'Preferred appearance.', 'required' => false, 'default' => 'system', 'scope' => 'global', 'options' => [['value' => 'system', 'label' => 'System'], ['value' => 'light', 'label' => 'Light'], ['value' => 'dark', 'label' => 'Dark']], 'validation' => []],
        ];
        $spec['permissions'] = [
            ['name' => 'view', 'display_name' => 'View dashboard', 'description' => 'Open the admin dashboard page.'],
            ['name' => 'manage', 'display_name' => 'Manage dashboard', 'description' => 'Change dashboard settings.'],
        ];
        $spec['routes'] = [
            ['id' => 'status', 'area' => 'admin', 'method' => 'GET', 'path' => 'status', 'permission' => 'view', 'handler' => 'json', 'config' => ['json' => '{"status":"ok","items":3}']],
            ['id' => 'save_settings', 'area' => 'admin', 'method' => 'POST', 'path' => 'settings', 'permission' => 'manage', 'handler' => 'settings_write', 'config' => ['keys' => ['welcome_message', 'show_banner', 'theme_mode']]],
        ];
        $spec['pages'] = [[
            'id' => 'overview',
            'title' => 'Dashboard',
            'area' => 'admin',
            'path' => '/admindash',
            'icon' => 'layout-dashboard',
            'description' => 'A custom admin dashboard.',
            'group' => 'Custom',
            'permission' => 'view',
            'blocks' => [
                ['id' => 'head', 'type' => 'heading', 'props' => ['text' => 'Admin dashboard', 'level' => 1]],
                ['id' => 'intro', 'type' => 'alert', 'props' => ['tone' => 'info', 'title' => 'Welcome', 'text' => 'Use the form below to update this plugin\'s settings.']],
                ['id' => 'kpi', 'type' => 'stat', 'props' => ['label' => 'Items', 'value' => '—', 'route' => 'status', 'field' => 'items']],
                ['id' => 'form', 'type' => 'form', 'props' => [
                    'title' => 'Settings',
                    'submit' => 'Save settings',
                    'target' => 'settings',
                    'fields' => [
                        ['name' => 'welcome_message', 'label' => 'Welcome message', 'type' => 'textarea', 'required' => true],
                        ['name' => 'show_banner', 'label' => 'Show banner', 'type' => 'toggle'],
                        ['name' => 'theme_mode', 'label' => 'Theme mode', 'type' => 'select', 'options' => ['system', 'light', 'dark']],
                    ],
                ]],
            ],
        ]];

        return $spec;
    }

    /**
     * @return array<string, mixed>
     */
    private static function commandRunnerSpec(): array
    {
        $spec = self::baseSpec('cmdrunner', 'Command Runner', 'A server page that sends console commands.');
        $spec['settings'] = [
            ['name' => 'default_command', 'display_name' => 'Default command', 'type' => 'text', 'description' => 'Pre-filled in the command box.', 'required' => false, 'default' => 'say Hello from FeatherPanel', 'scope' => 'server', 'options' => [], 'validation' => []],
        ];
        $spec['subuser_permissions'] = [
            ['name' => 'commands.run', 'display_name' => 'Run commands', 'description' => 'Send console commands from the plugin page.'],
        ];
        $spec['routes'] = [[
            'id' => 'run',
            'area' => 'server',
            'method' => 'POST',
            'path' => 'run',
            'subuser_permission' => 'commands.run',
            'handler' => 'console',
            'config' => ['command' => '{command}'],
        ]];
        $spec['pages'] = [[
            'id' => 'runner',
            'title' => 'Commands',
            'area' => 'server',
            'path' => '/commands',
            'icon' => 'terminal',
            'description' => 'Send a command to this server.',
            'group' => 'Tools',
            'blocks' => [
                ['id' => 'head', 'type' => 'heading', 'props' => ['text' => 'Command runner', 'level' => 2]],
                ['id' => 'help', 'type' => 'text', 'props' => ['text' => 'Type a command and send it to this server\'s console. The server must be running.']],
                ['id' => 'form', 'type' => 'form', 'props' => [
                    'title' => 'Send a command',
                    'submit' => 'Send',
                    'target' => 'route',
                    'route' => 'run',
                    'fields' => [['name' => 'command', 'label' => 'Command', 'type' => 'text', 'required' => true, 'placeholder' => 'say Hello']],
                ]],
            ],
        ]];

        return $spec;
    }

    /**
     * @return list<array{id: string, name: string, group: string, kind: string}>
     */
    private static function hookTargets(): array
    {
        $out = [];
        foreach (self::widgetLocations() as $item) {
            $out[] = [
                'id' => $item['id'],
                'name' => $item['name'],
                'label' => self::labelize((string) $item['id']),
                'group' => 'Slots',
                'kind' => 'slot',
            ];
        }
        foreach (PluginBuilderSpec::ACTION_HOOKS as $id) {
            $out[] = [
                'id' => $id,
                'name' => $id,
                'label' => self::labelize($id),
                'group' => 'Actions',
                'kind' => 'action',
            ];
        }

        return $out;
    }

    private static function labelize(string $id): string
    {
        $id = str_replace(['toolbar.', 'shell.', '-', '_', '.'], ' ', $id);

        return ucwords(trim($id));
    }
}
