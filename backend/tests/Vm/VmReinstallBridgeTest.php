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

namespace App\Tests\Vm;

use App\App;
use App\Chat\Database;
use PHPUnit\Framework\TestCase;
use App\Services\Proxmox\Proxmox;
use App\Services\Vm\VmInstanceUtil;

/**
 * A reinstalled VM keeps the network bridge(s) of the VM it replaces.
 */
class VmReinstallBridgeTest extends TestCase
{
    private \PDO $pdo;
    /** @var list<int> */
    private array $vmIds = [];
    /** @var list<int> */
    private array $ipIds = [];

    protected function setUp(): void
    {
        $app = new App(false, false, true);
        $app->getDatabase();
        $this->pdo = Database::getPdoConnection();
    }

    protected function tearDown(): void
    {
        $this->pdo->exec('SET FOREIGN_KEY_CHECKS=0');
        foreach ($this->vmIds as $id) {
            $this->pdo->prepare('DELETE FROM featherpanel_vm_instance_ips WHERE vm_instance_id = :id')->execute(['id' => $id]);
            $this->pdo->prepare('DELETE FROM featherpanel_vm_instance_activities WHERE vm_instance_id = :id')->execute(['id' => $id]);
            $this->pdo->prepare('DELETE FROM featherpanel_vm_instances WHERE id = :id')->execute(['id' => $id]);
        }
        foreach ($this->ipIds as $id) {
            $this->pdo->prepare('DELETE FROM featherpanel_vm_ips WHERE id = :id')->execute(['id' => $id]);
        }
        $this->pdo->exec('SET FOREIGN_KEY_CHECKS=1');
    }

    public function testBridgeRecordedWhenReinstallStartedIsApplied(): void
    {
        $vm = $this->vm([['net0', null]]);
        $applied = $this->reinstall($vm, ['bridges' => ['net0' => 'vmbr18']], ['net0' => 'virtio=AA:BB:CC:DD:EE:01,bridge=vmbr0']);

        $this->assertStringContainsString('bridge=vmbr18', $applied['net0']);
        $this->assertStringNotContainsString('vmbr0', $applied['net0']);
        $this->assertSame('vmbr18', $this->storedBridge($vm, 'net0'));
    }

    public function testTaskWithoutRecordedBridgesReadsTheOldVm(): void
    {
        $vm = $this->vm([['net0', null]]);
        $applied = $this->reinstall($vm, [], ['net0' => 'virtio=AA:BB:CC:DD:EE:01,bridge=vmbr0'], ['net0' => 'virtio=AA:BB:CC:DD:EE:02,bridge=vmbr18,firewall=1']);

        $this->assertStringContainsString('bridge=vmbr18', $applied['net0']);
        $this->assertSame('vmbr18', $this->storedBridge($vm, 'net0'));
    }

    public function testRunningBridgeWinsOverStoredDefault(): void
    {
        $vm = $this->vm([['net0', 'vmbr0']]);
        $applied = $this->reinstall($vm, ['bridges' => ['net0' => 'vmbr18']], ['net0' => 'virtio=AA:BB:CC:DD:EE:01,bridge=vmbr0']);

        $this->assertStringContainsString('bridge=vmbr18', $applied['net0']);
        $this->assertSame('vmbr18', $this->storedBridge($vm, 'net0'));
    }

    public function testStoredBridgeIsKeptWhenOldVmCannotBeRead(): void
    {
        $vm = $this->vm([['net0', 'vmbr7']]);
        $applied = $this->reinstall($vm, [], ['net0' => 'virtio=AA:BB:CC:DD:EE:01,bridge=vmbr0'], null);

        $this->assertStringContainsString('bridge=vmbr7', $applied['net0']);
        $this->assertSame('vmbr7', $this->storedBridge($vm, 'net0'));
    }

    public function testUnknownBridgeKeepsTheClonedInterfaceBridgeInsteadOfVmbr0(): void
    {
        $vm = $this->vm([['net0', null]]);
        $applied = $this->reinstall($vm, [], ['net0' => 'virtio=AA:BB:CC:DD:EE:01,bridge=vmbr3'], null);

        $this->assertStringContainsString('bridge=vmbr3', $applied['net0']);
        $this->assertSame('vmbr3', $this->storedBridge($vm, 'net0'));
    }

