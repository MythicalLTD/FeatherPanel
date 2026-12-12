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

namespace App\Tests\Services\Bandwidth;

use App\App;
use PHPUnit\Framework\TestCase;
use App\Services\Bandwidth\ServerBandwidthReport;

/**
 * Shape + clamping with $live=false (skips Wings fetch). Stored daily rows may be empty.
 */
class ServerBandwidthReportTest extends TestCase
{
    protected function setUp(): void
    {
        new App(false, false, true);
    }

    public function testBuildLiveFalseWithoutNodeIsUnsupportedAndEmptySeries(): void
    {
        $now = gmmktime(12, 0, 0, 12, 12, 2026);
        $report = ServerBandwidthReport::build(['id' => 999999999], 7, false, $now);

        $this->assertSame('UTC', $report['timezone']);
        $this->assertSame('2026-12-06', $report['from']);
        $this->assertSame('2026-12-12', $report['to']);
        $this->assertSame([], $report['days']);
        $this->assertSame(['rx_bytes' => 0, 'tx_bytes' => 0], $report['total']);
        $this->assertSame('unsupported', $report['node']['state']);
        $this->assertNull($report['rate_limit']['active_mbit']);
        $this->assertFalse($report['rate_limit']['throttled']);
        $this->assertArrayHasKey('period', $report);
        $this->assertArrayHasKey('enabled', $report);
        $this->assertSame('2026-12-01', $report['period']['start']);
    }

    public function testBuildClampsDaysToMax(): void
    {
        $now = gmmktime(15, 0, 0, 6, 15, 2026);
        $report = ServerBandwidthReport::build(['id' => 999999999], 1000, false, $now);

        $expectedFrom = gmdate('Y-m-d', $now - (ServerBandwidthReport::MAX_DAYS - 1) * 86400);
        $this->assertSame($expectedFrom, $report['from']);
        $this->assertSame('2026-06-15', $report['to']);
        $this->assertSame('unsupported', $report['node']['state']);
    }

    public function testBuildClampsDaysMinimumToOne(): void
    {
        $now = gmmktime(8, 0, 0, 3, 1, 2026);
        $report = ServerBandwidthReport::build(['id' => 999999999], 0, false, $now);

        $this->assertSame('2026-03-01', $report['from']);
        $this->assertSame('2026-03-01', $report['to']);
    }

    public function testBuildLiveFalseStillSkipsFetchWhenNodeIdPresentButMissing(): void
    {
        $now = gmmktime(12, 0, 0, 12, 12, 2026);
        $report = ServerBandwidthReport::build(
            ['id' => 999999999, 'node_id' => 999999999, 'uuid' => 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee'],
            3,
            false,
            $now
        );

        $this->assertSame('unsupported', $report['node']['state']);
        $this->assertSame('2026-12-10', $report['from']);
    }
}
