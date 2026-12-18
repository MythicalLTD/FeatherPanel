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

use App\SubuserPermissions;
use PHPUnit\Framework\TestCase;

/**
 * Assert server tools that call ToolServerAccess name real SubuserPermissions constants.
 */
final class ToolPermissionKeysSourceTest extends TestCase
{
    public function testAllowedCallsReferenceKnownPermissionConstants(): void
    {
        $dir = dirname(__DIR__, 4) . '/app/Services/Chatbot/Tools';
        $constants = (new \ReflectionClass(SubuserPermissions::class))->getConstants();
        $known = array_values($constants);
        $this->assertNotEmpty($known);

        $checked = 0;
        foreach (glob($dir . '/*Tool.php') ?: [] as $file) {
            $src = (string) file_get_contents($file);
            if (!preg_match_all('/ToolServerAccess::allowed\(\$user, \$server,\s*([^)]+)\)/', $src, $matches)) {
                continue;
            }
            foreach ($matches[1] as $argExpr) {
                $argExpr = trim($argExpr);
                if (str_starts_with($argExpr, '...')) {
                    // Dynamic permission list (e.g. ScheduleTaskPermissions::required)
                    ++$checked;
                    continue;
                }
                if (preg_match('/SubuserPermissions::([A-Z0-9_]+)/', $argExpr, $m)) {
                    $this->assertArrayHasKey($m[1], $constants, basename($file) . ' uses unknown ' . $m[1]);
                    ++$checked;
                }
            }
        }
        $this->assertGreaterThan(25, $checked);
    }
}
