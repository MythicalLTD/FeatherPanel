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

namespace App\Tests\Services\Wings;

use PHPUnit\Framework\TestCase;
use App\Services\Wings\AllocationFirewallSync;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Pure settingsChanged detection (Wings push/sync skipped).
 */
class AllocationFirewallSyncTest extends TestCase
{
    public function testSettingsChangedWhenToggleFlips(): void
    {
        $this->assertTrue(AllocationFirewallSync::settingsChanged(
            ['allocation_firewall_enabled' => 0, 'allocation_firewall_backend' => 'auto'],
            ['allocation_firewall_enabled' => 1, 'allocation_firewall_backend' => 'auto']
        ));
        $this->assertTrue(AllocationFirewallSync::settingsChanged(
            ['allocation_firewall_enabled' => true, 'allocation_firewall_backend' => 'auto'],
            ['allocation_firewall_enabled' => false, 'allocation_firewall_backend' => 'auto']
        ));
    }

    public function testSettingsChangedWhenBackendChanges(): void
    {
        $this->assertTrue(AllocationFirewallSync::settingsChanged(
            ['allocation_firewall_enabled' => 1, 'allocation_firewall_backend' => 'auto'],
            ['allocation_firewall_enabled' => 1, 'allocation_firewall_backend' => 'iptables']
        ));
    }

    public function testSettingsUnchangedForEquivalentTruthyToggle(): void
    {
        $this->assertFalse(AllocationFirewallSync::settingsChanged(
            ['allocation_firewall_enabled' => 1, 'allocation_firewall_backend' => 'auto'],
            ['allocation_firewall_enabled' => true, 'allocation_firewall_backend' => 'AUTO']
        ));
        $this->assertFalse(AllocationFirewallSync::settingsChanged(
            ['allocation_firewall_enabled' => 0, 'allocation_firewall_backend' => 'iptables'],
            ['allocation_firewall_enabled' => null, 'allocation_firewall_backend' => 'iptables']
        ));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, mixed>, bool}>
     */
    public static function invalidBackendCases(): iterable
    {
        // Unknown backends normalize to "auto" via Node::allocationFirewallBackend.
        yield 'bogus to auto' => [
            ['allocation_firewall_enabled' => 1, 'allocation_firewall_backend' => 'nft'],
            ['allocation_firewall_enabled' => 1, 'allocation_firewall_backend' => 'auto'],
            false,
        ];
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     */
    #[DataProvider('invalidBackendCases')]
    public function testSettingsChangedNormalizesInvalidBackend(array $before, array $after, bool $expected): void
    {
        $this->assertSame($expected, AllocationFirewallSync::settingsChanged($before, $after));
    }
}
