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

use App\Plugins\PluginConfig;
use PHPUnit\Framework\TestCase;
use App\Plugins\Builder\PluginBuilderHtml;
use App\Plugins\Builder\PluginBuilderSpec;
use App\Plugins\Builder\PluginBuilderCatalog;
use App\Plugins\Builder\PluginBuilderGenerator;

class PluginBuilderGeneratorTest extends TestCase
{
    public function testPresetsGenerateValidPhpAndRequiredFiles(): void
    {
        $required = array_keys(PluginConfig::getRequired());

        foreach (PluginBuilderCatalog::presets() as $id => $preset) {
            $spec = PluginBuilderSpec::normalize($preset['spec']);
            $generated = PluginBuilderGenerator::generate($spec);
            $this->assertSame([], PluginBuilderGenerator::lintFiles($generated['files']), 'Preset ' . $id . ' lint failed');
            $this->assertArrayHasKey('builder.json', $generated['files']);
            $this->assertArrayHasKey('conf.yml', $generated['files']);
            $this->assertArrayHasKey('README.md', $generated['files']);
            $this->assertArrayHasKey($generated['class_name'] . '.php', $generated['files']);
            $this->assertArrayHasKey('Routes/BuilderRoutes.php', $generated['files']);
            $this->assertStringContainsString('namespace App\\Addons\\' . $generated['identifier'] . ';', $generated['files'][$generated['class_name'] . '.php']);

            $conf = Symfony\Component\Yaml\Yaml::parse($generated['files']['conf.yml']);
            $this->assertIsArray($conf);
            $this->assertSame($generated['identifier'], $conf['plugin']['identifier']);
            $this->assertSame($generated['class_name'], $conf['plugin']['name']);
            foreach ($required as $key) {
                $this->assertArrayHasKey($key, $conf['plugin'], 'Preset ' . $id . ' conf.yml missing ' . $key);
            }

            $builder = json_decode($generated['files']['builder.json'], true);
            $this->assertIsArray($builder);
            $this->assertSame(PluginBuilderSpec::VERSION, $builder['builder_version']);
            $this->assertSame($generated['identifier'], $builder['spec']['meta']['identifier']);
        }
    }

    public function testPreviewHtmlIncludesSdkAndPreviewMarker(): void
    {
        $spec = PluginBuilderSpec::normalize(PluginBuilderCatalog::preset('admin_dashboard')['spec']);
        $page = $spec['pages'][0];
        $html = PluginBuilderGenerator::previewHtml($spec, $page['blocks'], $page['title'], $page['area'], false);
        $this->assertStringContainsString(PluginBuilderHtml::PREVIEW_MARKER, $html);
        $this->assertStringContainsString('window.__FPB_PREVIEW__=true', $html);
        $this->assertStringContainsString('/components/_sdk/featherpanel-plugin.js', $html);
        $this->assertStringContainsString('id="fpb-config"', $html);
    }

