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

use PHPUnit\Framework\TestCase;
use App\Helpers\ServerBandwidth;
use App\Helpers\DaemonCapabilities;
use App\Cron\BServerBandwidthCollector;

class ServerBandwidthTest extends TestCase
{
    private const DEFAULTS = [
        'enabled' => 'true',
        'quota_gb' => '500',
        'period' => 'month',
        'count' => 'out',
        'action' => 'throttle',
        'throttle_mbit' => '5',
        'rate_limit_mbit' => '100',
        'warn_percent' => '80',
    ];

    public function testNormalizeSettingsFallsBackOnUnknownValues(): void
    {
        $s = ServerBandwidth::normalizeSettings(['enabled' => 'false', 'quota_gb' => '-3', 'period' => 'week', 'count' => 'sideways', 'action' => 'explode', 'throttle_mbit' => '0', 'warn_percent' => '300']);
        $this->assertFalse($s['enabled']);
        $this->assertSame(0, $s['quota_gb']);
        $this->assertSame('month', $s['period']);
        $this->assertSame('both', $s['count']);
        $this->assertSame('notify', $s['action']);
        $this->assertSame(1, $s['throttle_mbit']);
        $this->assertSame(0, $s['rate_limit_mbit']);
        $this->assertSame(100, $s['warn_percent']);
    }

    public function testServerOverridesWinOverDefaults(): void
    {
        $settings = ServerBandwidth::normalizeSettings(self::DEFAULTS);

        $this->assertSame(500, ServerBandwidth::quotaGb(['bandwidth_limit_gb' => null], $settings));
        $this->assertSame(0, ServerBandwidth::quotaGb(['bandwidth_limit_gb' => 0], $settings), '0 means unlimited for this server');
        $this->assertSame(20, ServerBandwidth::quotaGb(['bandwidth_limit_gb' => '20'], $settings));
        $this->assertSame(100, ServerBandwidth::rateLimitMbit([], $settings));
        $this->assertSame(0, ServerBandwidth::rateLimitMbit(['bandwidth_rate_limit_mbit' => 0], $settings));
    }

    public function testWingsBlock(): void
    {
        $settings = ServerBandwidth::normalizeSettings(self::DEFAULTS);
        $block = ServerBandwidth::forWings(['bandwidth_limit_gb' => 2, 'bandwidth_rate_limit_mbit' => null], $settings);

        $this->assertSame([
            'rate_limit_mbit' => 100,
            'quota_bytes' => 2 * 1073741824,
            'quota_period' => 'month',
            'quota_count' => 'out',
            'quota_action' => 'throttle',
            'throttle_mbit' => 5,
        ], $block);
    }

    public function testPeriodsAreUtc(): void
    {
        $ts = gmmktime(23, 30, 0, 12, 31, 2026);
        $this->assertSame('2026-12-01', ServerBandwidth::periodStart('month', $ts));
        $this->assertSame('2026-12', ServerBandwidth::periodKey('month', $ts));
        $this->assertSame('2026-12-31', ServerBandwidth::periodStart('day', $ts));
        $this->assertSame('2026-12-31', ServerBandwidth::periodKey('day', $ts));
    }

    public function testCounted(): void
    {
        $this->assertSame(30, ServerBandwidth::counted('both', 10, 20));
        $this->assertSame(20, ServerBandwidth::counted('out', 10, 20));
        $this->assertSame(10, ServerBandwidth::counted('in', 10, 20));
    }

    public function testParseOverride(): void
    {
        $this->assertSame(['ok' => true, 'value' => null], ServerBandwidth::parseOverride(null, 100));
        $this->assertSame(['ok' => true, 'value' => null], ServerBandwidth::parseOverride('', 100));
        $this->assertSame(['ok' => true, 'value' => 0], ServerBandwidth::parseOverride('0', 100));
        $this->assertSame(['ok' => true, 'value' => 42], ServerBandwidth::parseOverride(42, 100));
        $this->assertFalse(ServerBandwidth::parseOverride(-1, 100)['ok']);
        $this->assertFalse(ServerBandwidth::parseOverride(101, 100)['ok']);
        $this->assertFalse(ServerBandwidth::parseOverride('1.5', 100)['ok']);
        $this->assertFalse(ServerBandwidth::parseOverride('abc', 100)['ok']);
        $this->assertFalse(ServerBandwidth::parseOverride(true, 100)['ok']);
    }

    public function testFeatureOnlyForFeatherWings(): void
    {
        $this->assertContains(DaemonCapabilities::FEATURE_BANDWIDTH, DaemonCapabilities::ALL_FEATURES);
        $this->assertTrue(DaemonCapabilities::forType(DaemonCapabilities::TYPE_FEATHERWINGS)->supports(DaemonCapabilities::FEATURE_BANDWIDTH));
        $this->assertFalse(DaemonCapabilities::forType(DaemonCapabilities::TYPE_WINGS_RS)->supports(DaemonCapabilities::FEATURE_BANDWIDTH));
    }

    public function testCollectorAsksForMissingDays(): void
    {
        $now = gmmktime(12, 0, 0, 12, 11, 2026);
        $this->assertSame(100, BServerBandwidthCollector::daysToAsk(null, $now));
        $this->assertSame(2, BServerBandwidthCollector::daysToAsk('2026-12-11', $now));
        $this->assertSame(2, BServerBandwidthCollector::daysToAsk('2026-12-10', $now));
        $this->assertSame(6, BServerBandwidthCollector::daysToAsk('2026-12-06', $now));
        $this->assertSame(100, BServerBandwidthCollector::daysToAsk('2025-01-01', $now));
    }
}
