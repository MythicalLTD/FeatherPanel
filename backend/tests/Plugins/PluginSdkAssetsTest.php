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

/**
 * Contract checks for the client SDK helpers under app/Plugins/Sdk.
 * Pure filesystem assertions — no HTTP controller / App boot.
 */
class PluginSdkAssetsTest extends TestCase
{
    private string $sdkDir;

    protected function setUp(): void
    {
        $this->sdkDir = dirname(__DIR__, 2) . '/app/Plugins/Sdk';
    }

    public function testJavascriptExposesApiSurface(): void
    {
        $js = (string) file_get_contents($this->sdkDir . '/featherpanel-plugin.js');
        $this->assertNotSame('', $js);
        $this->assertStringContainsString('FeatherPanelPlugin', $js);
        $this->assertStringContainsString('function readContext', $js);
        $this->assertStringContainsString('function applyTheme', $js);
        $this->assertStringContainsString('function toast', $js);
        $this->assertStringContainsString('function navigate', $js);
        $this->assertStringContainsString('function modal', $js);
        $this->assertStringContainsString('function confirm', $js);
        $this->assertStringContainsString('featherpanel-resize', $js);
        $this->assertStringContainsString('serverUuid', $js);
        $this->assertStringContainsString('getTheme:', $js);
        $this->assertStringContainsString('onThemeChange:', $js);
        $this->assertStringContainsString('ready:', $js);
        $this->assertStringContainsString('resize:', $js);
    }

    public function testTypingsMatchJavascriptApi(): void
    {
        $dts = (string) file_get_contents($this->sdkDir . '/featherpanel-plugin.d.ts');
        $this->assertStringContainsString('export interface FeatherPanelPluginApi', $dts);
        $this->assertStringContainsString('export interface FeatherPanelPluginContext', $dts);
        foreach (['serverUuid', 'vdsId', 'webspaceUuid', 'userUuid', 'theme', 'widgetId', 'area'] as $field) {
            $this->assertStringContainsString($field, $dts);
        }
        foreach (['context', 'getTheme', 'onThemeChange', 'toast', 'navigate', 'modal', 'confirm', 'resize', 'ready'] as $member) {
            $this->assertStringContainsString($member, $dts);
        }
        $this->assertStringContainsString('FeatherPanelPlugin?: FeatherPanelPluginApi', $dts);
    }

    public function testSdkIsIdempotentGuardPresent(): void
    {
        $js = (string) file_get_contents($this->sdkDir . '/featherpanel-plugin.js');
        $this->assertStringContainsString('if (global.FeatherPanelPlugin)', $js);
    }
}