    public function testVmbr0IsStoredWhenNothingElseKnowsTheBridge(): void
    {
        $vm = $this->vm([['net0', null]]);
        $applied = $this->reinstall($vm, [], ['net0' => 'virtio=AA:BB:CC:DD:EE:01'], null);

        $this->assertStringContainsString('bridge=vmbr0', $applied['net0']);
        $this->assertSame('vmbr0', $this->storedBridge($vm, 'net0'));
    }

    public function testEveryInterfaceKeepsItsOwnBridge(): void
    {
        $vm = $this->vm([['net0', null], ['net1', 'vmbr9']]);
        $applied = $this->reinstall(
            $vm,
            ['bridges' => ['net0' => 'vmbr18', 'net1' => 'vmbr20']],
            ['net0' => 'virtio=AA:BB:CC:DD:EE:01,bridge=vmbr0', 'net1' => 'virtio=AA:BB:CC:DD:EE:03,bridge=vmbr0']
        );

        $this->assertStringContainsString('bridge=vmbr18', $applied['net0']);
        $this->assertStringContainsString('bridge=vmbr20', $applied['net1']);
        $this->assertSame('vmbr18', $this->storedBridge($vm, 'net0'));
        $this->assertSame('vmbr20', $this->storedBridge($vm, 'net1'));
    }

    public function testLxcKeepsBridge(): void
    {
        $vm = $this->vm([['net0', null]], 'lxc');
        $applied = $this->reinstall($vm, ['bridges' => ['net0' => 'vmbr18'], 'vm_type' => 'lxc'], ['net0' => 'name=eth0,bridge=vmbr0,ip=dhcp'], null, 'lxc');

        $this->assertStringContainsString('bridge=vmbr18', $applied['net0']);
        $this->assertStringContainsString('name=eth0', $applied['net0']);
    }

    /**
     * Run completeReinstallAfterClone against a mocked Proxmox client and return the network keys it applied.
     *
     * @param array<string, mixed> $vm
     * @param array<string, mixed> $meta extra reinstall task data
     * @param array<string, string> $cloneConfig config of the freshly cloned VM
     * @param array<string, string>|null $oldConfig config of the VM being replaced, null when it cannot be read
     *
     * @return array<string, string>
     */
    private function reinstall(array $vm, array $meta, array $cloneConfig, ?array $oldConfig = [], string $vmType = 'qemu'): array
    {
        $oldVmid = (int) $vm['vmid'];
        $newVmid = $oldVmid + 1;

        $client = $this->createMock(Proxmox::class);
        $client->method('getVmConfig')->willReturnCallback(
            static function (string $node, int $vmid) use ($oldVmid, $oldConfig, $cloneConfig): array {
                if ($vmid === $oldVmid) {
                    return $oldConfig !== null ? ['ok' => true, 'config' => $oldConfig, 'error' => null] : ['ok' => false, 'config' => null, 'error' => 'gone'];
                }

                return ['ok' => true, 'config' => $cloneConfig, 'error' => null];
            }
        );
        $captured = [];
        $client->method('setVmConfig')->willReturnCallback(
            static function (string $node, int $vmid, string $type, array $config) use (&$captured): array {
                $captured = $config;

                return ['ok' => true];
            }
        );
        $client->method('stopVm')->willReturn(['ok' => true]);
        $client->method('deleteVm')->willReturn(['ok' => true]);
        $client->method('startVm')->willReturn(['ok' => true]);

        $pending = [
            'vm_type' => $vmType,
            'vmid' => $newVmid,
            'target_node' => 'pve',
            'user_uuid' => $vm['user_uuid'],
            'hostname' => 'reinstall-test',
        ];
        $meta += [
            'old_vmid' => $oldVmid,
            'instance_id' => (int) $vm['id'],
            'ci_user' => 'debian',
            'ci_password' => bin2hex(random_bytes(8)),
            'memory' => 512,
            'cpus' => 1,
            'cores' => 1,
            'disk_gb' => 0,
        ];

        $this->pdo->exec('SET FOREIGN_KEY_CHECKS=0'); // activity and mail rows point at a VM node this fixture does not create
        try {
            VmInstanceUtil::completeReinstallAfterClone('reinstall-' . bin2hex(random_bytes(4)), $pending, $meta, $client, true);
        } finally {
            $this->pdo->exec('SET FOREIGN_KEY_CHECKS=1');
        }

        return array_filter($captured, static fn ($key): bool => (bool) preg_match('/^net\d+$/', (string) $key), ARRAY_FILTER_USE_KEY);
    }

