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

use PHPUnit\Framework\TestCase;
use App\Services\Vm\VmInstanceUtil;

class VmInstanceNetworkConfigTest extends TestCase
{
    public function testQemuIpconfigUsesPoolCidrInsteadOf24(): void
    {
        $result = VmInstanceUtil::buildNetworkConfig('qemu', $this->assignment(27), []);
        $this->assertSame('ip=203.0.113.2/27,gw=203.0.113.1', $result['config']['ipconfig0']);
        $this->assertSame('virtio,bridge=vmbr0', $result['config']['net0']);
    }

    public function testLxcNetUsesPoolCidrInsteadOf24(): void
    {
        $result = VmInstanceUtil::buildNetworkConfig('lxc', $this->assignment(27), []);
        $this->assertSame(
            'name=eth0,bridge=vmbr0,ip=203.0.113.2/27,gw=203.0.113.1',
            $result['config']['net0']
        );
    }

    public function testMissingCidrDefaultsTo24(): void
    {
        $assignments = $this->assignment(27);
        unset($assignments[0]['cidr']);
        $result = VmInstanceUtil::buildNetworkConfig('qemu', $assignments, []);
        $this->assertSame('ip=203.0.113.2/24,gw=203.0.113.1', $result['config']['ipconfig0']);
    }

    public function testExistingQemuBridgeIsKeptWhenAssignmentHasNone(): void
    {
        $assignments = $this->assignment(27);
        $assignments[0]['bridge'] = null;
        $result = VmInstanceUtil::buildNetworkConfig('qemu', $assignments, ['net0' => 'virtio=AA:BB:CC:DD:EE:01,bridge=vmbr18,firewall=1']);
        $this->assertSame('virtio=AA:BB:CC:DD:EE:01,bridge=vmbr18,firewall=1', $result['config']['net0']);
    }

    public function testExistingLxcBridgeIsKeptWhenAssignmentHasNone(): void
    {
        $assignments = $this->assignment(27);
        $assignments[0]['bridge'] = '';
        $result = VmInstanceUtil::buildNetworkConfig('lxc', $assignments, ['net0' => 'name=eth0,bridge=vmbr18,ip=dhcp']);
        $this->assertSame('name=eth0,bridge=vmbr18,ip=203.0.113.2/27,gw=203.0.113.1', $result['config']['net0']);
    }

    public function testAssignedBridgeStillOverridesTheExistingOne(): void
    {
        $assignments = $this->assignment(27);
        $assignments[0]['bridge'] = 'vmbr5';
        $result = VmInstanceUtil::buildNetworkConfig('qemu', $assignments, ['net0' => 'virtio=AA:BB:CC:DD:EE:01,bridge=vmbr18']);
        $this->assertSame('virtio=AA:BB:CC:DD:EE:01,bridge=vmbr5', $result['config']['net0']);
    }

    public function testVmbr0IsOnlyTheLastResort(): void
    {
        $assignments = $this->assignment(27);
        $assignments[0]['bridge'] = null;
        $result = VmInstanceUtil::buildNetworkConfig('lxc', $assignments, []);
        $this->assertStringContainsString('bridge=vmbr0,', $result['config']['net0']);
    }

    public function testExtractBridgeFromNetConfig(): void
    {
        $this->assertSame('vmbr18', VmInstanceUtil::extractBridgeFromNetConfig('virtio=AA:BB:CC:DD:EE:01,bridge=vmbr18,firewall=1'));
        $this->assertSame('vmbr18', VmInstanceUtil::extractBridgeFromNetConfig('bridge=vmbr18'));
        $this->assertSame('vmbr1', VmInstanceUtil::extractBridgeFromNetConfig('name=eth0,bridge=vmbr1,ip=10.0.0.2/24'));
        $this->assertNull(VmInstanceUtil::extractBridgeFromNetConfig('virtio=AA:BB:CC:DD:EE:01'));
        $this->assertNull(VmInstanceUtil::extractBridgeFromNetConfig('virtio=AA:BB:CC:DD:EE:01,mybridge=vmbr2'));
        $this->assertNull(VmInstanceUtil::extractBridgeFromNetConfig(null));
        $this->assertNull(VmInstanceUtil::extractBridgeFromNetConfig(['bridge=vmbr1']));
    }

    public function testCollectBridgesFromConfigOnlyReadsNetInterfaces(): void
    {
        $bridges = VmInstanceUtil::collectBridgesFromConfig([
            'net0' => 'virtio=AA:BB:CC:DD:EE:01,bridge=vmbr18',
            'net1' => 'virtio=AA:BB:CC:DD:EE:02,bridge=vmbr20',
            'net2' => 'virtio=AA:BB:CC:DD:EE:03',
            'netx' => 'bridge=vmbr1',
            'memory' => 2048,
            'description' => 'bridge=vmbr9',
        ]);
        $this->assertSame(['net0' => 'vmbr18', 'net1' => 'vmbr20'], $bridges);
    }

    public function testApplyKnownBridgesFillsOnlyKnownInterfaces(): void
    {
        $assignments = [
            ['network_key' => 'net0', 'bridge' => null],
            ['network_key' => 'net1', 'bridge' => 'vmbr9'],
            ['network_key' => 'net2', 'bridge' => 'vmbr4'],
            ['bridge' => null],
        ];
        $result = VmInstanceUtil::applyKnownBridges($assignments, ['net0' => 'vmbr18', 'net1' => 'vmbr20']);
        $this->assertSame('vmbr18', $result[0]['bridge']);
        $this->assertSame('vmbr20', $result[1]['bridge']);
        $this->assertSame('vmbr4', $result[2]['bridge']);
        $this->assertNull($result[3]['bridge']);
        $this->assertSame([], VmInstanceUtil::applyKnownBridges([], ['net0' => 'vmbr1']));
    }

    public function testFillMissingBridgesUsesCurrentConfigThenVmbr0(): void
    {
        $assignments = [
            ['network_key' => 'net0', 'bridge' => null],
            ['network_key' => 'net1', 'bridge' => ''],
            ['network_key' => 'net2', 'bridge' => 'vmbr4'],
            ['bridge' => null],
        ];
        $result = VmInstanceUtil::fillMissingBridges($assignments, [
            'net0' => 'virtio=AA:BB:CC:DD:EE:01,bridge=vmbr18',
            'net2' => 'virtio=AA:BB:CC:DD:EE:03,bridge=vmbr99',
        ]);
        $this->assertSame('vmbr18', $result[0]['bridge']);
        $this->assertSame('vmbr0', $result[1]['bridge']);
        $this->assertSame('vmbr4', $result[2]['bridge']);
        $this->assertSame('vmbr0', $result[3]['bridge']);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function assignment(int $cidr = 27): array
    {
        return [[
            'network_key' => 'net0',
            'ip' => '203.0.113.2',
            'cidr' => $cidr,
            'gateway' => '203.0.113.1',
            'bridge' => 'vmbr0',
            'interface_name' => 'eth0',
            'is_primary' => true,
        ]];
    }
}
