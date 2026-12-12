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

namespace App\Tests\Services\InactiveCleanup;

use PHPUnit\Framework\TestCase;
use App\Services\InactiveCleanup\InactiveCleanupPolicy;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Pure tests for InactiveCleanupPolicy defaults / normalize / actionArmed.
 * get() and save() need App config and are skipped.
 */
class InactiveCleanupPolicyTest extends TestCase
{
    public function testDefaultsAreSafeAndOff(): void
    {
        $d = InactiveCleanupPolicy::defaults();

        $this->assertFalse($d['enabled']);
        $this->assertSame('notify', $d['action']);
        $this->assertSame(90, $d['inactive_days']);
        $this->assertSame(14, $d['grace_days']);
        $this->assertTrue($d['warn_owner']);
        $this->assertSame(10, $d['max_actions_per_run']);
        $this->assertNull($d['confirmed_action']);
        $this->assertNull($d['confirmed_at']);
    }

    public function testNormalizeEmptyUsesDefaults(): void
    {
        $this->assertSame(InactiveCleanupPolicy::defaults(), InactiveCleanupPolicy::normalize([]));
    }

    public function testNormalizeClampsNumericFields(): void
    {
        $p = InactiveCleanupPolicy::normalize([
            'inactive_days' => 1,
            'grace_days' => 0,
            'max_actions_per_run' => 999,
        ]);

        $this->assertSame(7, $p['inactive_days']);
        $this->assertSame(1, $p['grace_days']);
        $this->assertSame(100, $p['max_actions_per_run']);

        $high = InactiveCleanupPolicy::normalize(['inactive_days' => 9999]);
        $this->assertSame(3650, $high['inactive_days']);
    }

    public function testNormalizeRejectsUnknownAction(): void
    {
        $p = InactiveCleanupPolicy::normalize(['action' => 'explode']);
        $this->assertSame('notify', $p['action']);
    }

    public function testNormalizeKeepsConfirmationOnlyWhenItMatchesAction(): void
    {
        $matched = InactiveCleanupPolicy::normalize([
            'action' => 'delete',
            'confirmed_action' => 'delete',
            'confirmed_at' => '2025-01-01 00:00:00',
        ]);
        $this->assertSame('delete', $matched['confirmed_action']);
        $this->assertSame('2025-01-01 00:00:00', $matched['confirmed_at']);

        $mismatched = InactiveCleanupPolicy::normalize([
            'action' => 'suspend',
            'confirmed_action' => 'delete',
            'confirmed_at' => '2025-01-01 00:00:00',
        ]);
        $this->assertNull($mismatched['confirmed_action']);
        $this->assertNull($mismatched['confirmed_at']);
    }

    public function testNormalizeRejectsNonDestructiveConfirmation(): void
    {
        $p = InactiveCleanupPolicy::normalize([
            'action' => 'notify',
            'confirmed_action' => 'notify',
        ]);
        $this->assertNull($p['confirmed_action']);
    }

    /**
     * @return iterable<string, array{array{action: string, confirmed_action: ?string}, bool}>
     */
    public static function armedCases(): iterable
    {
        yield 'notify always armed' => [['action' => 'notify', 'confirmed_action' => null], true];
        yield 'delete confirmed' => [['action' => 'delete', 'confirmed_action' => 'delete'], true];
        yield 'delete unconfirmed' => [['action' => 'delete', 'confirmed_action' => null], false];
        yield 'suspend wrong confirm' => [['action' => 'suspend', 'confirmed_action' => 'archive'], false];
    }

    #[DataProvider('armedCases')]
    public function testActionArmed(array $policy, bool $expected): void
    {
        $this->assertSame($expected, InactiveCleanupPolicy::actionArmed($policy));
    }

    public function testActionsAndDestructiveConstants(): void
    {
        $this->assertSame(['notify', 'suspend', 'archive', 'delete'], InactiveCleanupPolicy::ACTIONS);
        $this->assertSame(['suspend', 'archive', 'delete'], InactiveCleanupPolicy::DESTRUCTIVE);
        $this->assertSame('inactive_cleanup_policy', InactiveCleanupPolicy::SETTING_KEY);
    }
}
