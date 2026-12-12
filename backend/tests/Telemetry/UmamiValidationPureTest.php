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

namespace App\Tests\Telemetry;

use PHPUnit\Framework\TestCase;
use App\Telemetry\UmamiTelemetry;
use App\Telemetry\UmamiStatistics;

class UmamiValidationPureTest extends TestCase
{
    public function testValidEndpointRejectsCredentialsQueryAndFragments(): void
    {
        $this->assertTrue(UmamiTelemetry::validEndpoint('https://umami.example.com'));
        $this->assertTrue(UmamiTelemetry::validEndpoint('http://collector.local/path'));
        $this->assertFalse(UmamiTelemetry::validEndpoint('not-a-url'));
        $this->assertFalse(UmamiTelemetry::validEndpoint('ftp://umami.example.com'));
        $this->assertFalse(UmamiTelemetry::validEndpoint('https://user:pass@umami.example.com'));
        $this->assertFalse(UmamiTelemetry::validEndpoint('https://umami.example.com?x=1'));
        $this->assertFalse(UmamiTelemetry::validEndpoint('https://umami.example.com#frag'));
    }

    public function testValidWebsiteIdRequiresUuid(): void
    {
        $this->assertTrue(UmamiTelemetry::validWebsiteId('71281b01-8c95-4fac-9f58-6d68aac179d7'));
        $this->assertTrue(UmamiTelemetry::validWebsiteId('AAAAAAAA-BBBB-CCCC-DDDD-EEEEEEEEEEEE'));
        $this->assertFalse(UmamiTelemetry::validWebsiteId('bad-id'));
        $this->assertFalse(UmamiTelemetry::validWebsiteId('71281b018c954fac9f586d68aac179d7'));
        $this->assertFalse(UmamiTelemetry::validWebsiteId(''));
    }

    public function testSanitizeCountsAllowlistsNonNegativeIntsOnly(): void
    {
        $out = UmamiStatistics::sanitizeCounts([
            'users' => 3,
            'servers' => 0,
            'schedules' => 2,
            'users' => 3,
            'evil' => 9,
            'nodes' => -1,
            'backups' => '2',
            'web_nodes' => 1.5,
            'nested' => ['users' => 1],
        ]);

        $this->assertSame(['users' => 3, 'servers' => 0, 'schedules' => 2], $out);
        $this->assertArrayNotHasKey('evil', $out);
        $this->assertArrayNotHasKey('nodes', $out);
        $this->assertArrayNotHasKey('backups', $out);
    }
}
