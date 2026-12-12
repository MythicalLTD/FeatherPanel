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

use PHPUnit\Framework\TestCase;
use App\Controllers\User\Vds\VmUserExtrasController;

/**
 * QEMU bootable device inventory + order parsing (no Proxmox).
 */
class VmBootOrderPureTest extends TestCase
{
    private function invoke(string $method, mixed ...$args): mixed
    {
        return (new \ReflectionMethod(VmUserExtrasController::class, $method))
            ->invokeArgs(new VmUserExtrasController(), $args);
    }

    public function testBootableDevicesClassifiesDiskCdromAndNet(): void
    {
        $devices = $this->invoke('bootableDevices', [
            'scsi0' => 'local-lvm:vm-1-disk-0,size=20G',
            'ide2' => 'local:iso/rescue.iso,media=cdrom',
            'net0' => 'virtio=AA:BB:CC:DD:EE:FF,bridge=vmbr0',
            'ide0' => 'local:iso/cloudinit.iso,media=cdrom',
            'unused0' => 'local:vm-1-disk-1',
        ]);

        $ids = array_column($devices, 'id');
        $this->assertSame(['scsi0', 'ide2', 'net0'], $ids);
        $byId = array_column($devices, null, 'id');
        $this->assertSame('disk', $byId['scsi0']['type']);
        $this->assertSame('cdrom', $byId['ide2']['type']);
        $this->assertSame('rescue.iso', $byId['ide2']['label']);
        $this->assertSame('net', $byId['net0']['type']);
    }

    public function testDescribeBootOrderHonoursOrderEquals(): void
    {
        $cfg = [
            'scsi0' => 'local:vm-disk,size=10G',
            'net0' => 'virtio=AA:BB:CC:DD:EE:FF',
            'ide2' => 'local:iso/a.iso,media=cdrom',
            'boot' => 'order=net0;scsi0;ide2',
        ];
        $out = $this->invoke('describeBootOrder', $cfg);

        $this->assertSame(['net0', 'scsi0', 'ide2'], $out['order']);
        $enabled = [];
        foreach ($out['devices'] as $d) {
            $enabled[$d['id']] = $d['enabled'];
        }
        $this->assertTrue($enabled['net0']);
        $this->assertTrue($enabled['scsi0']);
        $this->assertTrue($enabled['ide2']);
    }

    public function testDescribeBootOrderLegacyFallsBackToDisks(): void
    {
        $cfg = [
            'virtio0' => 'local:vm-disk,size=8G',
            'net0' => 'virtio=AA:BB:CC:DD:EE:FF',
            'boot' => 'cdn',
        ];
        $out = $this->invoke('describeBootOrder', $cfg);
        $this->assertSame(['virtio0'], $out['order']);
        $byId = array_column($out['devices'], null, 'id');
        $this->assertTrue($byId['virtio0']['enabled']);
        $this->assertFalse($byId['net0']['enabled']);
    }
}
