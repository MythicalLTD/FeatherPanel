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

namespace App\Tests\Services\Security;

use PHPUnit\Framework\TestCase;
use App\Services\Security\SecurityPolicy;

/**
 * Pure tests for SecurityPolicy defaults / normalize / hasTwoFactorRequirement / stampRequirement.
 * Methods that call get() (validatePassword, twoFactorApplies, ipAllowed, etc.) need App/DB and are skipped.
 */
class SecurityPolicyTest extends TestCase
{
    public function testDefaultsArePermissive(): void
    {
        $d = SecurityPolicy::defaults();

        $this->assertSame([], $d['require_2fa_role_ids']);
        $this->assertFalse($d['require_2fa_admins']);
        $this->assertSame(0, $d['require_2fa_grace_days']);
        $this->assertNull($d['require_2fa_since']);
        $this->assertSame(8, $d['password_min_length']);
        $this->assertFalse($d['password_require_upper']);
        $this->assertSame('admins', $d['ip_allow_scope']);
        $this->assertTrue($d['new_login_alerts']);
        $this->assertSame('', $d['ip_allow_list']);
    }

    public function testNormalizeEmptyUsesDefaults(): void
    {
        $this->assertSame(SecurityPolicy::defaults(), SecurityPolicy::normalize([]));
    }

    public function testNormalizeRoleIdsUniquePositiveInts(): void
    {
        $p = SecurityPolicy::normalize([
            'require_2fa_role_ids' => [3, '2', 0, -1, 2, 'x', 3],
        ]);
        $this->assertSame([3, 2], $p['require_2fa_role_ids']);
    }

    public function testNormalizeClampsPasswordAndGrace(): void
    {
        $low = SecurityPolicy::normalize([
            'password_min_length' => 3,
            'require_2fa_grace_days' => -5,
        ]);
        $this->assertSame(8, $low['password_min_length']);
        $this->assertSame(0, $low['require_2fa_grace_days']);

        $high = SecurityPolicy::normalize([
            'password_min_length' => 200,
            'require_2fa_grace_days' => 99,
        ]);
        $this->assertSame(128, $high['password_min_length']);
        $this->assertSame(30, $high['require_2fa_grace_days']);
    }

    public function testNormalizeRequire2faSinceFormat(): void
    {
        $ok = SecurityPolicy::normalize(['require_2fa_since' => '2025-06-01 12:00:00']);
        $this->assertSame('2025-06-01 12:00:00', $ok['require_2fa_since']);

        $bad = SecurityPolicy::normalize(['require_2fa_since' => '2025-06-01']);
        $this->assertNull($bad['require_2fa_since']);

        $notString = SecurityPolicy::normalize(['require_2fa_since' => 123]);
        $this->assertNull($notString['require_2fa_since']);
    }

    public function testNormalizeIpAllowScopeAndList(): void
    {
        $all = SecurityPolicy::normalize(['ip_allow_scope' => 'all', 'ip_allow_list' => " 1.2.3.4 \n 5.6.7.8 "]);
        $this->assertSame('all', $all['ip_allow_scope']);
        $this->assertSame("1.2.3.4\n5.6.7.8", $all['ip_allow_list']);

        $fallback = SecurityPolicy::normalize(['ip_allow_scope' => 'everyone']);
        $this->assertSame('admins', $fallback['ip_allow_scope']);
    }

    public function testHasTwoFactorRequirement(): void
    {
        $this->assertFalse(SecurityPolicy::hasTwoFactorRequirement(SecurityPolicy::defaults()));
        $this->assertTrue(SecurityPolicy::hasTwoFactorRequirement(['require_2fa_admins' => true, 'require_2fa_role_ids' => []]));
        $this->assertTrue(SecurityPolicy::hasTwoFactorRequirement(['require_2fa_admins' => false, 'require_2fa_role_ids' => [1]]));
    }

    public function testStampRequirementClearsWhenOff(): void
    {
        $new = [
            'require_2fa_admins' => false,
            'require_2fa_role_ids' => [],
            'require_2fa_since' => '2025-01-01 00:00:00',
        ];
        $stamped = SecurityPolicy::stampRequirement($new, SecurityPolicy::defaults());
        $this->assertNull($stamped['require_2fa_since']);
    }

    public function testStampRequirementSetsWhenFirstEnabled(): void
    {
        $old = SecurityPolicy::defaults();
        $new = [
            'require_2fa_admins' => true,
            'require_2fa_role_ids' => [],
            'require_2fa_since' => null,
        ];
        $stamped = SecurityPolicy::stampRequirement($new, $old);
        $this->assertNotNull($stamped['require_2fa_since']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $stamped['require_2fa_since']);
    }

    public function testStampRequirementPreservesWhenUnchanged(): void
    {
        $old = [
            'require_2fa_admins' => true,
            'require_2fa_role_ids' => [2],
            'require_2fa_since' => '2024-01-15 08:00:00',
        ];
        $new = [
            'require_2fa_admins' => true,
            'require_2fa_role_ids' => [2],
            'require_2fa_since' => null,
        ];
        $stamped = SecurityPolicy::stampRequirement($new, $old);
        $this->assertSame('2024-01-15 08:00:00', $stamped['require_2fa_since']);
    }

    public function testStampRequirementRestampsWhenWidened(): void
    {
        $old = [
            'require_2fa_admins' => false,
            'require_2fa_role_ids' => [1],
            'require_2fa_since' => '2024-01-15 08:00:00',
        ];
        $new = [
            'require_2fa_admins' => true,
            'require_2fa_role_ids' => [1],
            'require_2fa_since' => '2024-01-15 08:00:00',
        ];
        $stamped = SecurityPolicy::stampRequirement($new, $old);
        $this->assertNotSame('2024-01-15 08:00:00', $stamped['require_2fa_since']);
    }

    public function testSettingKey(): void
    {
        $this->assertSame('security_center_policy', SecurityPolicy::SETTING_KEY);
    }
}
