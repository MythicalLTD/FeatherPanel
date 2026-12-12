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
use App\Plugins\PluginFrontendVisibility;

/**
 * Pure visibility evaluation (booleans / always / never). plugin_setting paths
 * hit PluginSettings and are intentionally not exercised here.
 */
class PluginFrontendVisibilityTest extends TestCase
{
    public function testHiddenSettingKeySanitizesScopeAndHashesId(): void
    {
        $key = PluginFrontendVisibility::hiddenSettingKey('Admin Pages!', 'route/one');
        $this->assertStringStartsWith('plugin-visibility-hidden-admin-pages-', $key);
        $this->assertStringEndsWith(sha1('route/one'), $key);

        $plain = PluginFrontendVisibility::hiddenSettingKey('sidebar', 'x');
        $this->assertSame('plugin-visibility-hidden-sidebar-' . sha1('x'), $plain);
    }

    public function testEvaluateTruthyAndFalsyScalars(): void
    {
        $plugin = 'visplugin';
        $this->assertTrue(PluginFrontendVisibility::evaluate($plugin, true));
        $this->assertTrue(PluginFrontendVisibility::evaluate($plugin, 'true'));
        $this->assertTrue(PluginFrontendVisibility::evaluate($plugin, 1));
        $this->assertTrue(PluginFrontendVisibility::evaluate($plugin, '1'));

        $this->assertFalse(PluginFrontendVisibility::evaluate($plugin, false));
        $this->assertFalse(PluginFrontendVisibility::evaluate($plugin, 'false'));
        $this->assertFalse(PluginFrontendVisibility::evaluate($plugin, 0));
        $this->assertFalse(PluginFrontendVisibility::evaluate($plugin, '0'));
    }

    public function testEvaluateAlwaysNeverAndUnknownTypes(): void
    {
        $plugin = 'visplugin';
        $this->assertTrue(PluginFrontendVisibility::evaluate($plugin, ['type' => 'always']));
        $this->assertFalse(PluginFrontendVisibility::evaluate($plugin, ['type' => 'never']));
        $this->assertFalse(PluginFrontendVisibility::evaluate($plugin, ['type' => 'nope']));
        $this->assertTrue(PluginFrontendVisibility::evaluate($plugin, 'garbage', true));
        $this->assertFalse(PluginFrontendVisibility::evaluate($plugin, 'garbage', false));
    }

    public function testIsVisibleRespectsEnabledAndHiddenFlags(): void
    {
        $plugin = 'visplugin';
        $this->assertTrue(PluginFrontendVisibility::isVisible($plugin, []));
        $this->assertTrue(PluginFrontendVisibility::isVisible($plugin, ['enabled' => true]));
        $this->assertFalse(PluginFrontendVisibility::isVisible($plugin, ['enabled' => false]));
        $this->assertFalse(PluginFrontendVisibility::isVisible($plugin, ['hidden' => true]));
        $this->assertTrue(PluginFrontendVisibility::isVisible($plugin, ['hidden' => false]));
        $this->assertFalse(PluginFrontendVisibility::isVisible($plugin, [
            'enabled' => ['type' => 'always'],
            'hidden' => ['type' => 'always'],
        ]));
        $this->assertFalse(PluginFrontendVisibility::isVisible($plugin, [
            'enabled' => ['type' => 'never'],
        ]));
    }

    public function testPluginSettingWithoutKeyIsFalse(): void
    {
        $this->assertFalse(PluginFrontendVisibility::evaluate('visplugin', [
            'type' => 'plugin_setting',
            'key' => '',
        ]));
        $this->assertFalse(PluginFrontendVisibility::evaluate('visplugin', [
            'type' => 'plugin_setting',
        ]));
    }
}
