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

namespace App\Tests\Services\Wings\Services;

use PHPUnit\Framework\TestCase;
use App\Services\Wings\WingsConnection;
use App\Services\Wings\Services\SystemService;

/**
 * Pure Calagopus → FeatherWings system-info mapping (mocked connection, no HTTP).
 */
class SystemServiceCalagopusNormalizePureTest extends TestCase
{
    public function testNormalizeMergesOverviewEnrichment(): void
    {
        $connection = $this->createMock(WingsConnection::class);
        $connection->expects($this->once())
            ->method('get')
            ->with('/api/system/overview', [], 0)
            ->willReturn([
                'version' => '2.0.0',
                'architecture' => 'amd64',
                'kernel_version' => '6.1',
                'memory' => ['total_bytes' => 8589934592],
                'cpu' => ['cpu_count' => 8],
                'servers' => ['total' => 3],
                'container_type' => 'docker',
            ]);

        $service = new SystemService($connection);
        $mapped = (new \ReflectionMethod(SystemService::class, 'normalizeCalagopusSystemInfo'))
            ->invoke($service, [
                'version' => '1.0.0',
                'os' => 'linux',
                'architecture' => 'arm64',
                'cpu_count' => 2,
                'kernel_version' => '5.15',
            ]);

        $this->assertSame('2.0.0', $mapped['version']);
        $this->assertSame('amd64', $mapped['system']['architecture']);
        $this->assertSame(8, $mapped['system']['cpu_threads']);
        $this->assertSame(8589934592, $mapped['system']['memory_bytes']);
        $this->assertSame('linux', $mapped['system']['os']);
        $this->assertSame('linux', $mapped['system']['os_type']);
        $this->assertSame(['total' => 3], $mapped['servers']);
        $this->assertSame('docker', $mapped['container_type']);
        $this->assertSame('', $mapped['docker']['version']);
    }

    public function testNormalizeFallsBackWhenOverviewFails(): void
    {
        $connection = $this->createMock(WingsConnection::class);
        $connection->method('get')->willThrowException(new \RuntimeException('overview down'));

        $service = new SystemService($connection);
        $mapped = (new \ReflectionMethod(SystemService::class, 'normalizeCalagopusSystemInfo'))
            ->invoke($service, [
                'version' => '1.2.3',
                'os' => 'linux',
                'architecture' => 'x86_64',
                'cpu_count' => 4,
                'kernel_version' => '6.8',
            ]);

        $this->assertSame('1.2.3', $mapped['version']);
        $this->assertSame(4, $mapped['system']['cpu_threads']);
        $this->assertSame(0, $mapped['system']['memory_bytes']);
        $this->assertSame('x86_64', $mapped['system']['architecture']);
        $this->assertNull($mapped['servers']);
    }
}
