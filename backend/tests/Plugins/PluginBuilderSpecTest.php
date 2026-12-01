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

use PHPUnit\Framework\TestCase;
use App\Plugins\Builder\PluginBuilderSpec;
use App\Plugins\Builder\PluginBuilderCatalog;

class PluginBuilderSpecTest extends TestCase
{
    public function testNormalizeFillsDefaultsAndCoercesBlocks(): void
    {
        $spec = PluginBuilderSpec::normalize([
            'meta' => ['identifier' => 'My Plugin', 'name' => 'My Plugin'],
            'pages' => [[
                'id' => 'home',
                'title' => 'Home',
                'area' => 'admin',
                'path' => '/home',
                'blocks' => [[
                    'type' => 'section',
                    'props' => ['title' => 'Hello'],
                    'children' => [[['type' => 'heading', 'props' => ['text' => 'Title', 'level' => 1]]]],
                ]],
            ]],
        ]);

        $this->assertSame('my_plugin', $spec['meta']['identifier']);
        $this->assertSame('1.0.0', $spec['meta']['version']);
        $this->assertCount(1, $spec['pages']);
        $section = $spec['pages'][0]['blocks'][0];
        $this->assertSame('section', $section['type']);
        $this->assertCount(1, $section['children']);
        $this->assertSame('heading', $section['children'][0][0]['type']);
        $this->assertSame('Title', $section['children'][0][0]['props']['text']);
        $this->assertNotSame('', $section['id']);
    }

    public function testValidateRejectsInvalidIdentifierAndVersion(): void
    {
        $spec = PluginBuilderSpec::normalize([
            'meta' => ['identifier' => 'x', 'name' => 'X', 'version' => 'nope'],
        ]);
        $errors = PluginBuilderSpec::validate($spec);
        $this->assertNotEmpty($errors);
        $this->assertTrue($this->containsAny($errors, 'Identifier', 'identifier'));
        $this->assertTrue($this->containsAny($errors, 'Version', 'version'));
    }

    public function testValidateRejectsReservedRouteIdsAndSettingsPath(): void
    {
        $spec = PluginBuilderSpec::normalize([
            'meta' => ['identifier' => 'demoplugin', 'name' => 'Demo Plugin', 'version' => '1.0.0'],
            'routes' => [[
                'id' => 'builder_settings',
                'area' => 'admin',
                'method' => 'GET',
                'path' => 'builder-settings',
                'handler' => 'json',
            ]],
        ]);
        $errors = PluginBuilderSpec::validate($spec);
        $this->assertTrue($this->containsAny($errors, 'builder_', 'reserved'));
    }

    public function testValidateRejectsConsoleHandlerOutsideServer(): void
    {
        $spec = PluginBuilderSpec::normalize([
            'meta' => ['identifier' => 'demoplugin', 'name' => 'Demo Plugin', 'version' => '1.0.0'],
            'routes' => [[
                'id' => 'run_cmd',
                'area' => 'admin',
                'method' => 'POST',
                'path' => 'run',
                'handler' => 'console',
            ]],
        ]);
        $errors = PluginBuilderSpec::validate($spec);
        $this->assertTrue($this->containsAny($errors, 'console', 'server'));
    }

    public function testValidateRejectsReservedPublicPrefixes(): void
    {
        $spec = PluginBuilderSpec::normalize([
            'meta' => ['identifier' => 'demoplugin', 'name' => 'Demo Plugin', 'version' => '1.0.0'],
            'pages' => [[
                'id' => 'public_home',
                'title' => 'Home',
                'area' => 'public',
                'path' => '/admin/secret',
                'blocks' => [],
            ]],
        ]);
        $errors = PluginBuilderSpec::validate($spec);
        $this->assertTrue($this->containsAny($errors, 'public', 'reserved', '/admin'));
    }

