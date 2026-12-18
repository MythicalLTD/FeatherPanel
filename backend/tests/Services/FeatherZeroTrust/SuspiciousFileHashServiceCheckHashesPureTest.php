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

namespace App\Tests\Services\FeatherZeroTrust;

use PHPUnit\Framework\TestCase;
use App\Services\FeatherZeroTrust\SuspiciousFileHashService;

/**
 * Early-return policy on checkHashes (no DB when empty).
 */
class SuspiciousFileHashServiceCheckHashesPureTest extends TestCase
{
    public function testCheckHashesEmptyReturnsEmptyWithoutDatabase(): void
    {
        $this->assertSame([], SuspiciousFileHashService::checkHashes([]));
        $this->assertSame([], SuspiciousFileHashService::checkHashes([], true));
    }
}
