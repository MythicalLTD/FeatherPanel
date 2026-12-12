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

namespace App\Tests\Services\Quota;

use App\Services\Quota\DiskQuota;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Pure tests for DiskQuota::clamp only — defaultMb / override / allocated / check need App or DB.
 */
class DiskQuotaTest extends TestCase
{
    public function testMaxMbConstant(): void
    {
        $this->assertSame(1073741824, DiskQuota::MAX_MB);
        $this->assertSame('user_disk_quota_default_mb', DiskQuota::SETTING_DEFAULT);
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function clampCases(): iterable
    {
        yield 'zero unlimited' => [0, 0];
        yield 'positive' => [1024, 1024];
        yield 'negative to zero' => [-50, 0];
        yield 'at max' => [DiskQuota::MAX_MB, DiskQuota::MAX_MB];
        yield 'above max' => [DiskQuota::MAX_MB + 1, DiskQuota::MAX_MB];
    }

    #[DataProvider('clampCases')]
    public function testClamp(int $input, int $expected): void
    {
        $this->assertSame($expected, DiskQuota::clamp($input));
    }
}
