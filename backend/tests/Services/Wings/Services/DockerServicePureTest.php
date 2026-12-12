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
use App\Services\Wings\Services\DockerService;
use PHPUnit\Framework\Attributes\DataProvider;

class DockerServicePureTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private function diskUsagePayload(): array
    {
        return [
            'containers_size' => 1024,
            'images_total' => 10,
            'images_active' => 4,
            'images_size' => 2048,
            'build_cache_size' => 512,
        ];
    }

    private function serviceWithDiskUsage(array $payload): DockerService
    {
        $connection = $this->createMock(WingsConnection::class);
        $connection->method('get')->with('/api/system/docker/disk')->willReturn($payload);

        return new DockerService($connection);
    }

    public function testDerivedDiskMetricsAndPercents(): void
    {
        $service = $this->serviceWithDiskUsage($this->diskUsagePayload());

        $this->assertSame(1024, $service->getContainersSize());
        $this->assertSame(10, $service->getTotalImages());
        $this->assertSame(4, $service->getActiveImages());
        $this->assertSame(6, $service->getInactiveImages());
        $this->assertSame(2048, $service->getImagesSize());
        $this->assertSame(512, $service->getBuildCacheSize());
        $this->assertSame(3584, $service->getTotalDockerDiskUsage());
        $this->assertSame(40.0, $service->getActiveImagesPercent());
        $this->assertTrue($service->hasInactiveImages());
        $this->assertTrue($service->hasBuildCache());
        $this->assertSame(512, $service->getPotentialSpaceSavings());
    }

    public function testActiveImagesPercentIsZeroWhenNoImages(): void
    {
        $service = $this->serviceWithDiskUsage([
            'containers_size' => 0,
            'images_total' => 0,
            'images_active' => 0,
            'images_size' => 0,
            'build_cache_size' => 0,
        ]);

        $this->assertSame(0.0, $service->getActiveImagesPercent());
        $this->assertFalse($service->hasInactiveImages());
        $this->assertFalse($service->hasBuildCache());
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function formatBytesCases(): iterable
    {
        yield 'bytes' => [500, '500 B'];
        yield 'kb' => [2048, '2 KB'];
        yield 'mb' => [1048576, '1 MB'];
        yield 'gb' => [1073741824, '1 GB'];
    }

    #[DataProvider('formatBytesCases')]
    public function testFormatBytes(int $bytes, string $expected): void
    {
        $connection = $this->createMock(WingsConnection::class);
        $service = new DockerService($connection);
        $this->assertSame($expected, $service->formatBytes($bytes));
    }

    public function testFormattedSummaryUsesFormatBytes(): void
    {
        $service = $this->serviceWithDiskUsage($this->diskUsagePayload());
        $summary = $service->getFormattedDockerDiskUsage();

        $this->assertSame('1 KB', $summary['containers_size']);
        $this->assertSame('2 KB', $summary['images_size']);
        $this->assertSame('512 B', $summary['build_cache_size']);
        $this->assertSame('3.5 KB', $summary['total_size']);
        $this->assertSame(10, $summary['images_total']);
        $this->assertSame(4, $summary['images_active']);
        $this->assertSame(6, $summary['images_inactive']);
        $this->assertSame(40.0, $summary['active_images_percent']);
    }

    public function testPruneDockerImagesDeletesPruneEndpoint(): void
    {
        $connection = $this->createMock(WingsConnection::class);
        $connection->expects($this->once())
            ->method('delete')
            ->with('/api/system/docker/image/prune')
            ->willReturn(['SpaceReclaimed' => 99]);

        $this->assertSame(['SpaceReclaimed' => 99], (new DockerService($connection))->pruneDockerImages());
    }
}
