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

namespace App\Tests\Vm;

use App\Services\Vm\Bandwidth;
use PHPUnit\Framework\TestCase;

/**
 * Pure calendar-month period key for VDS bandwidth accounting.
 */
class VmBandwidthPeriodPureTest extends TestCase
{
    public function testPeriodFormatsYearMonth(): void
    {
        $this->assertSame('2024-01', Bandwidth::period(strtotime('2024-01-15 12:00:00 UTC')));
        $this->assertSame('2025-12', Bandwidth::period(strtotime('2025-12-31 23:59:59 UTC')));
        $this->assertSame('2026-03', Bandwidth::period(strtotime('2026-03-01 00:00:00 UTC')));
    }

    public function testGbConstant(): void
    {
        $this->assertSame(1073741824, Bandwidth::GB);
    }

    public function testPeriodDefaultUsesNow(): void
    {
        $this->assertSame(date('Y-m'), Bandwidth::period());
    }
}
