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

namespace App\Tests\Services\AbuseIPDB;

use App\Services\AbuseIPDB\AbuseIPDBService;
use PHPUnit\Framework\TestCase;

class AbuseIPDBNormalizeCategoriesPureTest extends TestCase
{
    public function testNormalizeCategoriesFromArrayAndString(): void
    {
        $svc = new AbuseIPDBService();
        $this->assertSame([14, 18], $svc->normalizeCategories([14, 18, 18, 99, 0]));
        $this->assertSame([14, 18], $svc->normalizeCategories('14, 18, 99'));
        $this->assertSame([], $svc->normalizeCategories([]));
        $this->assertSame([], $svc->normalizeCategories('0,24,-1'));
    }
}
