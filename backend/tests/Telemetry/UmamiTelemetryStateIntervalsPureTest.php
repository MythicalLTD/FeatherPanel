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
use ReflectionMethod;
use PHPUnit\Framework\TestCase;
use App\Telemetry\UmamiTelemetryState;

final class UmamiTelemetryStateIntervalsPureTest extends TestCase
{
    public function testLeaseAndReportIntervals(): void
    {
        $ref = new ReflectionClass(UmamiTelemetryState::class);
        self::assertSame(86400, $ref->getConstant('REPORT_INTERVAL'));
        self::assertSame(3600, $ref->getConstant('RETRY_INTERVAL'));
        self::assertSame(300, $ref->getConstant('LEASE_INTERVAL'));
    }

    public function testComputeNextAttemptUsesMaxOfRetryAndDailyWindows(): void
    {
        $m = new ReflectionMethod(UmamiTelemetryState::class, 'computeNextAttempt');
        self::assertNull($m->invoke(null, null, null));
        self::assertNull($m->invoke(null, null, 1000));

        // No success yet: daily window from epoch 0 dominates retry.
        self::assertSame(86400, $m->invoke(null, 1000, null));

        // Success recent: daily window dominates.
        $lastAttempt = 10_000;
        $lastSuccess = 9_500;
        self::assertSame(
            max($lastAttempt + 3600, $lastSuccess + 86400),
            $m->invoke(null, $lastAttempt, $lastSuccess)
        );

        // Retry dominates when success is old enough relative to attempt.
        self::assertSame(
            200_000 + 3600,
            $m->invoke(null, 200_000, 1)
        );
    }

    public function testStatusMarksExpiredSendingAsFailedAndExposesNextAttempt(): void
    {
        $db = new \PDO('sqlite::memory:');
        $db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $db->exec('CREATE TABLE featherpanel_telemetry_state (
            service TEXT PRIMARY KEY,
            last_attempt INTEGER,
            last_success INTEGER,
            last_result TEXT,
            lease_token TEXT,
            lease_until INTEGER
        )');
        $now = time();
        $db->exec("INSERT INTO featherpanel_telemetry_state
            (service, last_attempt, last_success, last_result, lease_token, lease_until)
            VALUES ('umami', {$now}, NULL, 'sending', 'tok', " . ($now - 10) . ')');

        $state = new UmamiTelemetryState($db);
        $status = $state->status();
        self::assertSame('failed', $status['last_result']);
        self::assertSame($now, $status['last_attempt']);
        self::assertSame($now + 3600, $status['next_attempt']);
    }
}
