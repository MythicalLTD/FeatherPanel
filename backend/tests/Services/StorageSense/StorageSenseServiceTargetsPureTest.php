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

namespace App\Tests\Services\StorageSense;

use PHPUnit\Framework\TestCase;
use App\Services\StorageSense\StorageSenseService;

/**
 * Retention purge target allowlist + log-dir shape (no PDO purge).
 */
class StorageSenseServiceTargetsPureTest extends TestCase
{
    public function testAllowedTargetsAreStableUniqueStrings(): void
    {
        $targets = StorageSenseService::allowedTargets();
        $this->assertNotEmpty($targets);
        $this->assertSame($targets, array_values($targets));
        $this->assertSame($targets, array_values(array_unique($targets)));
        foreach ($targets as $id) {
            $this->assertIsString($id);
            $this->assertMatchesRegularExpression('/^[a-z][a-z0-9_]*$/', $id);
        }
        $this->assertContains('user_activity', $targets);
        $this->assertContains('server_activity', $targets);
        $this->assertContains('mail_history', $targets);
        $this->assertContains('sso_expired_tokens', $targets);
    }

    public function testPanelLogsDirectoryInfoShape(): void
    {
        $info = StorageSenseService::getPanelLogsDirectoryInfo();
        $this->assertSame('storage/logs', $info['path']);
        $this->assertIsInt($info['bytes']);
        $this->assertGreaterThanOrEqual(0, $info['bytes']);
    }
}
