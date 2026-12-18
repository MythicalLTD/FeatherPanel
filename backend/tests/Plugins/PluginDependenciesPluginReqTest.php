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

use App\App;
use App\Plugins\PluginHelper;
use PHPUnit\Framework\TestCase;
use App\Plugins\PluginDependencies;

/**
 * plugin= dependency routing through AppDependencies (filesystem presence).
 */
class PluginDependenciesPluginReqTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        if (!defined('APP_DEBUG')) {
            define('APP_DEBUG', false);
        }
        App::getInstance(false, true, true);

        $this->tmp = sys_get_temp_dir() . '/fp-plugreq-' . bin2hex(random_bytes(4));
        mkdir($this->tmp, 0777, true);
        PluginHelper::setPluginsDir($this->tmp);
    }

    protected function tearDown(): void
    {
        PluginHelper::setPluginsDir(null);
        if (is_dir($this->tmp)) {
            @unlink($this->tmp . '/neededplug/conf.yml');
            @rmdir($this->tmp . '/neededplug');
            @rmdir($this->tmp);
        }
    }

    public function testUnmetPluginDependencyIsReported(): void
    {
        $config = [
            'plugin' => [
                'dependencies' => ['plugin=definitely_missing_' . uniqid()],
            ],
        ];
        $unmet = PluginDependencies::getUnmetDependencies($config);
        $this->assertCount(1, $unmet);
        $this->assertStringStartsWith('plugin=', $unmet[0]);
        $this->assertFalse(PluginDependencies::checkDependencies($config));
    }

    public function testMetPluginDependencyPasses(): void
    {
        mkdir($this->tmp . '/neededplug', 0777, true);
        file_put_contents(
            $this->tmp . '/neededplug/conf.yml',
            "plugin:\n  name: Needed\n  identifier: neededplug\n  version: 1.0.0\n"
        );

        $config = [
            'plugin' => [
                'dependencies' => ['plugin=neededplug'],
            ],
        ];
        $this->assertSame([], PluginDependencies::getUnmetDependencies($config));
        $this->assertTrue(PluginDependencies::checkDependencies($config));
    }
}
