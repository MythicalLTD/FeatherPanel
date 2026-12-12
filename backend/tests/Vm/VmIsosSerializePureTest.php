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
use App\Controllers\Admin\VmIsosController;

/**
 * Admin ISO library row serializer (no DB / Proxmox).
 */
class VmIsosSerializePureTest extends TestCase
{
    public function testSerializeProviderRow(): void
    {
        $out = VmIsosController::serialize([
            'id' => '9',
            'kind' => 'provider',
            'vm_node_id' => null,
            'node_name' => null,
            'pve_node' => null,
            'storage' => 'local',
            'volid' => 'local:iso/ubuntu.iso',
            'name' => 'Ubuntu',
            'description' => 'LTS',
            'category' => 'linux',
            'visible' => '1',
            'sort_order' => '3',
            'vm_instance_id' => null,
            'vm_hostname' => null,
            'source' => 'library',
            'source_url' => null,
            'size_bytes' => '2048',
            'status' => 'ready',
            'approval' => 'approved',
            'error' => null,
            'created_at' => '2025-01-01 00:00:00',
        ]);

        $this->assertSame(9, $out['id']);
        $this->assertSame('provider', $out['kind']);
        $this->assertNull($out['vm_node_id']);
        $this->assertSame('ubuntu.iso', $out['file']);
        $this->assertTrue($out['visible']);
        $this->assertSame(3, $out['sort_order']);
        $this->assertNull($out['owner']);
        $this->assertSame(2048, $out['size']);
    }

    public function testSerializeUserRowWithOwner(): void
    {
        $out = VmIsosController::serialize([
            'id' => 2,
            'kind' => 'user',
            'vm_node_id' => '4',
            'node_name' => 'node-a',
            'pve_node' => 'pve1',
            'storage' => 'iso',
            'volid' => 'iso:iso/fpu-1-x.iso',
            'name' => 'Mine',
            'description' => null,
            'category' => 'other',
            'visible' => 0,
            'sort_order' => 0,
            'user_id' => '11',
            'owner_username' => 'alice',
            'owner_uuid' => 'u-alice',
            'vm_instance_id' => '7',
            'vm_hostname' => 'vds-7',
            'source' => 'upload',
            'source_url' => null,
            'size_bytes' => 100,
            'status' => 'ready',
            'approval' => 'pending',
            'error' => null,
            'created_at' => '2025-02-01 00:00:00',
        ]);

        $this->assertSame(4, $out['vm_node_id']);
        $this->assertFalse($out['visible']);
        $this->assertSame(['id' => 11, 'username' => 'alice', 'uuid' => 'u-alice'], $out['owner']);
        $this->assertSame(7, $out['vm_instance_id']);
        $this->assertSame('vds-7', $out['vm_hostname']);
        $this->assertSame('fpu-1-x.iso', $out['file']);
    }
}