    public function testInteractiveTableEmitsSearchAndRowActions(): void
    {
        $spec = PluginBuilderSpec::normalize([
            'meta' => ['identifier' => 'tableplug', 'name' => 'Table Plug', 'version' => '1.0.0'],
            'routes' => [
                [
                    'id' => 'search',
                    'area' => 'admin',
                    'method' => 'GET',
                    'path' => 'search',
                    'handler' => 'json',
                    'config' => ['json' => []],
                ],
                [
                    'id' => 'install',
                    'area' => 'admin',
                    'method' => 'POST',
                    'path' => 'install',
                    'handler' => 'json',
                    'config' => ['json' => ['ok' => true]],
                ],
            ],
            'pages' => [[
                'id' => 'home',
                'title' => 'Home',
                'area' => 'admin',
                'path' => '/home',
                'blocks' => [
                    [
                        'id' => 'results',
                        'type' => 'table',
                        'props' => [
                            'route' => 'search',
                            'columns' => [
                                ['key' => 'title', 'label' => 'Title'],
                                ['key' => 'id', 'label' => 'Id'],
                            ],
                            'search' => ['enabled' => true, 'param' => 'query', 'placeholder' => 'Find…'],
                            'row_actions' => [[
                                'id' => 'install',
                                'label' => 'Install',
                                'route' => 'install',
                                'confirm' => 'Install?',
                                'map' => ['version_id' => 'id'],
                            ]],
                        ],
                    ],
                    [
                        'id' => 'filter',
                        'type' => 'form',
                        'props' => [
                            'title' => 'Filter',
                            'submit' => 'Go',
                            'target' => 'route',
                            'route' => '',
                            'refresh_table' => 'results',
                            'fields' => [
                                ['name' => 'query', 'label' => 'Query', 'type' => 'text', 'required' => true],
                            ],
                        ],
                    ],
                ],
            ]],
        ]);
        $this->assertSame([], PluginBuilderSpec::validate($spec), implode('; ', PluginBuilderSpec::validate($spec)));
        $generated = PluginBuilderGenerator::generate($spec);
        $this->assertSame([], PluginBuilderGenerator::lintFiles($generated['files']));
        $html = $generated['files']['Frontend/Components/tableplug/home.html'];
        $this->assertStringContainsString('data-fpb-search', $html);
        $this->assertStringContainsString('data-fpb-search-param="query"', $html);
        $this->assertStringContainsString('row_actions', $html);
        $this->assertStringContainsString('version_id', $html);
        $this->assertStringContainsString('refresh_table', $html);
        $this->assertStringContainsString('__fpbRefreshTable', $html);
    }

    public function testClassNameAndTableNameHelpers(): void
    {
        $this->assertSame('HelloWorld', PluginBuilderGenerator::className('hello world'));
        $this->assertSame('featherpanel_demo_players', PluginBuilderGenerator::tableName('demo', 'players'));
        $this->assertSame('server', PluginBuilderGenerator::widgetArea('server-console'));
        $this->assertSame('admin', PluginBuilderGenerator::widgetArea('admin-users'));
        $this->assertSame('client', PluginBuilderGenerator::widgetArea('dashboard'));
    }

    public function testSnippetErrorsCatchInvalidPhp(): void
    {
        $errors = PluginBuilderGenerator::snippetErrors('echo "unterminated;', 'custom code');
        $this->assertNotEmpty($errors);
        $this->assertSame([], PluginBuilderGenerator::snippetErrors('return 1;', 'custom code'));
    }

    public function testCatalogExposesComponentsAndPresets(): void
    {
        $catalog = PluginBuilderCatalog::all();
        $this->assertSame(PluginBuilderSpec::VERSION, $catalog['version']);
        $ids = array_column($catalog['components'], 'id');
        foreach (['section', 'grid', 'heading', 'text', 'stat', 'badges', 'table', 'keyvalue', 'alert', 'divider', 'spacer', 'code', 'embed', 'button', 'form', 'toggle', 'select'] as $type) {
            $this->assertContains($type, $ids);
        }
        $presetIds = array_column($catalog['presets'], 'id');
        $this->assertContains('blank', $presetIds);
        $this->assertContains('admin_dashboard', $presetIds);
        $this->assertContains('server_stats', $presetIds);
        $this->assertContains('ticket_form', $presetIds);
        $this->assertContains('webhook_notifier', $presetIds);
        $this->assertContains('player_list', $presetIds);
        $this->assertNotEmpty($catalog['events']);
        $this->assertNotEmpty($catalog['widget_pages']);
        $this->assertNotEmpty($catalog['widget_locations']);
        $this->assertContains('slot', $catalog['hook_kinds']);
        $this->assertContains('action', $catalog['hook_kinds']);
        $this->assertNotEmpty($catalog['hook_targets']);
    }

