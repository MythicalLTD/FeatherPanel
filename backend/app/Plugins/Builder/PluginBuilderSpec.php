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
 * Normalizes and validates a Plugin Builder spec (the content of builder.json).
 *
 * normalize() never throws: it coerces unknown input into the documented
 * shape so the generator only ever sees known keys. validate() returns a list
 * of human readable problems; an empty list means the spec can be generated.
 */
class PluginBuilderSpec
{
    public const VERSION = 1;

    public const DEFAULT_ICON = 'https://github.com/featherpanel-com.png';
    public const IDENTIFIER_REGEX = '/^[a-z][a-z0-9_]{1,47}$/';
    public const SLUG_REGEX = '/^[a-z][a-z0-9_]{0,47}$/';
    public const PERMISSION_REGEX = '/^[a-z0-9][a-z0-9_.:-]{0,63}$/';
    public const ROUTE_PATH_REGEX = '#^[a-z0-9][a-z0-9_\-]*(/[a-z0-9][a-z0-9_\-]*)*$#';
    public const PAGE_PATH_REGEX = '#^/[a-z0-9][a-z0-9_\-]*(/[a-z0-9][a-z0-9_\-]*)*$#';
    public const WIDGET_SLUG_REGEX = '/^[a-z0-9][a-z0-9.\-]{0,79}$/';
    public const PUBLIC_BLOCKED_HANDLERS = ['settings_read', 'settings_write', 'console', 'db_insert'];
    public const EVENT_REGEX = '/^[A-Za-z0-9_:.\-]{1,128}$/';
    public const INTERVAL_REGEX = '/^\d{1,4}(MO|[SMHDWY])$/';
    public const VERSION_REGEX = '/^\d+\.\d+\.\d+(-[a-zA-Z0-9.-]+)?$/';

    public const PAGE_AREAS = ['admin', 'client', 'server', 'vds', 'webspace', 'public'];
    public const ROUTE_AREAS = ['admin', 'user', 'server', 'public'];
    public const ROUTE_METHODS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'];
    public const ROUTE_HANDLERS = ['json', 'settings_read', 'settings_write', 'console', 'db_list', 'db_insert', 'custom', 'graph'];
    public const SETTING_TYPES = ['text', 'textarea', 'number', 'boolean', 'select', 'password', 'secret', 'url', 'email'];

    public const HOOK_KINDS = ['slot', 'action'];

    public const ACTION_HOOKS = [
        'fp:server:power',
        'fp:files:save',
        'fp:files:upload',
        'fp:files:contextmenu',
        'fp:nav:push',
        'fp:form:submit',
        'fp:ui:confirm',
        'fp:api:request',
        'fp:search:query',
        'fp:shortcut:invoke',
        'fp:data:action',
    ];
    public const COLUMN_TYPES = ['int', 'bigint', 'varchar', 'text', 'longtext', 'boolean', 'decimal', 'datetime', 'timestamp', 'json'];
    public const WIDGET_SIZES = ['full', 'half', 'third', 'quarter'];
    public const DEPENDENCY_TYPES = ['php', 'php-ext', 'plugin'];
    public const FLAGS = [
        'hasInstallScript',
        'hasRemovalScript',
        'hasUpdateScript',
        'developerIgnoreInstallScript',
        'developerEscalateInstallScript',
        'userEscalateInstallScript',
        'hasEvents',
    ];

    public const CONTAINER_BLOCKS = ['section', 'grid', 'stack', 'tabs', 'modal'];
    public const BLOCK_TYPES = [
        'section', 'grid', 'stack', 'tabs', 'heading', 'text', 'stat', 'badges', 'table', 'data_table',
        'filter_bar', 'detail_panel', 'list', 'keyvalue', 'alert', 'divider', 'spacer', 'code', 'embed',
        'image', 'chart', 'button', 'form', 'toggle', 'select', 'modal', 'file',
    ];
    public const BUTTON_ACTIONS = ['route', 'console', 'confirm', 'navigate', 'toast', 'graph'];
    public const TONES = ['neutral', 'info', 'success', 'warning', 'danger'];

    /** Public page prefixes owned by the panel itself. */
    public const RESERVED_PUBLIC_PREFIXES = ['/admin', '/dashboard', '/server', '/vds', '/webspace', '/api', '/auth', '/components', '/addons', '/account'];

    private const MAX_ITEMS = 100;
    private const MAX_BLOCKS = 400;
    private const MAX_DEPTH = 3;

