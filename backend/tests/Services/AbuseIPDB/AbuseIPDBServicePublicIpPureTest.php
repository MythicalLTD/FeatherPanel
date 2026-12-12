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

class AbuseIPDBServicePublicIpPureTest extends TestCase
{
    public function testIsPublicIp(): void
    {
        $this->assertTrue(AbuseIPDBService::isPublicIp('8.8.8.8'));
        $this->assertTrue(AbuseIPDBService::isPublicIp('1.1.1.1'));
        $this->assertFalse(AbuseIPDBService::isPublicIp('127.0.0.1'));
        $this->assertFalse(AbuseIPDBService::isPublicIp('10.0.0.1'));
        $this->assertFalse(AbuseIPDBService::isPublicIp('192.168.1.1'));
        $this->assertFalse(AbuseIPDBService::isPublicIp(''));
        $this->assertFalse(AbuseIPDBService::isPublicIp('not-an-ip'));
        $this->assertFalse(AbuseIPDBService::isPublicIp('  '));
    }

    public function testCategoriesCatalogIsComplete(): void
    {
        $this->assertCount(23, AbuseIPDBService::CATEGORIES);
        $ids = array_column(AbuseIPDBService::CATEGORIES, 'id');
        $this->assertSame(range(1, 23), $ids);
    }
}
