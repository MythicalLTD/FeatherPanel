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

namespace App\Tests\Services\Server;

use PHPUnit\Framework\TestCase;
use App\Services\Server\CrashPolicy;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Pure tests for CrashPolicy normalize / Wings mapping. resolve() is skipped when it would load a spell from the DB.
 */
class CrashPolicyTest extends TestCase
{
    public function testNormalizeEmptyInputReturnsEmpty(): void
    {
        $this->assertSame([], CrashPolicy::normalize([]));
    }

    public function testNormalizeIgnoresUnknownKeys(): void
    {
        $this->assertSame([], CrashPolicy::normalize(['not_a_field' => true]));
    }

    public function testNormalizeNullAndEmptyClearFields(): void
    {
        $this->assertSame(
            [
                'crash_auto_restart' => null,
                'crash_max_restarts' => null,
            ],
            CrashPolicy::normalize([
                'crash_auto_restart' => null,
                'crash_max_restarts' => '',
            ])
        );
    }

    /**
     * @return iterable<string, array{mixed, int}>
     */
    public static function boolCases(): iterable
    {
        yield 'true' => [true, 1];
        yield 'false' => [false, 0];
        yield 'int 1' => [1, 1];
        yield 'int 0' => [0, 0];
        yield 'string 1' => ['1', 1];
        yield 'string 0' => ['0', 0];
    }

    #[DataProvider('boolCases')]
    public function testNormalizeBoolFields(mixed $value, int $expected): void
    {
        $this->assertSame(
            ['crash_auto_restart' => $expected],
            CrashPolicy::normalize(['crash_auto_restart' => $value])
        );
        $this->assertSame(
            ['crash_alert_enabled' => $expected],
            CrashPolicy::normalize(['crash_alert_enabled' => $value])
        );
    }

    public function testNormalizeRejectsInvalidBool(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('crash_auto_restart must be a boolean or null');
        CrashPolicy::normalize(['crash_auto_restart' => 'yes']);
    }

    public function testNormalizeIntWithinLimits(): void
    {
        $this->assertSame(
            [
                'crash_max_restarts' => 5,
                'crash_window_seconds' => 60,
                'crash_cooldown_seconds' => 10,
            ],
            CrashPolicy::normalize([
                'crash_max_restarts' => '5',
                'crash_window_seconds' => 60,
                'crash_cooldown_seconds' => 10,
            ])
        );
    }

    public function testNormalizeIntBoundaryLimits(): void
    {
        $this->assertSame(['crash_max_restarts' => 0], CrashPolicy::normalize(['crash_max_restarts' => 0]));
        $this->assertSame(['crash_max_restarts' => 1000], CrashPolicy::normalize(['crash_max_restarts' => 1000]));
        $this->assertSame(['crash_window_seconds' => 604800], CrashPolicy::normalize(['crash_window_seconds' => 604800]));
    }

    public function testNormalizeRejectsNonInteger(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('crash_max_restarts must be a whole number or null');
        CrashPolicy::normalize(['crash_max_restarts' => '1.5']);
    }

    public function testNormalizeRejectsBoolAsIntField(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('crash_max_restarts must be a whole number or null');
        CrashPolicy::normalize(['crash_max_restarts' => true]);
    }

    public function testNormalizeRejectsOutOfRange(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('crash_max_restarts must be between 0 and 1000');
        CrashPolicy::normalize(['crash_max_restarts' => 1001]);
    }

    public function testForWingsReturnsNullWhenNoLimits(): void
    {
        $this->assertNull(CrashPolicy::forWings([
            'crash_auto_restart' => true,
            'crash_max_restarts' => null,
            'crash_window_seconds' => null,
            'crash_cooldown_seconds' => null,
        ]));
        $this->assertNull(CrashPolicy::forWings([]));
    }

    public function testForWingsMapsOnlySetIntegerLimits(): void
    {
        $this->assertSame(
            ['max_restarts' => 3, 'window_seconds' => 120],
            CrashPolicy::forWings([
                'crash_max_restarts' => 3,
                'crash_window_seconds' => 120,
                'crash_cooldown_seconds' => null,
            ])
        );
        $this->assertSame(
            ['cooldown_seconds' => 15],
            CrashPolicy::forWings(['crash_cooldown_seconds' => 15])
        );
    }

    public function testForWingsIgnoresNonIntValues(): void
    {
        $this->assertNull(CrashPolicy::forWings([
            'crash_max_restarts' => '3',
            'crash_window_seconds' => 12.5,
        ]));
    }

    public function testApplyToWingsPayloadWithSpellAvoidsDb(): void
    {
        $server = [
            'crash_auto_restart' => 1,
            'crash_max_restarts' => 2,
            'crash_window_seconds' => null,
            'crash_cooldown_seconds' => 30,
            'crash_alert_enabled' => 1,
        ];
        $spell = [
            'crash_auto_restart' => 0,
            'crash_max_restarts' => 9,
            'crash_window_seconds' => 99,
            'crash_cooldown_seconds' => 99,
            'crash_alert_enabled' => 0,
        ];

        $payload = CrashPolicy::applyToWingsPayload(['uuid' => 'abc'], $server, $spell);

        $this->assertTrue($payload['crash_detection_enabled']);
        // Server wins for set fields; null server window inherits spell's 99.
        $this->assertSame(
            ['max_restarts' => 2, 'window_seconds' => 99, 'cooldown_seconds' => 30],
            $payload['crash_policy']
        );
        $this->assertSame('abc', $payload['uuid']);
    }

    public function testApplyToWingsPayloadOmitsCrashPolicyWhenLimitsUnset(): void
    {
        $server = [
            'crash_auto_restart' => null,
            'crash_max_restarts' => null,
            'crash_window_seconds' => null,
            'crash_cooldown_seconds' => null,
            'crash_alert_enabled' => null,
        ];
        $spell = $server;

        $payload = CrashPolicy::applyToWingsPayload([], $server, $spell);

        $this->assertTrue($payload['crash_detection_enabled']); // DEFAULTS
        $this->assertArrayNotHasKey('crash_policy', $payload);
    }

    public function testPublicKeysStripsCrashPrefix(): void
    {
        $this->assertSame(
            [
                'auto_restart' => true,
                'max_restarts' => 5,
                'window_seconds' => null,
            ],
            CrashPolicy::publicKeys([
                'crash_auto_restart' => true,
                'crash_max_restarts' => 5,
                'crash_window_seconds' => null,
            ])
        );
    }

    public function testPublicKeysEmpty(): void
    {
        $this->assertSame([], CrashPolicy::publicKeys([]));
    }
}
