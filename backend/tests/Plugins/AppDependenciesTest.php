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
use App\Plugins\Dependencies\Dependencies;
use App\Plugins\Dependencies\AppDependencies;

class AppDependenciesTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        if (!defined('APP_DEBUG')) {
            define('APP_DEBUG', false);
        }
        App::getInstance(false, true, true);

        $this->tmp = sys_get_temp_dir() . '/fp-appdeps-' . bin2hex(random_bytes(4));
        mkdir($this->tmp, 0777, true);
        PluginHelper::setPluginsDir($this->tmp);
    }

    protected function tearDown(): void
    {
        PluginHelper::setPluginsDir(null);
        $this->rrmdir($this->tmp);
    }

    public function testImplementsDependenciesContract(): void
    {
        $this->assertTrue(is_a(AppDependencies::class, Dependencies::class, true));
    }

    public function testMissingPluginIsNotInstalled(): void
    {
        $this->assertFalse(AppDependencies::isInstalled('missing_plugin_' . uniqid()));
    }

    public function testPluginWithConfYmlIsInstalled(): void
    {
        $id = 'depplug';
        mkdir($this->tmp . '/' . $id, 0777, true);
        file_put_contents(
            $this->tmp . '/' . $id . '/conf.yml',
            "plugin:\n  name: Dep\n  identifier: {$id}\n  version: 1.0.0\n"
        );

        $this->assertTrue(AppDependencies::isInstalled($id));
    }

    private function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            is_dir($path) ? $this->rrmdir($path) : @unlink($path);
        }
        @rmdir($dir);
    }
}