    /**
     * @return array<string, mixed>
     */
    public static function normalize(mixed $raw): array
    {
        $raw = is_array($raw) ? $raw : [];
        $meta = is_array($raw['meta'] ?? null) ? $raw['meta'] : [];

        $blockCount = 0;

        return [
            'builder_version' => self::VERSION,
            'meta' => [
                'identifier' => self::slugIdentifier($meta['identifier'] ?? ''),
                'name' => self::str($meta['name'] ?? ''),
                'version' => self::str($meta['version'] ?? '1.0.0') ?: '1.0.0',
                'description' => self::str($meta['description'] ?? '', 500),
                'authors' => self::strList($meta['authors'] ?? [], 20, 120),
                'website' => self::str($meta['website'] ?? '', 300),
                'icon' => self::normalizePluginIcon($meta['icon'] ?? ''),
                'min_panel_version' => self::str($meta['min_panel_version'] ?? ''),
                'max_panel_version' => self::str($meta['max_panel_version'] ?? ''),
                'flags' => array_values(array_intersect(self::strList($meta['flags'] ?? [], 20), self::FLAGS)),
                'dependencies' => self::mapList($meta['dependencies'] ?? [], static fn (array $d): array => [
                    'type' => self::oneOf($d['type'] ?? 'php', self::DEPENDENCY_TYPES, 'php'),
                    'value' => self::str($d['value'] ?? '', 120),
                ]),
            ],
            'settings' => self::mapList($raw['settings'] ?? [], static fn (array $s): array => [
                'name' => self::str($s['name'] ?? ''),
                'display_name' => self::str($s['display_name'] ?? '', 120),
                'type' => self::oneOf($s['type'] ?? 'text', self::SETTING_TYPES, 'text'),
                'description' => self::str($s['description'] ?? '', 500),
                'required' => (bool) ($s['required'] ?? false),
                'default' => self::scalarString($s['default'] ?? ''),
                'scope' => ($s['scope'] ?? 'global') === 'server' ? 'server' : 'global',
                'options' => self::mapList($s['options'] ?? [], static fn (array $o): array => [
                    'value' => self::str($o['value'] ?? '', 120),
                    'label' => self::str($o['label'] ?? ($o['value'] ?? ''), 120),
                ]),
                'validation' => [
                    'regex' => self::str(is_array($s['validation'] ?? null) ? ($s['validation']['regex'] ?? '') : '', 300),
                    'message' => self::str(is_array($s['validation'] ?? null) ? ($s['validation']['message'] ?? '') : '', 200),
                    'min' => self::numOrNull(is_array($s['validation'] ?? null) ? ($s['validation']['min'] ?? null) : null),
                    'max' => self::numOrNull(is_array($s['validation'] ?? null) ? ($s['validation']['max'] ?? null) : null),
                ],
            ]),
            'permissions' => self::mapList($raw['permissions'] ?? [], [self::class, 'normalizePermission']),
            'subuser_permissions' => self::mapList($raw['subuser_permissions'] ?? [], [self::class, 'normalizePermission']),
            'pages' => self::mapList($raw['pages'] ?? [], static function (array $p) use (&$blockCount): array {
                return [
                    'id' => self::str($p['id'] ?? ''),
                    'title' => self::str($p['title'] ?? '', 120),
                    'area' => self::oneOf($p['area'] ?? 'client', self::PAGE_AREAS, 'client'),
                    'path' => self::str($p['path'] ?? ''),
                    'icon' => self::str($p['icon'] ?? 'puzzle', 40),
                    'description' => self::str($p['description'] ?? '', 300),
                    'group' => self::str($p['group'] ?? '', 60),
                    'permission' => self::str($p['permission'] ?? ''),
                    'allowed_spells' => array_values(array_filter(array_map('intval', is_array($p['allowed_spells'] ?? null) ? $p['allowed_spells'] : []), static fn (int $v): bool => $v > 0)),
                    'blocks' => self::normalizeBlocks($p['blocks'] ?? [], 0, $blockCount),
                ];
            }),
            'widgets' => self::mapList($raw['widgets'] ?? [], static function (array $w) use (&$blockCount): array {
                return [
                    'id' => self::str($w['id'] ?? ''),
                    'title' => self::str($w['title'] ?? '', 120),
                    'page' => self::str($w['page'] ?? 'dashboard', 80),
                    'location' => self::str($w['location'] ?? 'after-header', 80),
                    'size' => self::oneOf($w['size'] ?? 'full', self::WIDGET_SIZES, 'full'),
                    'card' => (bool) ($w['card'] ?? true),
                    'min_height' => max(40, min(2000, (int) ($w['min_height'] ?? 120))),
                    'priority' => max(0, min(1000, (int) ($w['priority'] ?? 100))),
                    'blocks' => self::normalizeBlocks($w['blocks'] ?? [], 0, $blockCount),
                ];
            }),
            'routes' => self::mapList($raw['routes'] ?? [], static function (array $r): array {
                $config = is_array($r['config'] ?? null) ? $r['config'] : [];

                return [
                    'id' => self::str($r['id'] ?? ''),
                    'area' => self::oneOf($r['area'] ?? 'admin', self::ROUTE_AREAS, 'admin'),
                    'method' => self::oneOf(strtoupper(self::str($r['method'] ?? 'GET')), self::ROUTE_METHODS, 'GET'),
                    'path' => self::str($r['path'] ?? ''),
                    'permission' => self::str($r['permission'] ?? ''),
                    'subuser_permission' => self::str($r['subuser_permission'] ?? ''),
                    'handler' => self::oneOf($r['handler'] ?? 'json', self::ROUTE_HANDLERS, 'json'),
                    'config' => [
                        'json' => self::jsonString($config['json'] ?? ''),
                        'keys' => self::strList($config['keys'] ?? [], 50),
                        'command' => self::str($config['command'] ?? '', 500),
                        'table' => self::str($config['table'] ?? ''),
                        'limit' => max(1, min(500, (int) ($config['limit'] ?? 50))),
                        'code' => self::str($config['code'] ?? '', 20000),
                        'graph_id' => self::str($config['graph_id'] ?? ''),
                    ],
                ];
            }),
            'events' => self::mapList($raw['events'] ?? [], static fn (array $e): array => [
                'id' => self::str($e['id'] ?? ''),
                'event' => self::str($e['event'] ?? '', 128),
                'mode' => ($e['mode'] ?? 'listen') === 'filter' ? 'filter' : 'listen',
                'action' => in_array($e['action'] ?? 'log', ['custom', 'graph'], true) ? $e['action'] : 'log',
                'message' => self::str($e['message'] ?? '', 300),
                'code' => self::str($e['code'] ?? '', 20000),
                'graph_id' => self::str($e['graph_id'] ?? ''),
            ]),
            'custom_events' => self::mapList($raw['custom_events'] ?? [], static fn (array $e): array => [
                'id' => self::str($e['id'] ?? '', 128),
                'label' => self::str($e['label'] ?? '', 120),
                'description' => self::str($e['description'] ?? '', 300),
            ]),
            'crons' => self::mapList($raw['crons'] ?? [], static fn (array $c): array => [
                'id' => self::str($c['id'] ?? ''),
                'interval' => strtoupper(self::str($c['interval'] ?? '1H', 8)),
                'description' => self::str($c['description'] ?? '', 300),
                'action' => in_array($c['action'] ?? 'log', ['custom', 'graph'], true) ? $c['action'] : 'log',
                'message' => self::str($c['message'] ?? '', 300),
                'code' => self::str($c['code'] ?? '', 20000),
                'graph_id' => self::str($c['graph_id'] ?? ''),
            ]),
            'graphs' => PluginBuilderGraph::normalizeList($raw['graphs'] ?? []),
            'tables' => self::mapList($raw['tables'] ?? [], static fn (array $t): array => [
                'name' => self::str($t['name'] ?? ''),
                'timestamps' => (bool) ($t['timestamps'] ?? true),
                'columns' => self::mapList($t['columns'] ?? [], static fn (array $c): array => [
                    'name' => self::str($c['name'] ?? ''),
                    'type' => self::oneOf($c['type'] ?? 'varchar', self::COLUMN_TYPES, 'varchar'),
                    'length' => max(1, min(4096, (int) ($c['length'] ?? 191))),
                    'nullable' => (bool) ($c['nullable'] ?? false),
                    'default' => self::scalarString($c['default'] ?? ''),
                    'unique' => (bool) ($c['unique'] ?? false),
                    'index' => (bool) ($c['index'] ?? false),
                ]),
            ]),
            'hooks' => self::mapList($raw['hooks'] ?? [], static fn (array $h): array => [
                'id' => self::str($h['id'] ?? ''),
                'kind' => self::oneOf($h['kind'] ?? 'slot', self::HOOK_KINDS, 'slot'),
                'target' => self::str($h['target'] ?? '', 120),
                'label' => self::str($h['label'] ?? '', 120),
                'graph_id' => self::str($h['graph_id'] ?? ''),
                'route_id' => self::str($h['route_id'] ?? ''),
                'widget_id' => self::str($h['widget_id'] ?? ''),
            ]),
            'mail_templates' => self::mapList($raw['mail_templates'] ?? [], static fn (array $m): array => [
                'name' => self::slugIdentifier($m['name'] ?? ''),
                'subject' => self::str($m['subject'] ?? '', 200),
                'body' => self::str($m['body'] ?? '', 20000),
                'locked' => (bool) ($m['locked'] ?? false),
            ]),
            'assets' => [
                'css' => self::str(is_array($raw['assets'] ?? null) ? ($raw['assets']['css'] ?? '') : '', 80000),
                'js' => self::str(is_array($raw['assets'] ?? null) ? ($raw['assets']['js'] ?? '') : '', 80000),
            ],
            'frontend' => [
                'mode' => ((is_array($raw['frontend'] ?? null) ? ($raw['frontend']['mode'] ?? 'html') : ($raw['frontend_mode'] ?? 'html')) === 'react') ? 'react' : 'html',
            ],
            'theme' => self::normalizeTheme($raw['theme'] ?? null),
            'ui_pack' => self::normalizeUiPack($raw['ui_pack'] ?? null),
            'middleware' => self::mapList($raw['middleware'] ?? [], static fn (array $m): array => [
                'id' => self::str($m['id'] ?? ''),
                'class_name' => self::str($m['class_name'] ?? '', 80),
                'code' => self::str($m['code'] ?? '', 20000),
            ]),
            'commands' => self::mapList($raw['commands'] ?? [], static fn (array $c): array => [
                'id' => self::str($c['id'] ?? ''),
                'name' => self::str($c['name'] ?? '', 80),
                'description' => self::str($c['description'] ?? '', 300),
                'action' => in_array($c['action'] ?? '', ['custom', 'graph'], true) ? (string) $c['action'] : 'custom',
                'code' => self::str($c['code'] ?? '', 20000),
                'graph_id' => self::str($c['graph_id'] ?? ''),
            ]),
            'power_actions' => self::mapList($raw['power_actions'] ?? [], static fn (array $p): array => [
                'id' => self::str($p['id'] ?? ''),
                'target' => self::str($p['target'] ?? '', 120),
                'cancel_message' => self::str($p['cancel_message'] ?? '', 200),
                'when' => self::str($p['when'] ?? '', 120),
            ]),
        ];
    }