    /**
     * @param list<array{0: string, 1: string|null}> $networks network key and stored bridge
     *
     * @return array<string, mixed>
     */
    private function vm(array $networks, string $vmType = 'qemu'): array
    {
        $row = ['user_uuid' => 'reinstall-bridge-test', 'vmid' => random_int(100000, 899999), 'vm_type' => $vmType];
        foreach ($this->pdo->query('SHOW COLUMNS FROM featherpanel_vm_instances')->fetchAll(\PDO::FETCH_ASSOC) as $col) {
            if (isset($row[$col['Field']]) || $col['Null'] === 'YES' || $col['Default'] !== null || str_contains((string) $col['Extra'], 'auto')) {
                continue;
            }
            if (preg_match('/int|decimal|float|double/', (string) $col['Type'])) {
                $row[$col['Field']] = 1;
            } elseif (str_starts_with((string) $col['Type'], 'enum')) {
                $row[$col['Field']] = trim(explode(',', substr((string) $col['Type'], 5))[0], "')");
            } else {
                $row[$col['Field']] = 'test-' . bin2hex(random_bytes(4));
            }
        }
        $this->pdo->exec('SET FOREIGN_KEY_CHECKS=0');
        $columns = implode(',', array_map(static fn (string $c): string => '`' . $c . '`', array_keys($row)));
        $this->pdo->prepare('INSERT INTO featherpanel_vm_instances (' . $columns . ') VALUES (' . implode(',', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));
        $id = (int) $this->pdo->lastInsertId();
        $this->vmIds[] = $id;

        foreach ($networks as $index => [$key, $bridge]) {
            $octet = random_int(1, 250);
            $this->pdo->prepare('INSERT INTO featherpanel_vm_ips (vm_node_id, ip, cidr, gateway) VALUES (1, :ip, 24, :gw)')
                ->execute(['ip' => '198.51.' . random_int(1, 250) . '.' . $octet, 'gw' => '198.51.100.1']);
            $ipId = (int) $this->pdo->lastInsertId();
            $this->ipIds[] = $ipId;
            $this->pdo->prepare('INSERT INTO featherpanel_vm_instance_ips (vm_instance_id, vm_ip_id, network_key, bridge, interface_name, is_primary, sort_order) VALUES (:i, :ip, :k, :b, :n, :p, :o)')
                ->execute(['i' => $id, 'ip' => $ipId, 'k' => $key, 'b' => $bridge, 'n' => 'eth' . $index, 'p' => $index === 0 ? 1 : 0, 'o' => $index]);
        }
        $this->pdo->exec('UPDATE featherpanel_vm_instances SET vm_ip_id = ' . (int) $this->ipIds[count($this->ipIds) - count($networks)] . ' WHERE id = ' . $id);
        $this->pdo->exec('SET FOREIGN_KEY_CHECKS=1');

        $vm = $this->pdo->query('SELECT * FROM featherpanel_vm_instances WHERE id = ' . $id)->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($vm);

        return $vm;
    }

    /**
     * @param array<string, mixed> $vm
     */
    private function storedBridge(array $vm, string $networkKey): ?string
    {
        $stmt = $this->pdo->prepare('SELECT bridge FROM featherpanel_vm_instance_ips WHERE vm_instance_id = :id AND network_key = :key');
        $stmt->execute(['id' => $vm['id'], 'key' => $networkKey]);
        $value = $stmt->fetchColumn();

        return is_string($value) ? $value : null;
    }
}
