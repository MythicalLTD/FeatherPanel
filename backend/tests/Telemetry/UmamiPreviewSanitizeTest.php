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

namespace Tests\Telemetry;

use GuzzleHttp\Client;
use PHPUnit\Framework\TestCase;
use App\Telemetry\UmamiTelemetry;
use App\Telemetry\UmamiStatistics;

final class UmamiPreviewSanitizeTest extends TestCase
{
    public function testSanitizeCountsAllowlistsNonNegativeIntegersOnly(): void
    {
        $input = [
            'users' => 10,
            'servers' => 0,
            'backups' => -3,
            'nodes' => '4',
            'extensions' => 2,
            'schedules' => 5,
            'email' => 'a@b.c',
            'panel_version' => '1.0.0',
            'custom_metric' => 99,
            'file_operations_30d' => 7,
            'tickets' => null,
        ];

        $out = UmamiStatistics::sanitizeCounts($input);
        self::assertSame([
            'users' => 10,
            'servers' => 0,
            'extensions' => 2,
            'schedules' => 5,
            'file_operations_30d' => 7,
        ], $out);
        self::assertArrayNotHasKey('email', $out);
        self::assertArrayNotHasKey('custom_metric', $out);
        self::assertArrayNotHasKey('backups', $out);
        self::assertArrayNotHasKey('nodes', $out);
    }

    public function testPreviewRunsCollectorThroughSanitize(): void
    {
        $telemetry = new UmamiTelemetry(
            new Client(),
            'https://example.invalid',
            '71281b01-8c95-4fac-9f58-6d68aac179d7',
            true,
            static fn (): array => [
                'users' => 3,
                'servers' => -1,
                'installation_id' => 'secret',
                'schedules_active' => 1,
            ],
        );

        self::assertSame(['users' => 3, 'schedules_active' => 1], $telemetry->preview());
        self::assertTrue($telemetry->enabled());
    }
}