    public function testDefaultDraftGeneratesAndLints(): void
    {
        $spec = PluginBuilderSpec::normalize([
            'meta' => [
                'identifier' => 'myplugin',
                'name' => 'My Plugin',
                'version' => '1.0.0',
                'icon' => 'puzzle',
                'dependencies' => [['type' => 'php', 'value' => '8.3']],
            ],
        ]);
        $this->assertSame([], PluginBuilderSpec::validate($spec));
        $generated = PluginBuilderGenerator::generate($spec);
        $this->assertSame([], PluginBuilderGenerator::lintFiles($generated['files']));
        $this->assertStringContainsString(PluginBuilderSpec::DEFAULT_ICON, $generated['files']['conf.yml']);
    }

    public function testPublicSettingsHandlerIsRejectedInGeneratedController(): void
    {
        $spec = PluginBuilderSpec::normalize([
            'meta' => ['identifier' => 'myplugin', 'name' => 'My Plugin', 'version' => '1.0.0'],
            'settings' => [['name' => 'api_key', 'display_name' => 'API key', 'type' => 'secret', 'scope' => 'global']],
            'routes' => [[
                'id' => 'public_settings',
                'area' => 'public',
                'method' => 'GET',
                'path' => 'settings',
                'handler' => 'settings_read',
                'config' => ['keys' => ['api_key']],
            ]],
            'pages' => [[
                'id' => 'landing',
                'title' => 'Landing',
                'area' => 'public',
                'path' => '/landing',
                'blocks' => [],
            ]],
        ]);
        // Bypass validate() so generation itself cannot expose settings.
        $generated = PluginBuilderGenerator::generate($spec);
        $controller = $generated['files']['Controllers/BuilderController.php'];
        $this->assertStringContainsString('HANDLER_NOT_ALLOWED', $controller);
        $this->assertStringNotContainsString('getSettingValues', $controller);
        $html = $generated['files']['Frontend/Components/myplugin/landing.html'];
        $this->assertStringNotContainsString('builder_settings', $html);
        $this->assertStringNotContainsString('public_settings', $html);
        $routes = $generated['files']['Routes/BuilderRoutes.php'];
        $this->assertStringContainsString('registerApiRoute', $routes);
    }

    public function testAdminAndServerRoutesKeepTheirGuards(): void
    {
        $spec = PluginBuilderSpec::normalize([
            'meta' => ['identifier' => 'myplugin', 'name' => 'My Plugin', 'version' => '1.0.0'],
            'permissions' => [['name' => 'view', 'display_name' => 'View', 'description' => '']],
            'subuser_permissions' => [['name' => 'console', 'display_name' => 'Console', 'description' => '']],
            'routes' => [
                [
                    'id' => 'status',
                    'area' => 'admin',
                    'method' => 'GET',
                    'path' => 'status',
                    'permission' => 'view',
                    'handler' => 'json',
                    'config' => ['json' => ['ok' => true]],
                ],
                [
                    'id' => 'run',
                    'area' => 'server',
                    'method' => 'POST',
                    'path' => 'run',
                    'subuser_permission' => 'console',
                    'handler' => 'console',
                    'config' => ['command' => 'say Hello'],
                ],
            ],
        ]);
        $this->assertSame([], PluginBuilderSpec::validate($spec));
        $generated = PluginBuilderGenerator::generate($spec);
        $this->assertSame([], PluginBuilderGenerator::lintFiles($generated['files']));
        $routes = $generated['files']['Routes/BuilderRoutes.php'];
        $this->assertStringContainsString('registerAdminRoute', $routes);
        $this->assertStringContainsString('PluginPermissions::node', $routes);
        $this->assertStringContainsString('registerServerRoute', $routes);
        $this->assertStringContainsString('PluginPermissions::node', $routes);
        $this->assertStringContainsString('console', $routes);
    }

