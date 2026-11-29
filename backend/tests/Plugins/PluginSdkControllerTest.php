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
use Symfony\Component\HttpFoundation\Request;
use App\Controllers\System\PluginSdkController;

class PluginSdkControllerTest extends TestCase
{
    public function testJavascriptResponseServesTrackedSdk(): void
    {
        $controller = new PluginSdkController();
        $response = $controller->javascript(Request::create('/components/_sdk/featherpanel-plugin.js'));
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('application/javascript', (string) $response->headers->get('Content-Type'));
        $this->assertStringContainsString('FeatherPanelPlugin', $response->getContent());
        $this->assertStringContainsString('featherpanel-resize', $response->getContent());
    }

    public function testTypingsResponseServesDeclarations(): void
    {
        $controller = new PluginSdkController();
        $response = $controller->typings(Request::create('/components/_sdk/featherpanel-plugin.d.ts'));
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('FeatherPanelPluginApi', $response->getContent());
    }
}