    public function testValidateEnforcesSettingsScopeOnSurfaces(): void
    {
        $spec = PluginBuilderSpec::normalize([
            'meta' => ['identifier' => 'demoplugin', 'name' => 'Demo Plugin', 'version' => '1.0.0'],
            'settings' => [[
                'name' => 'api_key',
                'display_name' => 'API key',
                'type' => 'text',
                'scope' => 'global',
            ]],
            'pages' => [[
                'id' => 'client_home',
                'title' => 'Home',
                'area' => 'client',
                'path' => '/home',
                'blocks' => [[
                    'type' => 'form',
                    'props' => [
                        'target' => 'settings',
                        'fields' => [['name' => 'api_key', 'label' => 'Key', 'type' => 'text']],
                    ],
                ]],
            ]],
        ]);
        $errors = PluginBuilderSpec::validate($spec);
        $this->assertTrue($this->containsAny($errors, 'settings', 'admin', 'scope', 'server'));
    }

    public function testEveryCatalogPresetValidates(): void
    {
        foreach (PluginBuilderCatalog::presets() as $id => $preset) {
            $spec = PluginBuilderSpec::normalize($preset['spec']);
            $errors = PluginBuilderSpec::validate($spec);
            $this->assertSame([], $errors, 'Preset ' . $id . ' should validate: ' . implode('; ', $errors));
        }
    }

    public function testIsSafeLinkAllowsHttpAndRejectsJavascript(): void
    {
        $this->assertTrue(PluginBuilderSpec::isHttpUrl('https://example.com/path'));
        $this->assertTrue(PluginBuilderSpec::isSafeLink('https://example.com/path'));
        $this->assertTrue(PluginBuilderSpec::isSafeLink('/dashboard'));
        $this->assertFalse(PluginBuilderSpec::isSafeLink('javascript:alert(1)'));
        $this->assertFalse(PluginBuilderSpec::isHttpUrl('javascript:alert(1)'));
    }

    public function testDefaultDraftAndLucideIconNormalizeAndValidate(): void
    {
        $spec = PluginBuilderSpec::normalize([
            'meta' => [
                'identifier' => 'myplugin',
                'name' => 'My Plugin',
                'version' => '1.0.0',
                'icon' => 'puzzle',
                'website' => '',
                'authors' => [],
                'dependencies' => [['type' => 'php', 'value' => '8.3']],
            ],
        ]);
        $this->assertSame(PluginBuilderSpec::DEFAULT_ICON, $spec['meta']['icon']);
        $this->assertSame([], PluginBuilderSpec::validate($spec));
    }

    public function testRouteJsonObjectSurvivesNormalize(): void
    {
        $spec = PluginBuilderSpec::normalize([
            'meta' => ['identifier' => 'myplugin', 'name' => 'My Plugin', 'version' => '1.0.0'],
            'routes' => [[
                'id' => 'status',
                'area' => 'admin',
                'method' => 'GET',
                'path' => 'status',
                'handler' => 'json',
                'config' => ['json' => ['ok' => true]],
            ]],
        ]);
        $decoded = json_decode($spec['routes'][0]['config']['json'], true);
        $this->assertIsArray($decoded);
        $this->assertTrue($decoded['ok']);
        $this->assertSame([], PluginBuilderSpec::validate($spec));
    }

    public function testWidgetLocationsWithDotsAreValid(): void
    {
        $spec = PluginBuilderSpec::normalize([
            'meta' => ['identifier' => 'myplugin', 'name' => 'My Plugin', 'version' => '1.0.0'],
            'widgets' => [[
                'id' => 'status',
                'title' => 'Status',
                'page' => 'server-console',
                'location' => 'toolbar.server-header',
                'blocks' => [],
            ]],
        ]);
        $this->assertSame([], PluginBuilderSpec::validate($spec));
    }

    public function testPublicRoutesCannotReadSettingsOrRequirePermissions(): void
    {
        $spec = PluginBuilderSpec::normalize([
            'meta' => ['identifier' => 'myplugin', 'name' => 'My Plugin', 'version' => '1.0.0'],
            'settings' => [[
                'name' => 'api_key',
                'display_name' => 'API key',
                'type' => 'secret',
                'scope' => 'global',
            ]],
            'routes' => [[
                'id' => 'public_settings',
                'area' => 'public',
                'method' => 'GET',
                'path' => 'settings',
                'permission' => 'view',
                'handler' => 'settings_read',
                'config' => ['keys' => ['api_key']],
            ]],
            'permissions' => [['name' => 'view', 'display_name' => 'View', 'description' => '']],
            'pages' => [[
                'id' => 'landing',
                'title' => 'Landing',
                'area' => 'public',
                'path' => '/landing',
                'permission' => 'view',
                'blocks' => [[
                    'type' => 'table',
                    'props' => ['route' => 'public_settings', 'columns' => [['key' => 'api_key', 'label' => 'Key']]],
                ]],
            ]],
        ]);
        $errors = PluginBuilderSpec::validate($spec);
        $this->assertTrue($this->containsAny($errors, 'public routes cannot use the settings_read'));
        $this->assertTrue($this->containsAny($errors, 'public routes cannot require a permission'));
        $this->assertTrue($this->containsAny($errors, 'public pages cannot require a permission'));
    }

