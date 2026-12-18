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
use App\Plugins\PluginIsolation;

/**
 * Token-scan for exit/die in plugin PHP without executing the file.
 */
class PluginIsolationProcessStopPureTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/fp-iso-stop-' . uniqid('', true);
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir);
    }

    public function testMissingOrEmptyFileIsSafe(): void
    {
        $this->assertFalse(PluginIsolation::containsProcessStop($this->dir . '/missing.php'));
        $empty = $this->dir . '/empty.php';
        file_put_contents($empty, '');
        $this->assertFalse(PluginIsolation::containsProcessStop($empty));
    }

    public function testTopLevelExitIsDetected(): void
    {
        $path = $this->dir . '/top.php';
        file_put_contents($path, "<?php\nexit(1);\n");
        $this->assertTrue(PluginIsolation::containsProcessStop($path));
        $this->assertTrue(PluginIsolation::containsProcessStop($path, true));
    }

    public function testExitInsideRegularFunctionIsIgnoredUnlessAnywhere(): void
    {
        $path = $this->dir . '/fn.php';
        file_put_contents($path, "<?php\nfunction boom() { exit; }\n");
        $this->assertFalse(PluginIsolation::containsProcessStop($path));
        $this->assertTrue(PluginIsolation::containsProcessStop($path, true));
    }

    public function testExitInsideConstructorIsDetected(): void
    {
        $path = $this->dir . '/ctor.php';
        file_put_contents($path, "<?php\nclass X { public function __construct() { die('no'); } }\n");
        $this->assertTrue(PluginIsolation::containsProcessStop($path));
    }

    public function testCleanFilePasses(): void
    {
        $path = $this->dir . '/ok.php';
        file_put_contents($path, "<?php\nfunction ok() { return 1; }\nclass Y { public function __construct() { \$this->x = 1; } }\n");
        $this->assertFalse(PluginIsolation::containsProcessStop($path));
        $this->assertFalse(PluginIsolation::containsProcessStop($path, true));
    }
}
