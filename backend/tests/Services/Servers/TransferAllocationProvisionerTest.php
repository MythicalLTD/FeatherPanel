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
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Pure slot / IP resolution for transfer allocation provisioning (no Wings/DB).
 */
class TransferAllocationProvisionerTest extends TestCase
{
    private TransferAllocationProvisioner $provisioner;

    protected function setUp(): void
    {
        $this->provisioner = new TransferAllocationProvisioner();
    }

    public function testProvisionMissingZeroNeededIsSuccess(): void
    {
        $result = $this->provisioner->provisionMissing(1, [], [], 1, 0);
        $this->assertSame(['success' => true, 'created' => 0], $result);

        $negative = $this->provisioner->provisionMissing(1, [], [], 1, -3);
        $this->assertSame(['success' => true, 'created' => 0], $negative);
    }

    public function testExtractWingsIpAddressesFromTopLevelAndNested(): void
    {
        $this->assertSame(
            ['1.2.3.4', '2001:db8::1'],
            $this->provisioner->extractWingsIpAddresses([
                'ip_addresses' => [' 1.2.3.4 ', '', '2001:db8::1', '1.2.3.4', 99, null],
            ])
        );
        $this->assertSame(
            ['10.0.0.1'],
            $this->provisioner->extractWingsIpAddresses([
                'data' => ['ip_addresses' => ['10.0.0.1']],
            ])
        );
        $this->assertSame([], $this->provisioner->extractWingsIpAddresses(['ip_addresses' => 'nope']));
        $this->assertSame([], $this->provisioner->extractWingsIpAddresses([]));
    }

    /**
     * @return iterable<string, array{string, list<string>, array<string, mixed>, string}>
     */
    public static function targetIpCases(): iterable
    {
        yield 'source still on wings' => ['203.0.113.9', ['203.0.113.9', '198.51.100.1'], [], '203.0.113.9'];
        yield 'public ipv4 in wings' => [
            '10.0.0.1',
            ['198.51.100.1', '0.0.0.0'],
            ['public_ip_v4' => '198.51.100.1'],
            '198.51.100.1',
        ];
        yield 'fallback zero' => ['10.0.0.1', ['0.0.0.0', '198.51.100.1'], [], '0.0.0.0'];
        yield 'first wings ip' => ['10.0.0.1', ['198.51.100.1', '198.51.100.2'], [], '198.51.100.1'];
    }

    /**
     * @param list<string> $wingsIps
     * @param array<string, mixed> $node
     */
    #[DataProvider('targetIpCases')]
    public function testResolveTargetIp(string $sourceIp, array $wingsIps, array $node, string $expected): void
    {
        $this->assertSame($expected, $this->provisioner->resolveTargetIp($sourceIp, $wingsIps, $node));
    }

    public function testResolveDestinationSlotsOrdersPrimaryAndFiltersPorts(): void
    {
        $source = [
            ['id' => 2, 'ip' => '10.0.0.2', 'port' => 25566],
            ['id' => 1, 'ip' => '10.0.0.1', 'port' => 25565],
            ['id' => 3, 'ip' => '10.0.0.3', 'port' => 0],
            ['id' => 4, 'ip' => '10.0.0.4', 'port' => 70000],
        ];
        $slots = $this->provisioner->resolveDestinationSlots(
            $source,
            1,
            10,
            ['203.0.113.1'],
            []
        );
        $this->assertSame(
            [
                ['ip' => '203.0.113.1', 'port' => 25565],
                ['ip' => '203.0.113.1', 'port' => 25566],
            ],
            $slots
        );
    }

    public function testResolveDestinationSlotsRespectsCountAndKeepsMatchingSourceIp(): void
    {
        $source = [
            ['id' => 10, 'ip' => '203.0.113.5', 'port' => 1000],
            ['id' => 11, 'ip' => '203.0.113.5', 'port' => 1001],
        ];
        $slots = $this->provisioner->resolveDestinationSlots(
            $source,
            10,
            1,
            ['203.0.113.5', '198.51.100.1'],
            []
        );
        $this->assertSame([['ip' => '203.0.113.5', 'port' => 1000]], $slots);
    }

    public function testResolveDestinationSlotsFallsBackToFirstSourceWhenPrimaryMissing(): void
    {
        $source = [
            ['id' => 5, 'ip' => '10.0.0.5', 'port' => 22],
            ['id' => 6, 'ip' => '10.0.0.6', 'port' => 23],
        ];
        $slots = $this->provisioner->resolveDestinationSlots(
            $source,
            999,
            2,
            ['0.0.0.0'],
            []
        );
        $this->assertSame(
            [
                ['ip' => '0.0.0.0', 'port' => 22],
                ['ip' => '0.0.0.0', 'port' => 23],
            ],
            $slots
        );
    }
}