    public function testCliCommandGraphActionCompilesRuntime(): void
    {
        $spec = PluginBuilderSpec::normalize([
            'meta' => ['identifier' => 'clideemo', 'name' => 'CLI Demo', 'version' => '1.0.0'],
            'commands' => [[
                'id' => 'hello',
                'name' => 'hello',
                'description' => 'Say hello via graph',
                'action' => 'graph',
                'graph_id' => 'cli_hello',
                'code' => '',
            ]],
            'graphs' => [[
                'id' => 'cli_hello',
                'name' => 'Hello',
                'nodes' => [
                    ['id' => 'start', 'type' => 'cli_start', 'position' => ['x' => 0, 'y' => 0], 'data' => []],
                    ['id' => 'msg', 'type' => 'cli_message', 'position' => ['x' => 200, 'y' => 0], 'data' => [
                        'text' => 'Hello from graph',
                        'color' => 'a',
                    ]],
                ],
                'edges' => [
                    ['id' => 'e1', 'source' => 'start', 'sourceHandle' => 'exec', 'target' => 'msg', 'targetHandle' => 'exec'],
                ],
            ]],
        ]);
        $this->assertSame([], PluginBuilderSpec::validate($spec), implode('; ', PluginBuilderSpec::validate($spec)));
        $generated = PluginBuilderGenerator::generate($spec);
        $this->assertSame([], PluginBuilderGenerator::lintFiles($generated['files']));
        $this->assertArrayHasKey('Commands/Hello.php', $generated['files']);
        $this->assertStringContainsString('PluginGraphRuntime::run', $generated['files']['Commands/Hello.php']);
        $this->assertStringContainsString("'entry' => 'cli_start'", $generated['files']['Commands/Hello.php']);
        $this->assertStringNotContainsString('Hello from graph ran', $generated['files']['Commands/Hello.php']);
    }

    public function testReactRichBlocksCompileToKitComponents(): void
    {
        $spec = PluginBuilderSpec::normalize([
            'meta' => ['identifier' => 'richkit', 'name' => 'Rich Kit', 'version' => '1.0.0'],
            'frontend' => ['mode' => 'react'],
            'routes' => [
                [
                    'id' => 'search',
                    'area' => 'admin',
                    'method' => 'GET',
                    'path' => 'search',
                    'handler' => 'json',
                    'config' => ['json' => ['data' => []]],
                ],
            ],
            'pages' => [[
                'id' => 'home',
                'title' => 'Home',
                'area' => 'admin',
                'path' => '/home',
                'blocks' => [
                    ['id' => 'filters', 'type' => 'filter_bar', 'props' => ['target_table' => 'results', 'fields' => [['name' => 'query', 'type' => 'text']]]],
                    ['id' => 'results', 'type' => 'data_table', 'props' => ['route' => 'search', 'columns' => [['key' => 'name', 'label' => 'Name']], 'pagination' => true]],
                ],
            ]],
        ]);
        $this->assertSame([], PluginBuilderSpec::validate($spec));
        $generated = PluginBuilderGenerator::generate($spec);
        $this->assertArrayHasKey('Frontend/App/src/components/BlockTree.tsx', $generated['files']);
        $this->assertArrayHasKey('Frontend/App/src/components/DataTable.tsx', $generated['files']);
        $this->assertArrayHasKey('Frontend/App/src/components/FilterBar.tsx', $generated['files']);
        $this->assertArrayHasKey('Frontend/App/src/lib/api.ts', $generated['files']);
        $this->assertStringContainsString('paginationOf', $generated['files']['Frontend/App/src/lib/api.ts']);
        $this->assertStringContainsString('filter_bar', $generated['files']['Frontend/App/src/components/BlockTree.tsx']);
        $this->assertStringContainsString('data_table', $generated['files']['Frontend/App/src/components/BlockTree.tsx']);
        $this->assertStringContainsString('"type": "filter_bar"', $generated['files']['Frontend/App/src/pages.json']);
        $sidebar = json_decode($generated['files']['Frontend/sidebar.json'], true);
        $this->assertStringContainsString('/dist/index.html', (string) ($sidebar['admin']['/home']['component'] ?? ''));
    }

