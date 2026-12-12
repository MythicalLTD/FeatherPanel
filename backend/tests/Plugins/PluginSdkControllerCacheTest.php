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

class PluginSdkControllerCacheTest extends TestCase
{
    public function testJavascriptSetsEtagAndCacheHeaders(): void
    {
        $controller = new PluginSdkController();
        $response = $controller->javascript(Request::create('/components/_sdk/featherpanel-plugin.js'));
        $this->assertSame(200, $response->getStatusCode());
        $this->assertNotSame('', (string) $response->getEtag());
        $this->assertStringContainsString('max-age=3600', (string) $response->headers->get('Cache-Control'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
    }

    public function testJavascriptReturnsNotModifiedWhenEtagMatches(): void
    {
        $controller = new PluginSdkController();
        $first = $controller->javascript(Request::create('/components/_sdk/featherpanel-plugin.js'));
        $etag = trim((string) $first->getEtag(), '"');

        $request = Request::create('/components/_sdk/featherpanel-plugin.js');
        $request->headers->set('If-None-Match', '"' . $etag . '"');
        $second = $controller->javascript($request);
        $this->assertSame(304, $second->getStatusCode());
    }

    public function testTypingsFilenameConstantsMatchDisk(): void
    {
        $dir = dirname(__DIR__, 2) . '/app/Plugins/Sdk';
        $this->assertFileExists($dir . '/' . PluginSdkController::JS_FILENAME);
        $this->assertFileExists($dir . '/' . PluginSdkController::DTS_FILENAME);
    }
}