    /**
     * @param array<string, mixed> $spec normalized spec
     *
     * @return list<string>
     */
    public static function validate(array $spec): array
    {
        $errors = [];
        $meta = $spec['meta'];

        if (preg_match(self::IDENTIFIER_REGEX, $meta['identifier']) !== 1) {
            $errors[] = 'Identifier must be 2-48 characters: lowercase letters, digits and "_", starting with a letter.';
        }
        if ($meta['name'] === '' || PluginBuilderGenerator::className($meta['name']) === '') {
            $errors[] = 'Name is required and must contain at least one letter.';
        }
        if (preg_match(self::VERSION_REGEX, $meta['version']) !== 1) {
            $errors[] = 'Version must look like 1.0.0.';
        }
        foreach (['min_panel_version', 'max_panel_version'] as $key) {
            if ($meta[$key] !== '' && preg_match(self::VERSION_REGEX, $meta[$key]) !== 1) {
                $errors[] = 'Panel versions must look like 1.5.6.';
            }
        }
        if (
            $meta['min_panel_version'] !== '' && $meta['max_panel_version'] !== ''
            && preg_match(self::VERSION_REGEX, $meta['min_panel_version']) === 1
            && preg_match(self::VERSION_REGEX, $meta['max_panel_version']) === 1
            && version_compare($meta['min_panel_version'], $meta['max_panel_version'], '>')
        ) {
            $errors[] = 'Minimum panel version cannot be higher than the maximum.';
        }
        foreach (['website', 'icon'] as $key) {
            if ($meta[$key] !== '' && !self::isHttpUrl($meta[$key])) {
                $errors[] = ucfirst($key) . ' must be an http(s) URL.';
            }
        }
        foreach ($meta['dependencies'] as $dep) {
            if (preg_match('/^[A-Za-z0-9_.\-]{1,64}$/', $dep['value']) !== 1) {
                $errors[] = 'Dependency values may only contain letters, digits, ".", "-" and "_".';
                break;
            }
        }

        $settingNames = [];
        foreach ($spec['settings'] as $i => $setting) {
            $label = 'Setting #' . ($i + 1);
            if (preg_match(self::SLUG_REGEX, $setting['name']) !== 1) {
                $errors[] = "{$label}: key must be lowercase letters, digits and \"_\".";
            } elseif (isset($settingNames[$setting['name']])) {
                $errors[] = "{$label}: key \"{$setting['name']}\" is used twice.";
            }
            $settingNames[$setting['name']] = $setting;
            if ($setting['type'] === 'select' && $setting['options'] === []) {
                $errors[] = "{$label}: a select needs at least one option.";
            }
            if ($setting['validation']['regex'] !== '' && @preg_match('/' . str_replace('/', '\/', $setting['validation']['regex']) . '/', '') === false) {
                $errors[] = "{$label}: validation pattern is not a valid regular expression.";
            }
        }

        foreach (['permissions' => 'Permission', 'subuser_permissions' => 'Subuser permission'] as $key => $label) {
            $seen = [];
            foreach ($spec[$key] as $i => $perm) {
                if (preg_match(self::PERMISSION_REGEX, $perm['name']) !== 1) {
                    $errors[] = "{$label} #" . ($i + 1) . ': name must be lowercase letters, digits, ".", "_" or "-".';
                } elseif (isset($seen[$perm['name']])) {
                    $errors[] = "{$label} \"{$perm['name']}\" is declared twice.";
                }
                $seen[$perm['name']] = true;
            }
        }
        $adminPerms = array_column($spec['permissions'], 'name');
        $subuserPerms = array_column($spec['subuser_permissions'], 'name');

        $tableNames = [];
        foreach ($spec['tables'] as $i => $table) {
            $label = 'Table #' . ($i + 1);
            if (preg_match(self::SLUG_REGEX, $table['name']) !== 1) {
                $errors[] = "{$label}: name must be lowercase letters, digits and \"_\".";
                continue;
            }
            if (isset($tableNames[$table['name']])) {
                $errors[] = "{$label}: table \"{$table['name']}\" is defined twice.";
            }
            $tableNames[$table['name']] = $table;
            $columns = [];
            foreach ($table['columns'] as $j => $column) {
                if (preg_match(self::SLUG_REGEX, $column['name']) !== 1 || in_array($column['name'], ['id', 'created_at', 'updated_at'], true)) {
                    $errors[] = "{$label} column #" . ($j + 1) . ': use a lowercase name other than id, created_at or updated_at.';
                } elseif (isset($columns[$column['name']])) {
                    $errors[] = "{$label}: column \"{$column['name']}\" is defined twice.";
                }
                $columns[$column['name']] = true;
            }
            if ($table['columns'] === []) {
                $errors[] = "{$label}: add at least one column.";
            }
        }

        $routeIds = [];
        $routeKeys = [];
        foreach ($spec['routes'] as $i => $route) {
            $label = 'Route #' . ($i + 1);
            if (preg_match(self::SLUG_REGEX, $route['id']) !== 1 || str_starts_with($route['id'], 'builder_')) {
                $errors[] = "{$label}: id must be lowercase letters, digits and \"_\" and cannot start with builder_.";
            } elseif (isset($routeIds[$route['id']])) {
                $errors[] = "{$label}: id \"{$route['id']}\" is used twice.";
            }
            $routeIds[$route['id']] = $route;
            if (preg_match(self::ROUTE_PATH_REGEX, $route['path']) !== 1 || $route['path'] === 'builder-settings') {
                $errors[] = "{$label}: path must be lowercase segments like status or players/list.";
            }
            $key = $route['area'] . ' ' . $route['method'] . ' ' . $route['path'];
            if (isset($routeKeys[$key])) {
                $errors[] = "{$label}: another route already uses {$route['method']} {$route['path']} in this area.";
            }
            $routeKeys[$key] = true;
            if ($route['area'] === 'public' && ($route['permission'] !== '' || $route['subuser_permission'] !== '')) {
                $errors[] = "{$label}: public routes cannot require a permission.";
            }
            if ($route['permission'] !== '' && $route['area'] === 'admin' && !in_array($route['permission'], $adminPerms, true)) {
                $errors[] = "{$label}: permission \"{$route['permission']}\" is not declared in Permissions.";
            }
            if (
                $route['subuser_permission'] !== '' && $route['area'] === 'server'
                && !in_array($route['subuser_permission'], $subuserPerms, true) && preg_match('/^[a-z]+\.[a-z_]+$/', $route['subuser_permission']) !== 1
            ) {
                $errors[] = "{$label}: subuser permission \"{$route['subuser_permission']}\" is not declared.";
            }
            $errors = array_merge($errors, self::validateHandler($label, $route, $settingNames, $tableNames));
        }

        $graphIds = [];
        foreach ($spec['graphs'] ?? [] as $graph) {
            if (is_array($graph) && isset($graph['id']) && is_string($graph['id']) && $graph['id'] !== '') {
                $graphIds[$graph['id']] = $graph;
            }
        }

        $pageKeys = [];
        $ids = [];
        foreach ($spec['pages'] as $i => $page) {
            $label = 'Page #' . ($i + 1);
            if (preg_match(self::SLUG_REGEX, $page['id']) !== 1) {
                $errors[] = "{$label}: id must be lowercase letters, digits and \"_\".";
            } elseif (isset($ids[$page['id']])) {
                $errors[] = "{$label}: id \"{$page['id']}\" is already used by another page or widget.";
            }
            $ids[$page['id']] = true;
            if (preg_match(self::PAGE_PATH_REGEX, $page['path']) !== 1) {
                $errors[] = "{$label}: path must start with / and use lowercase segments.";
            } elseif ($page['area'] === 'public') {
                foreach (self::RESERVED_PUBLIC_PREFIXES as $prefix) {
                    if ($page['path'] === $prefix || str_starts_with($page['path'], $prefix . '/')) {
                        $errors[] = "{$label}: public path cannot start with {$prefix}.";
                        break;
                    }
                }
            }
            $key = $page['area'] . ' ' . $page['path'];
            if (isset($pageKeys[$key])) {
                $errors[] = "{$label}: another {$page['area']} page already uses {$page['path']}.";
            }
            $pageKeys[$key] = true;
            if ($page['area'] === 'public' && $page['permission'] !== '') {
                $errors[] = "{$label}: public pages cannot require a permission.";
            } elseif ($page['permission'] !== '' && in_array($page['area'], ['server', 'vds', 'webspace'], true)) {
                $isDeclared = in_array($page['permission'], $subuserPerms, true) || in_array($page['permission'], $adminPerms, true);
                $isCore = preg_match('/^[a-z]+\.[a-z_]+$/', $page['permission']) === 1;
                if (!$isDeclared && !$isCore) {
                    $errors[] = "{$label}: permission \"{$page['permission']}\" is not declared.";
                }
            } elseif ($page['permission'] !== '' && !in_array($page['permission'], $adminPerms, true)) {
                $errors[] = "{$label}: permission \"{$page['permission']}\" is not declared in Permissions.";
            }
            $errors = array_merge($errors, self::validateBlocks($label, $page['blocks'], $routeIds, $settingNames, $graphIds, $page['area']));
        }

        foreach ($spec['widgets'] as $i => $widget) {
            $label = 'Widget #' . ($i + 1);
            if (preg_match(self::SLUG_REGEX, $widget['id']) !== 1) {
                $errors[] = "{$label}: id must be lowercase letters, digits and \"_\".";
            } elseif (isset($ids[$widget['id']])) {
                $errors[] = "{$label}: id \"{$widget['id']}\" is already used by another page or widget.";
            }
            $ids[$widget['id']] = true;
            if (preg_match(self::WIDGET_SLUG_REGEX, $widget['page']) !== 1 || preg_match(self::WIDGET_SLUG_REGEX, $widget['location']) !== 1) {
                $errors[] = "{$label}: pick a page slug and a location.";
            }
            $errors = array_merge($errors, self::validateBlocks($label, $widget['blocks'], $routeIds, $settingNames, $graphIds, PluginBuilderGenerator::widgetArea($widget['page'])));
        }

        $customEventIds = [];
        foreach ($spec['custom_events'] ?? [] as $i => $custom) {
            $label = 'Custom event #' . ($i + 1);
            if (preg_match(self::EVENT_REGEX, $custom['id'] ?? '') !== 1 || isset($customEventIds[$custom['id']])) {
                $errors[] = "{$label}: id must be a unique event name (letters, digits, :, ., -).";
            }
            $customEventIds[$custom['id']] = true;
        }

        $eventIds = [];
        foreach ($spec['events'] as $i => $event) {
            $label = 'Event hook #' . ($i + 1);
            if (preg_match(self::SLUG_REGEX, $event['id']) !== 1 || isset($eventIds[$event['id']])) {
                $errors[] = "{$label}: id must be unique lowercase letters, digits and \"_\".";
            }
            $eventIds[$event['id']] = true;
            if (preg_match(self::EVENT_REGEX, $event['event']) !== 1) {
                $errors[] = "{$label}: choose an event.";
            }
            if ($event['action'] === 'custom') {
                $errors = array_merge($errors, PluginBuilderGenerator::snippetErrors($event['code'], $label));
            }
            if ($event['action'] === 'graph') {
                $graphId = (string) ($event['graph_id'] ?? '');
                if ($graphId !== '' && !in_array($graphId, array_column($spec['graphs'] ?? [], 'id'), true)) {
                    $errors[] = "{$label}: pick a logic graph that exists.";
                }
            }
        }

        $cronIds = [];
        foreach ($spec['crons'] as $i => $cron) {
            $label = 'Cron job #' . ($i + 1);
            if (preg_match(self::SLUG_REGEX, $cron['id']) !== 1 || isset($cronIds[$cron['id']])) {
                $errors[] = "{$label}: id must be unique lowercase letters, digits and \"_\".";
            }
            $cronIds[$cron['id']] = true;
            if (preg_match(self::INTERVAL_REGEX, $cron['interval']) !== 1) {
                $errors[] = "{$label}: interval must look like 5M, 1H, 1D or 1W.";
            }
            if ($cron['action'] === 'custom') {
                $errors = array_merge($errors, PluginBuilderGenerator::snippetErrors($cron['code'], $label));
            }
        }

        $graphIds = array_column($spec['graphs'], 'id');
        $routeIds = array_column($spec['routes'], 'id');
        $widgetIds = array_column($spec['widgets'], 'id');
        $hookIds = [];
        foreach ($spec['hooks'] as $i => $hook) {
            $label = 'Hook #' . ($i + 1);
            if ($hook['id'] === '' || preg_match('/^[A-Za-z][A-Za-z0-9_]{0,47}$/', $hook['id']) !== 1) {
                $errors[] = "{$label}: id must be 1-48 letters, digits or underscores, starting with a letter.";
            } elseif (isset($hookIds[$hook['id']])) {
                $errors[] = "{$label}: hook id \"{$hook['id']}\" is already used.";
            } else {
                $hookIds[$hook['id']] = true;
            }
            if ($hook['target'] === '' || preg_match('/^[A-Za-z][A-Za-z0-9_.:\\-]{0,119}$/', $hook['target']) !== 1) {
                $errors[] = "{$label}: target is required and may only contain letters, digits, \"_\", \".\", \":\" and \"-\".";
            }
            if ($hook['graph_id'] !== '' && !in_array($hook['graph_id'], $graphIds, true)) {
                $errors[] = "{$label}: graph \"{$hook['graph_id']}\" was not found.";
            }
            if ($hook['route_id'] !== '' && !in_array($hook['route_id'], $routeIds, true)) {
                $errors[] = "{$label}: route \"{$hook['route_id']}\" was not found.";
            }
            if ($hook['widget_id'] !== '' && !in_array($hook['widget_id'], $widgetIds, true)) {
                $errors[] = "{$label}: widget \"{$hook['widget_id']}\" was not found.";
            }
        }

        $mailNames = [];
        foreach ($spec['mail_templates'] as $i => $mail) {
            $label = 'Mail template #' . ($i + 1);
            if ($mail['name'] === '' || preg_match(self::IDENTIFIER_REGEX, $mail['name']) !== 1) {
                $errors[] = "{$label}: name must look like a plugin identifier.";
            } elseif (isset($mailNames[$mail['name']])) {
                $errors[] = "{$label}: name \"{$mail['name']}\" is already used.";
            } else {
                $mailNames[$mail['name']] = true;
            }
            if ($mail['subject'] === '') {
                $errors[] = "{$label}: subject is required.";
            }
            if ($mail['body'] === '') {
                $errors[] = "{$label}: body is required.";
            }
        }

        foreach ($spec['middleware'] ?? [] as $i => $mw) {
            $label = 'Middleware #' . ($i + 1);
            if (preg_match(self::SLUG_REGEX, (string) ($mw['id'] ?? '')) !== 1) {
                $errors[] = "{$label}: id must be lowercase letters, digits and \"_\".";
            }
            if (trim((string) ($mw['code'] ?? '')) !== '') {
                $errors = array_merge($errors, PluginBuilderGenerator::snippetErrors((string) $mw['code'], $label));
            }
        }
        foreach ($spec['commands'] ?? [] as $i => $cmd) {
            $label = 'CLI command #' . ($i + 1);
            if (preg_match(self::SLUG_REGEX, (string) ($cmd['id'] ?? '')) !== 1) {
                $errors[] = "{$label}: id must be lowercase letters, digits and \"_\".";
            }
            if (trim((string) ($cmd['name'] ?? '')) === '') {
                $errors[] = "{$label}: name is required.";
            }
            if (($cmd['action'] ?? 'custom') === 'custom' && trim((string) ($cmd['code'] ?? '')) !== '') {
                $errors = array_merge($errors, PluginBuilderGenerator::snippetErrors((string) $cmd['code'], $label));
            }
        }
        foreach ($spec['power_actions'] ?? [] as $i => $action) {
            $label = 'Power action #' . ($i + 1);
            if (preg_match(self::SLUG_REGEX, (string) ($action['id'] ?? '')) !== 1) {
                $errors[] = "{$label}: id must be lowercase letters, digits and \"_\".";
            }
            if (!in_array((string) ($action['target'] ?? ''), self::ACTION_HOOKS, true)) {
                $errors[] = "{$label}: pick a Power SDK action target.";
            }
        }
        if (($spec['theme']['enabled'] ?? false) && trim((string) ($spec['theme']['tokens_json'] ?? '')) !== '') {
            json_decode((string) $spec['theme']['tokens_json'], true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                $errors[] = 'Theme tokens must be valid JSON.';
            }
        }
        if (($spec['ui_pack']['enabled'] ?? false) && trim((string) ($spec['ui_pack']['overrides_json'] ?? '')) !== '') {
            json_decode((string) $spec['ui_pack']['overrides_json'], true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                $errors[] = 'UI pack overrides must be valid JSON.';
            }
        }

        $errors = array_merge($errors, PluginBuilderGraph::validate($spec));

        return array_values(array_unique($errors));
    }

