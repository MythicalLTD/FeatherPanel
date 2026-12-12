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

use ReflectionClass;
use PHPUnit\Framework\TestCase;
use App\Telemetry\UmamiStatistics;

final class UmamiStatisticsAllowlistPureTest extends TestCase
{
    public function testCountFieldsAndFeatureGroupsAreNonEmptyAllowlists(): void
    {
        $ref = new ReflectionClass(UmamiStatistics::class);
        $fields = $ref->getConstant('COUNT_FIELDS');
        $groups = $ref->getConstant('FEATURE_GROUPS');

        self::assertContains('users', $fields);
        self::assertContains('extensions', $fields);
        self::assertArrayHasKey('featherpanel_users', $groups);
        self::assertArrayHasKey('users_with_2fa', $groups['featherpanel_users']);
        self::assertStringContainsString('two_fa_enabled', $groups['featherpanel_users']['users_with_2fa']);
    }

    public function testSanitizeCountsDropsUnknownNegativeAndNonInt(): void
    {
        $out = UmamiStatistics::sanitizeCounts([
            'users' => 4,
            'servers' => 0,
            'backups' => -1,
            'nodes' => '9',
            'extensions' => 2,
            'email' => 'a@b.c',
            'panel_version' => 'v9',
            'users_with_2fa' => 1,
            'schedules' => 3,
        ]);

        self::assertSame(
            [
                'users' => 4,
                'servers' => 0,
                'extensions' => 2,
                'users_with_2fa' => 1,
                'schedules' => 3,
            ],
            $out
        );
    }
}