    public function testFreshBlocksAndSelectSettingValidate(): void
    {
        $blocks = [];
        foreach (PluginBuilderSpec::BLOCK_TYPES as $type) {
            $children = [];
            if (in_array($type, PluginBuilderSpec::CONTAINER_BLOCKS, true)) {
                $slots = PluginBuilderSpec::childSlotCount($type, $type === 'tabs' ? ['tabs' => [['id' => 'tab_one', 'label' => 'One'], ['id' => 'tab_two', 'label' => 'Two']]] : []);
                $children = array_fill(0, $slots, []);
            }
            $blocks[] = ['type' => $type, 'props' => [], 'children' => $children];
        }
        $spec = PluginBuilderSpec::normalize([
            'meta' => ['identifier' => 'myplugin', 'name' => 'My Plugin', 'version' => '1.0.0'],
            'settings' => [[
                'name' => 'mode',
                'display_name' => 'Mode',
                'type' => 'select',
                'scope' => 'global',
                'options' => [['value' => 'option_1', 'label' => 'Option 1']],
            ]],
            'pages' => [[
                'id' => 'overview',
                'title' => 'Overview',
                'area' => 'admin',
                'path' => '/overview',
                'icon' => 'puzzle',
                'blocks' => $blocks,
            ]],
        ]);
        $this->assertSame([], PluginBuilderSpec::validate($spec));
    }

    public function testRichBlocksNormalizeAndValidateRoutes(): void
    {
        $spec = PluginBuilderSpec::normalize([
            'meta' => ['identifier' => 'richui', 'name' => 'Rich UI', 'version' => '1.0.0'],
            'frontend' => ['mode' => 'react'],
            'routes' => [
                [
                    'id' => 'search',
                    'area' => 'server',
                    'method' => 'GET',
                    'path' => 'search',
                    'handler' => 'json',
                    'config' => ['json' => []],
                ],
                [
                    'id' => 'versions',
                    'area' => 'server',
                    'method' => 'GET',
                    'path' => 'versions',
                    'handler' => 'json',
                    'config' => ['json' => []],
                ],
                [
                    'id' => 'install',
                    'area' => 'server',
                    'method' => 'POST',
                    'path' => 'install',
                    'handler' => 'json',
                    'config' => ['json' => []],
                ],
            ],
            'pages' => [[
                'id' => 'home',
                'title' => 'Home',
                'area' => 'server',
                'path' => '/home',
                'blocks' => [
                    [
                        'id' => 'filters',
                        'type' => 'filter_bar',
                        'props' => [
                            'target_table' => 'results',
                            'fields' => [
                                ['name' => 'query', 'label' => 'Search', 'type' => 'text'],
                                ['name' => 'loader', 'label' => 'Loader', 'type' => 'select', 'options' => ['paper']],
                            ],
                        ],
                    ],
                    [
                        'id' => 'results',
                        'type' => 'data_table',
                        'props' => [
                            'route' => 'search',
                            'icon_key' => 'icon_url',
                            'pagination' => true,
                            'detail_panel' => 'picker',
                            'columns' => [['key' => 'name', 'label' => 'Name']],
                        ],
                    ],
                    [
                        'id' => 'picker',
                        'type' => 'detail_panel',
                        'props' => [
                            'versions_route' => 'versions',
                            'install_route' => 'install',
                            'map' => ['project_id' => 'id'],
                        ],
                    ],
                ],
            ]],
        ]);
        $this->assertSame('filter_bar', $spec['pages'][0]['blocks'][0]['type']);
        $this->assertSame('results', $spec['pages'][0]['blocks'][0]['props']['target_table']);
        $this->assertTrue($spec['pages'][0]['blocks'][1]['props']['pagination']);
        $this->assertSame('picker', $spec['pages'][0]['blocks'][1]['props']['detail_panel']);
        $this->assertSame('versions', $spec['pages'][0]['blocks'][2]['props']['versions_route']);
        $this->assertSame([], PluginBuilderSpec::validate($spec));

        $broken = $spec;
        $broken['pages'][0]['blocks'][2]['props']['versions_route'] = 'missing';
        $errors = PluginBuilderSpec::validate($broken);
        $this->assertTrue($this->containsAny($errors, 'versions_route', 'does not exist'));
    }

