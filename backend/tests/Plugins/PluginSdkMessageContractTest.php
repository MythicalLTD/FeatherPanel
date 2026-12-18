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
 * Host↔iframe postMessage contract embedded in the client SDK.
 */
class PluginSdkMessageContractTest extends TestCase
{
    private string $js;

    protected function setUp(): void
    {
        $path = dirname(__DIR__, 2) . '/app/Plugins/Sdk/featherpanel-plugin.js';
        $this->js = (string) file_get_contents($path);
        $this->assertNotSame('', $this->js);
    }

    public function testOutboundMessageTypesArePresent(): void
    {
        foreach ([
            'featherpanel-resize',
            'featherpanel-toast',
            'featherpanel-navigate',
            'featherpanel-bus',
            'featherpanel-confirm',
            'featherpanel-ready',
        ] as $type) {
            $this->assertStringContainsString("type: '{$type}'", $this->js, $type);
        }
    }

    public function testInboundMessageTypesAreHandled(): void
    {
        $this->assertStringContainsString("data.type === 'featherpanel-theme'", $this->js);
        $this->assertStringContainsString("data.type === 'featherpanel-confirm-result'", $this->js);
    }

    public function testToastLevelsAndBusModalAction(): void
    {
        foreach (['success', 'error', 'info', 'message'] as $level) {
            $this->assertMatchesRegularExpression(
                '/toast\(\s*[\'"]' . preg_quote($level, '/') . '[\'"]/',
                $this->js
            );
        }
        $this->assertStringContainsString("op: 'runAction'", $this->js);
        $this->assertStringContainsString("actionId: 'fp:ui:modal'", $this->js);
    }

    public function testVersionConstantMatchesTypings(): void
    {
        $this->assertMatchesRegularExpression('/var VERSION = 1;/', $this->js);
        $dts = (string) file_get_contents(dirname(__DIR__, 2) . '/app/Plugins/Sdk/featherpanel-plugin.d.ts');
        $this->assertStringContainsString('version: number', $dts);
        $this->assertStringContainsString('__fpSdk', $this->js);
    }

    public function testContextReadsHostQueryParams(): void
    {
        foreach (['serverUuid', 'vdsId', 'webspaceUuid', 'userUuid', 'userId', 'username', '__theme', '_fp_wid', 'area', 'route'] as $param) {
            $this->assertStringContainsString($param, $this->js);
        }
    }
}
