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

use App\Services\Vm\VmInstanceUtil;
use PHPUnit\Framework\TestCase;

/**
 * Private qemuCdromIsoVolidsFromConfig — ISO slots only, skip cloud-init / none.
 */
class VmQemuCdromIsoVolidsPureTest extends TestCase
{
    /**
     * @param array<string, mixed> $config
     *
     * @return list<string>
     */
    private function extract(array $config): array
    {
        $method = new \ReflectionMethod(VmInstanceUtil::class, 'qemuCdromIsoVolidsFromConfig');

        return $method->invoke(null, $config);
    }

    public function testCollectsCdromVolidsAndDedupes(): void
    {
        $out = $this->extract([
            'scsi0' => 'local-lvm:vm-100-disk-0,size=32G',
            'ide2' => 'local:iso/ubuntu.iso,media=cdrom',
            'sata1' => 'nfs:iso/tools.iso,media=cdrom,cache=writeback',
            'ide3' => 'local:iso/ubuntu.iso,media=cdrom',
            'net0' => 'virtio=AA:BB:CC:DD:EE:FF,bridge=vmbr0',
        ]);

        $this->assertSame(['local:iso/ubuntu.iso', 'nfs:iso/tools.iso'], $out);
    }

    public function testSkipsCloudInitNoneAndNonCdrom(): void
    {
        $out = $this->extract([
            'ide0' => 'local:iso/cloudinit.iso,media=cdrom',
            'ide1' => 'local:iso/seed,media=cdrom,cloud-init=1',
            'ide2' => 'none,media=cdrom',
            'scsi0' => 'local:iso/not-mounted.iso',
            'ide9' => '',
            12 => 'local:iso/x.iso,media=cdrom',
        ]);

        $this->assertSame([], $out);
    }
}
