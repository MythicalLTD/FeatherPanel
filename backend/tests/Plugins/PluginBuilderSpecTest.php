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
