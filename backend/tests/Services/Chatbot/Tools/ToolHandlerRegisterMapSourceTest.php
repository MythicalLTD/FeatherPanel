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

namespace App\Tests\Services\Chatbot\Tools;

use PHPUnit\Framework\TestCase;

/**
 * Source-level routing map: registerTools keys must match Tool class files used.
 */
final class ToolHandlerRegisterMapSourceTest extends TestCase
{
    public function testToolHandlerRegisterKeysAreSnakeCaseAndUnique(): void
    {
        $file = dirname(__DIR__, 4) . '/app/Services/Chatbot/Tools/ToolHandler.php';
        $src = (string) file_get_contents($file);
        preg_match('/private function registerTools\(\): void\s*\{(.*?)\n    \}/s', $src, $m);
        $this->assertNotEmpty($m[1] ?? null, 'registerTools body not found');
        preg_match_all("/'([a-z0-9_]+)'\s*=>\s*new\s+(\w+)/", $m[1], $matches, PREG_SET_ORDER);
        $this->assertGreaterThan(30, count($matches));
        $keys = [];
        foreach ($matches as $row) {
            [$full, $key, $class] = $row;
            $this->assertMatchesRegularExpression('/^[a-z][a-z0-9_]*$/', $key);
            $this->assertArrayNotHasKey($key, $keys, "duplicate tool key {$key}");
            $keys[$key] = $class;
            $this->assertStringEndsWith('Tool', $class);
        }
    }

    public function testWebSpaceToolHandlerRegisterKeys(): void
    {
        $file = dirname(__DIR__, 4) . '/app/Services/Chatbot/Tools/WebSpaceToolHandler.php';
        $src = (string) file_get_contents($file);
        preg_match_all("/'([a-z0-9_]+)'\s*=>\s*new\s+/", $src, $m);
        $this->assertGreaterThan(10, count($m[1]));
        $this->assertSame(count($m[1]), count(array_unique($m[1])));
    }

    public function testVdsToolHandlerRegisterKeys(): void
    {
        $file = dirname(__DIR__, 4) . '/app/Services/Chatbot/Tools/VdsToolHandler.php';
        $src = (string) file_get_contents($file);
        preg_match_all("/'([a-z0-9_]+)'\s*=>\s*new\s+/", $src, $m);
        $this->assertGreaterThan(5, count($m[1]));
        $this->assertSame(count($m[1]), count(array_unique($m[1])));
    }
}
