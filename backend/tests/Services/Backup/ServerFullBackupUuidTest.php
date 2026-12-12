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

namespace App\Tests\Services\Backup;

use ReflectionMethod;
use PHPUnit\Framework\TestCase;
use App\Services\Backup\ServerFullBackupService;

/**
 * Pure UUID helper for full backup orchestration (Wings/DB skipped).
 */
class ServerFullBackupUuidTest extends TestCase
{
    public function testGenerateUuidIsVersion4Shape(): void
    {
        $method = new ReflectionMethod(ServerFullBackupService::class, 'generateUuid');

        $uuid = $method->invoke(null);
        $this->assertMatchesRegularExpression(
            '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/',
            $uuid
        );

        $other = $method->invoke(null);
        $this->assertNotSame($uuid, $other);
    }
}