    public function testThemeMiddlewareCommandsAndReactFilesAreEmitted(): void
    {
        $spec = PluginBuilderSpec::normalize([
            'meta' => ['identifier' => 'surfplug', 'name' => 'Surf Plug', 'version' => '1.0.0'],
            'frontend' => ['mode' => 'react'],
            'theme' => [
                'enabled' => true,
                'id' => 'studio',
                'name' => 'Studio',
                'css' => '.x{color:red}',
                'tokens_json' => '{"primary":"#111"}',
            ],
            'ui_pack' => [
                'enabled' => true,
                'id' => 'pack',
                'name' => 'Pack',
                'overrides_json' => '{"slots":{}}',
            ],
            'middleware' => [[
                'id' => 'gate',
                'class_name' => 'gate_middleware',
                'code' => 'return $next($request);',
            ]],
            'commands' => [[
                'id' => 'hello',
                'name' => 'hello',
                'description' => 'Say hello',
                'code' => "\$app = \\App\\Cli\\App::getInstance();\n\$app->send('&aHi');",
            ]],
            'power_actions' => [[
                'id' => 'guard',
                'target' => 'fp:server:power',
                'when' => 'kill',
                'cancel_message' => 'Sure?',
            ]],
            'pages' => [[
                'id' => 'home',
                'title' => 'Home',
                'area' => 'admin',
                'path' => '/home',
                'blocks' => [
                    ['id' => 'h', 'type' => 'heading', 'props' => ['text' => 'Hello', 'level' => 1]],
                ],
            ]],
        ]);
        $this->assertSame([], PluginBuilderSpec::validate($spec), implode('; ', PluginBuilderSpec::validate($spec)));
        $generated = PluginBuilderGenerator::generate($spec);
        $this->assertSame([], PluginBuilderGenerator::lintFiles($generated['files']));
        $this->assertArrayHasKey('Frontend/theme.json', $generated['files']);
        $this->assertArrayHasKey('Frontend/theme.css', $generated['files']);
        $this->assertArrayHasKey('Frontend/ui.json', $generated['files']);
        $this->assertArrayHasKey('middleware/GateMiddleware.php', $generated['files']);
        $this->assertArrayHasKey('Commands/Hello.php', $generated['files']);
        $this->assertArrayHasKey('Frontend/App/package.json', $generated['files']);
        $this->assertArrayHasKey('Frontend/App/src/App.tsx', $generated['files']);
        $this->assertStringContainsString('FP.actions.register', $generated['files']['Frontend/index.js']);
        $this->assertStringContainsString('cancel_message', $generated['files']['Frontend/index.js']);
    }

    public function testSchemaUpgradeAddsANewNumberedMigration(): void
    {
        $previous = PluginBuilderSpec::normalize([
            'meta' => ['identifier' => 'schemaplug', 'name' => 'Schema Plug', 'version' => '1.0.0'],
            'tables' => [[
                'name' => 'items',
                'timestamps' => true,
                'columns' => [['name' => 'name', 'type' => 'varchar', 'length' => 191]],
            ]],
        ]);
        $current = PluginBuilderSpec::normalize([
            'meta' => ['identifier' => 'schemaplug', 'name' => 'Schema Plug', 'version' => '1.1.0'],
            'tables' => [[
                'name' => 'items',
                'timestamps' => true,
                'columns' => [
                    ['name' => 'name', 'type' => 'varchar', 'length' => 191],
                    ['name' => 'qty', 'type' => 'int', 'nullable' => true],
                ],
            ], [
                'name' => 'logs',
                'timestamps' => true,
                'columns' => [['name' => 'message', 'type' => 'text']],
            ]],
        ]);
        $upgrade = PluginBuilderGenerator::schemaUpgrade($current, $previous, ['001_schema.sql']);
        $this->assertIsArray($upgrade);
        $this->assertSame('Migrations/002_schema.sql', $upgrade['path']);
        $this->assertStringContainsString('ALTER TABLE', $upgrade['sql']);
        $this->assertStringContainsString('`qty`', $upgrade['sql']);
        $this->assertStringContainsString('CREATE TABLE IF NOT EXISTS', $upgrade['sql']);
        $this->assertStringContainsString('featherpanel_schemaplug_logs', $upgrade['sql']);
        $this->assertSame([], $upgrade['warnings']);
        $this->assertNull(PluginBuilderGenerator::schemaUpgrade($current, $current, ['001_schema.sql', '002_schema.sql']));
    }
}