    public function testGraphBoundBlocksValidateAndCompileToNativeManifest(): void
    {
        $graph = [
            'id' => 'stats',
            'name' => 'Stats',
            'nodes' => [
                ['id' => 'start', 'type' => 'route_request', 'position' => ['x' => 0, 'y' => 0], 'data' => []],
                ['id' => 'ret', 'type' => 'json_response', 'position' => ['x' => 200, 'y' => 0], 'data' => ['data' => ['online' => 12], 'message' => 'OK']],
            ],
            'edges' => [
                ['id' => 'e1', 'source' => 'start', 'sourceHandle' => 'exec', 'target' => 'ret', 'targetHandle' => 'exec'],
            ],
        ];
        $spec = PluginBuilderSpec::normalize([
            'meta' => [
                'identifier' => 'uibuild',
                'name' => 'UI Build',
                'version' => '1.0.0',
                'flags' => ['hasEvents'],
                'target' => 'v1.5.6',
                'icon' => 'https://github.com/featherpanel-com.png',
                'dependencies' => [],
                'requiredConfigs' => [],
            ],
            'graphs' => [$graph],
            'pages' => [[
                'id' => 'overview',
                'title' => 'Overview',
                'area' => 'admin',
                'path' => '/overview',
                'icon' => 'puzzle',
                'blocks' => [
                    [
                        'type' => 'stat',
                        'props' => ['label' => 'Online', 'value' => '0', 'source' => 'graph', 'graph_id' => 'stats', 'field' => 'online'],
                    ],
                    [
                        'type' => 'button',
                        'props' => ['label' => 'Refresh', 'action' => 'graph', 'graph_id' => 'stats'],
                    ],
                    [
                        'type' => 'tabs',
                        'props' => ['tabs' => [['id' => 'one', 'label' => 'One'], ['id' => 'two', 'label' => 'Two']]],
                        'children' => [
                            [['type' => 'heading', 'props' => ['text' => 'Hello']]],
                            [['type' => 'chart', 'props' => ['source' => 'graph', 'graph_id' => 'stats']]],
                        ],
                    ],
                ],
            ]],
        ]);
        $this->assertSame([], PluginBuilderSpec::validate($spec));
        $generated = App\Plugins\Builder\PluginBuilderGenerator::generate($spec);
        $this->assertArrayHasKey('Frontend/sidebar.json', $generated['files']);
        $sidebar = json_decode($generated['files']['Frontend/sidebar.json'], true);
        $this->assertIsArray($sidebar);
        $item = $sidebar['admin']['/overview'] ?? null;
        $this->assertIsArray($item);
        $this->assertSame('native', $item['render']);
        $this->assertNotEmpty($item['blocks']);
        $this->assertNotEmpty($item['routes']);
        $routePhp = $generated['files']['Routes/BuilderRoutes.php'] ?? '';
        $this->assertStringContainsString('_graph/stats', $routePhp);
        $html = $generated['files']['Frontend/Components/uibuild/overview.html'] ?? '';
        $this->assertStringContainsString('fpb-tabs', $html);
        $this->assertStringContainsString('fpb-stat', $html);
    }

    /**
     * @param list<string> $errors
     */
    private function containsAny(array $errors, string ...$needles): bool
    {
        $haystack = strtolower(implode(' ', $errors));
        foreach ($needles as $needle) {
            if (str_contains($haystack, strtolower($needle))) {
                return true;
            }
        }

        return false;
    }
}
