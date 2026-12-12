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

use PHPUnit\Framework\TestCase;
use App\Services\AbuseIPDB\AbuseIPDBService;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Category catalogue + IP / category normalization (no AbuseIPDB HTTP).
 */
class AbuseIPDBCategoriesPureTest extends TestCase
{
    public function testCategoriesCatalogueCoversOneThroughTwentyThree(): void
    {
        $ids = array_column(AbuseIPDBService::CATEGORIES, 'id');
        $this->assertSame(range(1, 23), $ids);
        foreach (AbuseIPDBService::CATEGORIES as $row) {
            $this->assertNotSame('', trim((string) $row['title']));
            $this->assertNotSame('', trim((string) $row['description']));
        }
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function publicIpCases(): iterable
    {
        yield 'public v4' => ['1.1.1.1', true];
        yield 'public v6' => ['2606:4700:4700::1111', true];
        yield 'loopback' => ['127.0.0.1', false];
        yield 'private' => ['10.0.0.8', false];
        yield 'link local' => ['169.254.1.1', false];
        yield 'empty' => ['', false];
        yield 'garbage' => ['not-an-ip', false];
        yield 'padded public' => ['  8.8.8.8  ', true];
    }

    #[DataProvider('publicIpCases')]
    public function testIsPublicIp(string $ip, bool $expected): void
    {
        $this->assertSame($expected, AbuseIPDBService::isPublicIp($ip));
    }

    public function testNormalizeCategoriesDedupesAndDropsInvalid(): void
    {
        $svc = new AbuseIPDBService();
        $this->assertSame([14, 18], $svc->normalizeCategories([14, 18, 14, 0, 99, -1]));
        $this->assertSame([1, 23], $svc->normalizeCategories('1, 23, 1, 24'));
        $this->assertSame([], $svc->normalizeCategories([]));
        $this->assertSame([], $svc->normalizeCategories('0,99'));
    }
}
