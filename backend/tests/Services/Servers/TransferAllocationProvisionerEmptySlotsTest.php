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

namespace App\Tests\Services\Servers;

use PHPUnit\Framework\TestCase;
use App\Services\Servers\TransferAllocationProvisioner;

/**
 * Pure edge cases for empty / invalid source allocation slot resolution.
 */
class TransferAllocationProvisionerEmptySlotsTest extends TestCase
{
    private TransferAllocationProvisioner $provisioner;

    protected function setUp(): void
    {
        $this->provisioner = new TransferAllocationProvisioner();
    }

    public function testResolveDestinationSlotsEmptySource(): void
    {
        $this->assertSame(
            [],
            $this->provisioner->resolveDestinationSlots([], 1, 3, ['203.0.113.1'], [])
        );
    }

    public function testResolveDestinationSlotsZeroCountNeeded(): void
    {
        $source = [['id' => 1, 'ip' => '10.0.0.1', 'port' => 25565]];
        $this->assertSame(
            [],
            $this->provisioner->resolveDestinationSlots($source, 1, 0, ['203.0.113.1'], [])
        );
    }

    public function testResolveDestinationSlotsAllPortsInvalid(): void
    {
        $source = [
            ['id' => 1, 'ip' => '10.0.0.1', 'port' => 0],
            ['id' => 2, 'ip' => '10.0.0.1', 'port' => -1],
            ['id' => 3, 'ip' => '10.0.0.1', 'port' => 65536],
        ];
        $this->assertSame(
            [],
            $this->provisioner->resolveDestinationSlots($source, 1, 10, ['203.0.113.1'], [])
        );
    }

    public function testResolveTargetIpPrefersPublicIpOverZeroWhenSourceMissing(): void
    {
        $ip = $this->provisioner->resolveTargetIp(
            '10.0.0.9',
            ['198.51.100.8', '0.0.0.0'],
            ['public_ip_v4' => '198.51.100.8']
        );
        $this->assertSame('198.51.100.8', $ip);
    }

    public function testResolveTargetIpIgnoresPublicIpNotInWingsList(): void
    {
        $ip = $this->provisioner->resolveTargetIp(
            '10.0.0.9',
            ['0.0.0.0', '203.0.113.1'],
            ['public_ip_v4' => '198.51.100.8']
        );
        $this->assertSame('0.0.0.0', $ip);
    }

    public function testExtractWingsIpAddressesSkipsBlankEntriesOnly(): void
    {
        $this->assertSame(
            ['1.1.1.1'],
            $this->provisioner->extractWingsIpAddresses([
                'ip_addresses' => ['   ', "\t", '1.1.1.1'],
            ])
        );
    }
}
