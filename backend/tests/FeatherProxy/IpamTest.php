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

namespace App\Tests\FeatherProxy;

use PHPUnit\Framework\TestCase;
use App\Services\FeatherProxy\Ipam;

class IpamTest extends TestCase
{
    public function testNormalizeMasksHostBits(): void
    {
        $this->assertSame('10.64.0.0/20', Ipam::normalize('10.64.3.7/20'));
        $this->assertNull(Ipam::normalize('10.64.0.0'));
        $this->assertNull(Ipam::normalize('10.64.0.0/33'));
        $this->assertNull(Ipam::normalize('not-a-subnet'));
    }

    public function testContainsAndOverlaps(): void
    {
        $this->assertTrue(Ipam::contains('10.64.0.0/24', '10.64.0.200'));
        $this->assertFalse(Ipam::contains('10.64.0.0/24', '10.64.1.1'));
        $this->assertTrue(Ipam::overlaps('10.64.0.0/16', '10.64.8.0/24'));
        $this->assertFalse(Ipam::overlaps('10.64.0.0/24', '10.64.1.0/24'));
    }

    public function testValidateNetwork(): void
    {
        $this->assertNull(Ipam::validateNetwork('10.64.0.0/20', 24));
        $this->assertNotNull(Ipam::validateNetwork('8.8.8.0/24', 26), 'public ranges are refused');
        $this->assertNotNull(Ipam::validateNetwork('100.96.0.0/20', 24), 'the node mesh is refused');
        $this->assertNotNull(Ipam::validateNetwork('10.64.0.0/20', 16), 'slice wider than the subnet');
        $this->assertNotNull(Ipam::validateNetwork('10.64.0.0/20', 30), 'slice narrower than /29');
        $this->assertNotNull(Ipam::validateNetwork('10.0.0.0/8', 29), 'too many slices');
    }

    public function testSlicesAreHandedOutInOrderAndSkipTakenOnes(): void
    {
        $this->assertSame(16, Ipam::sliceCount('10.64.0.0/20', 24));
        $this->assertSame('10.64.0.0/24', Ipam::nextSlice('10.64.0.0/20', 24, []));
        $this->assertSame('10.64.2.0/24', Ipam::nextSlice('10.64.0.0/20', 24, ['10.64.0.0/24', '10.64.1.0/24']));
        $taken = [];
        for ($i = 0; $i < 4; ++$i) {
            $taken[] = '10.64.0.' . ($i * 8) . '/29';
        }
        $this->assertNull(Ipam::nextSlice('10.64.0.0/27', 29, $taken), 'a full subnet has no slice left');
    }

    public function testAddressesSkipNetworkGatewayAndBroadcast(): void
    {
        $this->assertSame('10.64.0.1', Ipam::gateway('10.64.0.0/24'));
        $this->assertSame('10.64.0.2', Ipam::nextAddress('10.64.0.0/24', []));
        $this->assertSame('10.64.0.4', Ipam::nextAddress('10.64.0.0/24', ['10.64.0.2', '10.64.0.3']));
        $this->assertTrue(Ipam::isReserved('10.64.0.0/24', '10.64.0.0'));
        $this->assertTrue(Ipam::isReserved('10.64.0.0/24', '10.64.0.1'));
        $this->assertTrue(Ipam::isReserved('10.64.0.0/24', '10.64.0.255'));
        $this->assertFalse(Ipam::isReserved('10.64.0.0/24', '10.64.0.2'));
        // A /29 has 8 addresses: network, gateway, broadcast and 5 members.
        $taken = ['10.64.0.2', '10.64.0.3', '10.64.0.4', '10.64.0.5', '10.64.0.6'];
        $this->assertNull(Ipam::nextAddress('10.64.0.0/29', $taken));
    }

    public function testNextSubnetAvoidsOverlaps(): void
    {
        $this->assertSame('10.64.0.0/20', Ipam::nextSubnet([]));
        $this->assertSame('10.64.32.0/20', Ipam::nextSubnet(['10.64.0.0/19']));
    }

    public function testMeshIpIsDerivedFromTheNodeId(): void
    {
        $this->assertSame('100.96.0.1', Ipam::meshIpForNode(1));
        $this->assertSame('100.96.1.44', Ipam::meshIpForNode(300));
        $this->assertNull(Ipam::meshIpForNode(0));
        $this->assertNull(Ipam::meshIpForNode(65535));
    }

    public function testLabels(): void
    {
        $this->assertTrue(Ipam::isLabel('lobby-1'));
        $this->assertFalse(Ipam::isLabel('-lobby'));
        $this->assertFalse(Ipam::isLabel('Lobby'));
        $this->assertSame('my-survival-server', Ipam::toLabel('My Survival  Server!'));
        $this->assertSame('', Ipam::toLabel('!!!'));
        $this->assertSame('abc', Ipam::toLabel('abc-def', 4));
    }

    public function testWireGuardKeysAndEndpoints(): void
    {
        $this->assertTrue(Ipam::isWireGuardKey(base64_encode(random_bytes(32))));
        $this->assertFalse(Ipam::isWireGuardKey(base64_encode(random_bytes(31))));
        $this->assertFalse(Ipam::isWireGuardKey('not a key'));
        $this->assertTrue(Ipam::isEndpoint('203.0.113.5:51830'));
        $this->assertTrue(Ipam::isEndpoint('node1.example.com:51830'));
        $this->assertTrue(Ipam::isEndpoint('[2001:db8::1]:51830'));
        $this->assertFalse(Ipam::isEndpoint('node1.example.com'));
        $this->assertFalse(Ipam::isEndpoint('node1.example.com:70000'));
    }
}
