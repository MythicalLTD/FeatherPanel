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

namespace App\Tests\Services\Backup;

use PHPUnit\Framework\TestCase;
use App\Services\Backup\BackupQuota;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Pure host-vs-BYO counting rule (settings / DB slot counts skipped).
 */
class BackupQuotaCountsPureTest extends TestCase
{
    /**
     * @return iterable<string, array{?int, bool, bool}>
     */
    public static function countCases(): iterable
    {
        yield 'host null' => [null, false, true];
        yield 'host zero' => [0, false, true];
        yield 'host negative' => [-3, false, true];
        yield 'byo ignored when setting off' => [8, false, false];
        yield 'byo counted when setting on' => [8, true, true];
        yield 'byo zero still host' => [0, true, true];
    }

    #[DataProvider('countCases')]
    public function testCountsRule(?int $destinationId, bool $byoCounts, bool $expected): void
    {
        $this->assertSame($expected, BackupQuota::counts($destinationId, $byoCounts));
    }

    public function testAtLimitShortCircuitsWhenLimitDisabled(): void
    {
        // Pure short-circuit before usedSlots()/settings when limit is non-positive.
        $this->assertFalse(BackupQuota::atLimit(['id' => 1, 'backup_limit' => 0], null));
        $this->assertFalse(BackupQuota::atLimit(['id' => 1, 'backup_limit' => -1], null));
        $this->assertFalse(BackupQuota::atLimit(['id' => 1], null));
    }
}