    /**
     * Depth-first list of every block, including the ones inside containers.
     *
     * @param list<array<string, mixed>> $blocks
     *
     * @return list<array<string, mixed>>
     */
    public static function flattenBlocks(array $blocks): array
    {
        $out = [];
        foreach ($blocks as $block) {
            $out[] = $block;
            foreach ($block['children'] as $column) {
                $out = array_merge($out, self::flattenBlocks($column));
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $p
     *
     * @return array{name: string, display_name: string, description: string}
     */
    public static function normalizePermission(array $p): array
    {
        return [
            'name' => self::str($p['name'] ?? ''),
            'display_name' => self::str($p['display_name'] ?? '', 120),
            'description' => self::str($p['description'] ?? '', 300),
        ];
    }

    /**
     * Plugin icons in conf.yml must be an http(s) URL. Lucide names (used for pages)
     * and empty values fall back to the default marketplace icon.
     */
    public static function normalizePluginIcon(mixed $icon): string
    {
        $icon = self::str($icon, 300);
        if ($icon === '' || self::isHttpUrl($icon)) {
            return $icon === '' ? self::DEFAULT_ICON : $icon;
        }
        if (preg_match('/^[a-z0-9][a-z0-9_-]{0,62}$/', $icon) === 1) {
            return self::DEFAULT_ICON;
        }

        return $icon;
    }

    public static function isRestrictedPublicHandler(string $handler): bool
    {
        return in_array($handler, self::PUBLIC_BLOCKED_HANDLERS, true);
    }

    public static function isHttpUrl(string $url): bool
    {
        return preg_match('#^https?://[^\s"\'<>]+$#i', $url) === 1 && filter_var($url, FILTER_VALIDATE_URL) !== false;
    }

    public static function isSafeLink(string $url): bool
    {
        if (self::isHttpUrl($url)) {
            return true;
        }

        return preg_match('#^/(?!/)[A-Za-z0-9_\-./{}?=&%]*$#', $url) === 1 && !str_contains($url, '..');
    }

    /**
     * How many child columns a container block holds.
     *
     * @param array<string, mixed> $props
     */
    public static function childSlotCount(string $type, array $props): int
    {
        return match ($type) {
            'grid' => max(2, min(4, (int) ($props['columns'] ?? 2))),
            'tabs' => max(1, min(8, count($props['tabs'] ?? []))),
            'section', 'stack', 'modal' => 1,
            default => 0,
        };
    }

    /**
     * @param array<string, mixed> $p
     *
     * @return array{source: string, route: string, graph_id: string, field: string}
     */
    public static function bindProps(array $p): array
    {
        $route = self::str($p['route'] ?? '');
        $graphId = self::str($p['graph_id'] ?? '');
        $source = self::oneOf($p['source'] ?? '', ['static', 'route', 'graph'], '');
        if ($source === '') {
            $source = $graphId !== '' ? 'graph' : ($route !== '' ? 'route' : 'static');
        }

        return [
            'source' => $source,
            'route' => $route,
            'graph_id' => $graphId,
            'field' => self::str($p['field'] ?? '', 80),
        ];
    }

    /**
     * @return array{enabled: bool, id: string, name: string, css: string, tokens_json: string}
     */
    private static function normalizeTheme(mixed $raw): array
    {
        $theme = is_array($raw) ? $raw : [];

        return [
            'enabled' => (bool) ($theme['enabled'] ?? false),
            'id' => self::str($theme['id'] ?? 'default', 40) ?: 'default',
            'name' => self::str($theme['name'] ?? 'Studio Theme', 120) ?: 'Studio Theme',
            'css' => self::str($theme['css'] ?? '', 80000),
            'tokens_json' => self::str($theme['tokens_json'] ?? '', 80000),
        ];
    }

    /**
     * @return array{enabled: bool, id: string, name: string, overrides_json: string}
     */
    private static function normalizeUiPack(mixed $raw): array
    {
        $pack = is_array($raw) ? $raw : [];

        return [
            'enabled' => (bool) ($pack['enabled'] ?? false),
            'id' => self::str($pack['id'] ?? 'default', 40) ?: 'default',
            'name' => self::str($pack['name'] ?? 'Studio UI Pack', 120) ?: 'Studio UI Pack',
            'overrides_json' => self::str($pack['overrides_json'] ?? '', 80000),
        ];
    }

    /**
     * @param array<string, mixed> $route
     * @param array<string, array<string, mixed>> $settings
     * @param array<string, array<string, mixed>> $tables
     *
     * @return list<string>
     */
    private static function validateHandler(string $label, array $route, array $settings, array $tables): array
    {
        $errors = [];
        $config = $route['config'];
        if ($route['area'] === 'public' && in_array($route['handler'], self::PUBLIC_BLOCKED_HANDLERS, true)) {
            $errors[] = "{$label}: public routes cannot use the {$route['handler']} handler.";
        }
        switch ($route['handler']) {
            case 'json':
                if ($config['json'] !== '') {
                    $decoded = json_decode($config['json'], true);
                    if (!is_array($decoded)) {
                        $errors[] = "{$label}: response must be a JSON object or array.";
                    }
                }
                break;
            case 'settings_read':
            case 'settings_write':
                if ($route['handler'] === 'settings_write' && $config['keys'] === [] && $settings === []) {
                    $errors[] = "{$label}: pick at least one setting.";
                }
                foreach ($config['keys'] as $key) {
                    if (!isset($settings[$key])) {
                        $errors[] = "{$label}: setting \"{$key}\" does not exist.";
                    } elseif ($route['area'] === 'server' && ($settings[$key]['scope'] ?? 'global') !== 'server' && $route['handler'] === 'settings_write') {
                        $errors[] = "{$label}: server routes can only change server-scoped settings.";
                    }
                }
                if ($route['handler'] === 'settings_write' && $route['method'] === 'GET') {
                    $errors[] = "{$label}: saving settings needs POST, PUT or PATCH.";
                }
                break;
            case 'console':
                if ($route['area'] !== 'server') {
                    $errors[] = "{$label}: console commands need a server route.";
                }
                if (trim($config['command']) === '' || preg_match('/[\r\n]/', $config['command']) === 1) {
                    $errors[] = "{$label}: enter one console command.";
                }
                if ($route['method'] === 'GET') {
                    $errors[] = "{$label}: console commands need POST.";
                }
                break;
            case 'db_list':
            case 'db_insert':
                if (!isset($tables[$config['table']])) {
                    $errors[] = "{$label}: choose a table from the Database tab.";
                }
                if ($route['handler'] === 'db_insert' && $route['method'] === 'GET') {
                    $errors[] = "{$label}: inserting rows needs POST.";
                }
                if ($route['area'] === 'public' && $route['handler'] === 'db_insert') {
                    $errors[] = "{$label}: public routes cannot insert rows.";
                }
                break;
            case 'custom':
                if (trim($config['code']) === '') {
                    $errors[] = "{$label}: custom handlers need PHP code.";
                } else {
                    $errors = array_merge($errors, PluginBuilderGenerator::snippetErrors($config['code'], $label));
                }
                break;
            case 'graph':
                if (trim((string) ($config['graph_id'] ?? '')) === '') {
                    $errors[] = "{$label}: pick a logic graph.";
                }
                break;
        }

        return $errors;
    }

    /**
     * @param list<array<string, mixed>> $blocks
     * @param array<string, array<string, mixed>> $routes
     * @param array<string, array<string, mixed>> $settings
     * @param array<string, array<string, mixed>> $graphs
     *
     * @return list<string>
     */
    private static function validateBlocks(string $label, array $blocks, array $routes, array $settings, array $graphs, string $surface): array
    {
        $errors = [];
        $checkScope = static function (string $key) use ($label, $settings, $surface, &$errors): void {
            if (!isset($settings[$key])) {
                return;
            }
            $scope = $settings[$key]['scope'];
            if ($surface === 'admin' && $scope === 'server') {
                $errors[] = "{$label}: server-scoped setting \"{$key}\" can only be edited from a server page or widget.";
            } elseif ($surface === 'server' && $scope !== 'server') {
                $errors[] = "{$label}: setting \"{$key}\" is global; server pages can only edit server-scoped settings.";
            } elseif (!in_array($surface, ['admin', 'server'], true)) {
                $errors[] = "{$label}: settings can only be edited from admin or server pages and widgets.";
            }
        };
        foreach (self::flattenBlocks($blocks) as $block) {
            $props = $block['props'];
            $type = $block['type'];
            $source = (string) ($props['source'] ?? '');
            $needsRoute = ($source === 'route' && in_array($type, ['table', 'data_table', 'list', 'stat', 'code', 'chart', 'file'], true))
                || ($type === 'table' && $source !== 'graph' && $source !== 'static' && ($props['route'] ?? '') !== '')
                || ($type === 'data_table' && $source !== 'graph' && $source !== 'static' && ($props['route'] ?? '') !== '')
                || ($type === 'stat' && ($props['route'] ?? '') !== '' && $source !== 'graph')
                || ($type === 'code' && ($props['route'] ?? '') !== '' && $source !== 'graph')
                || ($type === 'chart' && $source === 'route')
                || ($type === 'list' && $source === 'route')
                || ($type === 'file' && ($props['target'] ?? '') === 'route')
                || ($type === 'button' && $props['action'] === 'route')
                || ($type === 'form' && $props['target'] === 'route')
                || (in_array($type, ['toggle', 'select'], true) && $props['target'] === 'route');
            if ($needsRoute && ($props['route'] ?? '') === '') {
                // Not wired yet — adding the block must still produce a valid draft.
            } elseif ($needsRoute && !isset($routes[$props['route']])) {
                $errors[] = "{$label}: a {$type} block is linked to a route that does not exist.";
            } elseif ($needsRoute) {
                $bound = $routes[$props['route']];
                if ($surface === 'public' && ($bound['area'] ?? '') !== 'public') {
                    $errors[] = "{$label}: public pages and widgets can only use public routes.";
                }
                if ($surface === 'public' && in_array($bound['handler'] ?? '', self::PUBLIC_BLOCKED_HANDLERS, true)) {
                    $errors[] = "{$label}: public pages cannot use the {$bound['handler']} handler.";
                }
            }
            $needsSetting = (in_array($type, ['toggle', 'select'], true) && $props['target'] === 'setting');
            if ($needsSetting && ($props['setting'] ?? '') === '') {
                // Not wired yet.
            } elseif ($needsSetting && !isset($settings[$props['setting']])) {
                $errors[] = "{$label}: a {$type} block is linked to a setting that does not exist.";
            } elseif ($needsSetting) {
                $checkScope($props['setting']);
            }
            if ($type === 'form' && $props['target'] === 'settings') {
                foreach ($props['fields'] as $field) {
                    if (!isset($settings[$field['name']])) {
                        $errors[] = "{$label}: form field \"{$field['name']}\" is not a plugin setting.";
                    } else {
                        $checkScope($field['name']);
                    }
                }
            }
            if (in_array($type, ['table', 'data_table'], true)) {
                foreach ($props['row_actions'] ?? [] as $action) {
                    if (!is_array($action)) {
                        continue;
                    }
                    $actionRoute = (string) ($action['route'] ?? '');
                    if ($actionRoute === '') {
                        continue;
                    }
                    if (!isset($routes[$actionRoute])) {
                        $errors[] = "{$label}: a table row action is linked to a route that does not exist.";
                        continue;
                    }
                    $bound = $routes[$actionRoute];
                    if ($surface === 'public' && ($bound['area'] ?? '') !== 'public') {
                        $errors[] = "{$label}: public pages and widgets can only use public routes.";
                    }
                    if ($surface === 'public' && in_array($bound['handler'] ?? '', self::PUBLIC_BLOCKED_HANDLERS, true)) {
                        $errors[] = "{$label}: public pages cannot use the {$bound['handler']} handler.";
                    }
                }
            }
            if ($type === 'detail_panel') {
                foreach (['versions_route', 'install_route'] as $routeKey) {
                    $actionRoute = (string) ($props[$routeKey] ?? '');
                    if ($actionRoute === '') {
                        continue;
                    }
                    if (!isset($routes[$actionRoute])) {
                        $errors[] = "{$label}: detail panel {$routeKey} is linked to a route that does not exist.";
                        continue;
                    }
                    $bound = $routes[$actionRoute];
                    if ($surface === 'public' && ($bound['area'] ?? '') !== 'public') {
                        $errors[] = "{$label}: public pages and widgets can only use public routes.";
                    }
                    if ($surface === 'public' && in_array($bound['handler'] ?? '', self::PUBLIC_BLOCKED_HANDLERS, true)) {
                        $errors[] = "{$label}: public pages cannot use the {$bound['handler']} handler.";
                    }
                }
            }
            if ($type === 'embed' && $props['url'] !== '' && !self::isHttpUrl($props['url'])) {
                $errors[] = "{$label}: embeds need an http(s) URL.";
            }
            if ($type === 'button' && $props['action'] === 'navigate' && $props['url'] !== '' && !self::isSafeLink($props['url'])) {
                $errors[] = "{$label}: navigation buttons need a panel path or http(s) URL.";
            }
            if ($type === 'button' && $props['action'] === 'console' && $surface === 'public') {
                $errors[] = "{$label}: public pages cannot run console commands.";
            } elseif ($type === 'button' && $props['action'] === 'console' && (trim($props['command']) === '' || preg_match('/[\r\n]/', $props['command']) === 1)) {
                $errors[] = "{$label}: console buttons need one command.";
            }
            $graphId = (string) ($props['graph_id'] ?? '');
            $needsGraph = $source === 'graph' || ($type === 'button' && ($props['action'] ?? '') === 'graph') || ($type === 'file' && ($props['target'] ?? '') === 'graph');
            if ($needsGraph && $graphId !== '' && !isset($graphs[$graphId])) {
                $errors[] = "{$label}: a {$type} block is linked to a logic graph that does not exist.";
            }
            if ($needsGraph && $graphId !== '' && isset($graphs[$graphId]) && $surface === 'public') {
                foreach (($graphs[$graphId]['nodes'] ?? []) as $node) {
                    $nodeType = is_array($node) ? (string) ($node['type'] ?? '') : '';
                    if (in_array($nodeType, \App\Plugins\PluginGraphRuntime::PUBLIC_BLOCKED_TYPES, true)) {
                        $errors[] = "{$label}: public pages cannot use a graph that contains {$nodeType}.";
                        break;
                    }
                }
            }
            if ($type === 'image' && ($props['src'] ?? '') !== '' && !self::isSafeLink((string) $props['src']) && !self::isHttpUrl((string) $props['src'])) {
                $errors[] = "{$label}: images need a panel path or http(s) URL.";
            }
        }

        return $errors;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function normalizeBlocks(mixed $raw, int $depth, int &$count): array
    {
        if (!is_array($raw) || $depth >= self::MAX_DEPTH) {
            return [];
        }
        $out = [];
        foreach (array_values($raw) as $block) {
            if (!is_array($block) || $count >= self::MAX_BLOCKS) {
                continue;
            }
            $type = self::oneOf($block['type'] ?? '', self::BLOCK_TYPES, '');
            if ($type === '') {
                continue;
            }
            ++$count;
            $id = self::str($block['id'] ?? '', 40);
            if (preg_match('/^[A-Za-z0-9_\-]{1,40}$/', $id) !== 1) {
                $id = 'b' . substr(hash('sha256', $type . $count . json_encode($block)), 0, 10);
            }
            $props = self::normalizeProps($type, is_array($block['props'] ?? null) ? $block['props'] : []);
            $children = [];
            if (in_array($type, self::CONTAINER_BLOCKS, true)) {
                $rawChildren = is_array($block['children'] ?? null) ? array_values($block['children']) : [];
                $columns = self::childSlotCount($type, $props);
                for ($c = 0; $c < $columns; ++$c) {
                    $children[] = self::normalizeBlocks($rawChildren[$c] ?? [], $depth + 1, $count);
                }
            }
            $out[] = [
                'id' => $id,
                'type' => $type,
                'props' => $props,
                'children' => $children,
            ];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $p
     *
     * @return array<string, mixed>
     */
    private static function normalizeProps(string $type, array $p): array
    {
        $tone = self::oneOf($p['tone'] ?? 'neutral', self::TONES, 'neutral');

        return match ($type) {
            'section' => ['title' => self::str($p['title'] ?? '', 120), 'description' => self::str($p['description'] ?? '', 300)],
            'stack' => ['direction' => self::oneOf($p['direction'] ?? 'vertical', ['vertical', 'horizontal'], 'vertical'), 'gap' => self::oneOf($p['gap'] ?? 'md', ['sm', 'md', 'lg'], 'md')],
            'tabs' => ['tabs' => self::normalizeTabItems($p['tabs'] ?? [])],
            'grid' => ['columns' => max(2, min(4, (int) ($p['columns'] ?? 2)))],
            'heading' => ['text' => self::str($p['text'] ?? 'Heading', 200), 'level' => max(1, min(3, (int) ($p['level'] ?? 2)))],
            'text' => ['text' => self::str($p['text'] ?? '', 5000)],
            'stat' => array_merge([
                'label' => self::str($p['label'] ?? 'Metric', 80),
                'value' => self::str($p['value'] ?? '0', 80),
                'hint' => self::str($p['hint'] ?? '', 120),
            ], self::bindProps($p)),
            'badges' => ['items' => self::mapList($p['items'] ?? [], static fn (array $i): array => [
                'label' => self::str($i['label'] ?? '', 60),
                'tone' => self::oneOf($i['tone'] ?? 'neutral', self::TONES, 'neutral'),
            ])],
            'table' => array_merge([
                'columns' => self::mapList($p['columns'] ?? [], static fn (array $c): array => [
                    'key' => self::str($c['key'] ?? '', 80),
                    'label' => self::str($c['label'] ?? ($c['key'] ?? ''), 80),
                ]),
                'empty' => self::str($p['empty'] ?? 'Nothing here yet.', 200),
                'search' => self::normalizeTableSearch($p['search'] ?? null),
                'row_actions' => self::normalizeTableRowActions($p['row_actions'] ?? []),
            ], self::bindProps($p)),
            'data_table' => array_merge([
                'columns' => self::mapList($p['columns'] ?? [], static fn (array $c): array => [
                    'key' => self::str($c['key'] ?? '', 80),
                    'label' => self::str($c['label'] ?? ($c['key'] ?? ''), 80),
                ]),
                'empty' => self::str($p['empty'] ?? 'Nothing here yet.', 200),
                'icon_key' => self::str($p['icon_key'] ?? '', 80),
                'pagination' => (bool) ($p['pagination'] ?? true),
                'detail_panel' => self::str($p['detail_panel'] ?? '', 40),
                'row_actions' => self::normalizeTableRowActions($p['row_actions'] ?? []),
            ], self::bindProps($p)),
            'filter_bar' => [
                'target_table' => self::str($p['target_table'] ?? '', 40),
                'submit' => self::str($p['submit'] ?? 'Search', 60) ?: 'Search',
                'fields' => self::mapList($p['fields'] ?? [], static fn (array $f): array => [
                    'name' => self::str($f['name'] ?? '', 48),
                    'label' => self::str($f['label'] ?? ($f['name'] ?? ''), 120),
                    'type' => self::oneOf($f['type'] ?? 'text', ['text', 'number', 'select'], 'text'),
                    'placeholder' => self::str($f['placeholder'] ?? '', 120),
                    'required' => (bool) ($f['required'] ?? false),
                    'options' => self::strList($f['options'] ?? [], 50, 120),
                ]),
            ],
            'detail_panel' => [
                'title' => self::str($p['title'] ?? 'Details', 120) ?: 'Details',
                'versions_route' => self::str($p['versions_route'] ?? '', 64),
                'install_route' => self::str($p['install_route'] ?? '', 64),
                'map' => self::normalizeStringMap($p['map'] ?? ['project_id' => 'id']),
                'version_id_key' => self::str($p['version_id_key'] ?? 'id', 80) ?: 'id',
                'version_label_key' => self::str($p['version_label_key'] ?? 'name', 80) ?: 'name',
                'install_map' => self::normalizeStringMap($p['install_map'] ?? ['version_id' => 'id']),
                'install_label' => self::str($p['install_label'] ?? 'Install', 80) ?: 'Install',
                'empty' => self::str($p['empty'] ?? 'Select a row to see versions.', 200),
            ],
            'list' => array_merge([
                'title_key' => self::str($p['title_key'] ?? 'name', 80),
                'subtitle_key' => self::str($p['subtitle_key'] ?? '', 80),
                'empty' => self::str($p['empty'] ?? 'Nothing here yet.', 200),
            ], self::bindProps($p)),
            'chart' => array_merge([
                'chart' => self::oneOf($p['chart'] ?? 'bar', ['bar', 'line', 'pie'], 'bar'),
                'label_key' => self::str($p['label_key'] ?? 'label', 80),
                'value_key' => self::str($p['value_key'] ?? 'value', 80),
                'empty' => self::str($p['empty'] ?? 'No data yet.', 200),
            ], self::bindProps($p)),
            'image' => [
                'src' => self::str($p['src'] ?? '', 500),
                'alt' => self::str($p['alt'] ?? '', 200),
                'fit' => self::oneOf($p['fit'] ?? 'contain', ['contain', 'cover'], 'contain'),
                'height' => max(40, min(1200, (int) ($p['height'] ?? 180))),
            ],
            'modal' => [
                'label' => self::str($p['label'] ?? 'Open', 80),
                'title' => self::str($p['title'] ?? '', 120),
                'variant' => self::oneOf($p['variant'] ?? 'outline', ['primary', 'outline', 'danger'], 'outline'),
            ],
            'file' => array_merge([
                'label' => self::str($p['label'] ?? 'Choose file', 120),
                'accept' => self::str($p['accept'] ?? '', 200),
                'multiple' => (bool) ($p['multiple'] ?? false),
                'target' => self::oneOf($p['target'] ?? 'route', ['route', 'setting', 'graph'], 'route'),
                'setting' => self::str($p['setting'] ?? ''),
            ], self::bindProps($p)),
            'keyvalue' => ['items' => self::mapList($p['items'] ?? [], static fn (array $i): array => [
                'key' => self::str($i['key'] ?? '', 80),
                'value' => self::str($i['value'] ?? '', 300),
            ])],
            'alert' => ['tone' => $tone === 'neutral' ? 'info' : $tone, 'title' => self::str($p['title'] ?? '', 120), 'text' => self::str($p['text'] ?? '', 1000)],
            'divider' => [],
            'spacer' => ['size' => self::oneOf($p['size'] ?? 'md', ['sm', 'md', 'lg'], 'md')],
            'code' => array_merge(['text' => self::str($p['text'] ?? '', 10000), 'title' => self::str($p['title'] ?? '', 120)], self::bindProps($p)),
            'embed' => ['url' => self::str($p['url'] ?? '', 500), 'height' => max(80, min(2000, (int) ($p['height'] ?? 320))), 'title' => self::str($p['title'] ?? 'Embedded content', 120)],
            'button' => [
                'label' => self::str($p['label'] ?? 'Run', 80),
                'variant' => self::oneOf($p['variant'] ?? 'primary', ['primary', 'outline', 'danger'], 'primary'),
                'action' => self::oneOf($p['action'] ?? 'toast', self::BUTTON_ACTIONS, 'toast'),
                'route' => self::str($p['route'] ?? ''),
                'graph_id' => self::str($p['graph_id'] ?? ''),
                'command' => self::str($p['command'] ?? '', 500),
                'url' => self::str($p['url'] ?? '', 500),
                'message' => self::str($p['message'] ?? '', 300),
                'confirm' => self::str($p['confirm'] ?? '', 300),
                'output' => self::str($p['output'] ?? '', 40),
                'refresh_table' => self::str($p['refresh_table'] ?? '', 40),
            ],
            'form' => [
                'title' => self::str($p['title'] ?? '', 120),
                'submit' => self::str($p['submit'] ?? 'Save', 60),
                'target' => self::oneOf($p['target'] ?? 'route', ['route', 'settings'], 'route'),
                'route' => self::str($p['route'] ?? ''),
                'refresh_table' => self::str($p['refresh_table'] ?? '', 40),
                'fields' => self::mapList($p['fields'] ?? [], static fn (array $f): array => [
                    'name' => self::str($f['name'] ?? '', 48),
                    'label' => self::str($f['label'] ?? ($f['name'] ?? ''), 120),
                    'type' => self::oneOf($f['type'] ?? 'text', ['text', 'number', 'email', 'url', 'textarea', 'password', 'toggle', 'select'], 'text'),
                    'placeholder' => self::str($f['placeholder'] ?? '', 120),
                    'required' => (bool) ($f['required'] ?? false),
                    'options' => self::strList($f['options'] ?? [], 50, 120),
                ]),
            ],
            'toggle', 'select' => [
                'label' => self::str($p['label'] ?? 'Option', 120),
                'description' => self::str($p['description'] ?? '', 300),
                'target' => self::oneOf($p['target'] ?? 'setting', ['setting', 'route'], 'setting'),
                'setting' => self::str($p['setting'] ?? ''),
                'route' => self::str($p['route'] ?? ''),
                'options' => self::strList($p['options'] ?? [], 50, 120),
            ],
            default => [],
        };
    }

    /**
     * @return list<array{id: string, label: string}>
     */
    private static function normalizeTabItems(mixed $raw): array
    {
        $items = self::mapList(is_array($raw) ? $raw : [], static function (array $t): array {
            $label = self::str($t['label'] ?? $t['name'] ?? $t['id'] ?? '', 80);
            $id = self::str($t['id'] ?? '', 40);
            if (preg_match('/^[A-Za-z0-9_\-]{1,40}$/', $id) !== 1) {
                $id = 'tab_' . substr(hash('sha256', $label), 0, 8);
            }

            return ['id' => $id, 'label' => $label !== '' ? $label : $id];
        });
        if ($items === []) {
            $items = [
                ['id' => 'tab_one', 'label' => 'Tab 1'],
                ['id' => 'tab_two', 'label' => 'Tab 2'],
            ];
        }

        return array_slice($items, 0, 8);
    }

    /**
     * @return array<string, string>
     */
    private static function normalizeStringMap(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $map = [];
        foreach ($raw as $bodyKey => $rowKey) {
            $body = self::str(is_string($bodyKey) ? $bodyKey : (string) $bodyKey, 40);
            $row = self::str($rowKey, 80);
            if ($body === '' || $row === '' || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $body) !== 1) {
                continue;
            }
            $map[$body] = $row;
        }

        return $map;
    }

    /**
     * @return array{enabled: bool, param: string, placeholder: string}
     */
    private static function normalizeTableSearch(mixed $raw): array
    {
        $search = is_array($raw) ? $raw : [];

        return [
            'enabled' => (bool) ($search['enabled'] ?? false),
            'param' => self::str($search['param'] ?? 'query', 40) ?: 'query',
            'placeholder' => self::str($search['placeholder'] ?? 'Search…', 120) ?: 'Search…',
        ];
    }

    /**
     * @return list<array{id: string, label: string, route: string, confirm: string, map: array<string, string>}>
     */
    private static function normalizeTableRowActions(mixed $raw): array
    {
        return self::mapList(is_array($raw) ? $raw : [], static function (array $action): array {
            $mapRaw = is_array($action['map'] ?? null) ? $action['map'] : [];
            $map = [];
            foreach ($mapRaw as $bodyKey => $rowKey) {
                $body = self::str(is_string($bodyKey) ? $bodyKey : (string) $bodyKey, 40);
                $row = self::str($rowKey, 80);
                if ($body === '' || $row === '' || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $body) !== 1) {
                    continue;
                }
                $map[$body] = $row;
            }
            $id = self::str($action['id'] ?? '', 40);
            if ($id === '') {
                $id = 'action_' . substr(hash('sha256', (string) ($action['label'] ?? 'row')), 0, 8);
            }

            return [
                'id' => $id,
                'label' => self::str($action['label'] ?? 'Run', 80) ?: 'Run',
                'route' => self::str($action['route'] ?? '', 64),
                'confirm' => self::str($action['confirm'] ?? '', 300),
                'map' => $map,
            ];
        });
    }

    private static function slugIdentifier(mixed $value): string
    {
        $value = strtolower(self::str($value, 48));
        $value = preg_replace('/[^a-z0-9_]+/', '_', $value) ?? '';
        $value = trim($value, '_');
        if ($value !== '' && preg_match('/^[a-z]/', $value) !== 1) {
            $value = 'p' . $value;
        }

        return mb_substr($value, 0, 48);
    }

    /**
     * Accept a JSON object/array from the editor or a JSON string.
     */
    private static function jsonString(mixed $value, int $max = 20000): string
    {
        if (is_array($value)) {
            $encoded = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $value = $encoded === false ? '' : $encoded;
        }

        return self::str($value, $max);
    }

    private static function str(mixed $value, int $max = 64): string
    {
        if (!is_scalar($value)) {
            return '';
        }
        $value = trim(str_replace("\0", '', (string) $value));

        return mb_substr($value, 0, $max);
    }

    private static function scalarString(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        return self::str($value, 2000);
    }

    private static function numOrNull(mixed $value): int | float | null
    {
        if ($value === null || $value === '' || !is_numeric($value)) {
            return null;
        }

        return $value + 0;
    }

    /**
     * @param list<string> $allowed
     */
    private static function oneOf(mixed $value, array $allowed, string $fallback): string
    {
        return is_string($value) && in_array($value, $allowed, true) ? $value : $fallback;
    }

    /**
     * @return list<string>
     */
    private static function strList(mixed $value, int $limit, int $max = 64): array
    {
        if (!is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $item) {
            $item = self::str($item, $max);
            if ($item !== '' && !in_array($item, $out, true)) {
                $out[] = $item;
            }
            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function mapList(mixed $value, callable $map): array
    {
        if (!is_array($value)) {
            return [];
        }
        $out = [];
        foreach (array_values($value) as $item) {
            if (!is_array($item)) {
                continue;
            }
            $out[] = $map($item);
            if (count($out) >= self::MAX_ITEMS) {
                break;
            }
        }

        return $out;
    }
}
