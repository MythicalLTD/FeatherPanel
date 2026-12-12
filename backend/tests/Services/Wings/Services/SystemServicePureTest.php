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
use PHPUnit\Framework\Attributes\DataProvider;
use App\Services\Wings\Exceptions\WingsRequestException;

/**
 * Pure SystemService helpers + mocked path/payload builders (no Wings HTTP).
 */
class SystemServicePureTest extends TestCase
{
    public function testIsFeatherWingsSystemShape(): void
    {
        $this->assertTrue(SystemService::isFeatherWingsSystemShape(['system' => ['memory_bytes' => 1]]));
        $this->assertFalse(SystemService::isFeatherWingsSystemShape(['architecture' => 'amd64']));
        $this->assertFalse(SystemService::isFeatherWingsSystemShape(['system' => 'not-array']));
    }

    public function testEmptyUtilizationMergesOverrides(): void
    {
        $empty = SystemService::emptyUtilization();
        $this->assertSame(0, $empty['memory_total']);
        $this->assertSame(0.0, $empty['cpu_percent']);
        $this->assertSame([], $empty['disk_details']);

        $merged = SystemService::emptyUtilization(['memory_used' => 42, 'cpu_percent' => 12.5]);
        $this->assertSame(42, $merged['memory_used']);
        $this->assertSame(12.5, $merged['cpu_percent']);
        $this->assertSame(0, $merged['disk_total']);
    }

    public function testUtilizationFromSystemInfoPrefersNestedMemory(): void
    {
        $result = SystemService::utilizationFromSystemInfo([
            'system' => ['memory_bytes' => 8192],
        ]);
        $this->assertSame(8192, $result['memory_total']);
        $this->assertSame(0, $result['memory_used']);
        $this->assertSame(0.0, $result['cpu_percent']);
    }

    public function testUtilizationFromCalagopusStatsReadsNestedOrFlat(): void
    {
        $nested = SystemService::utilizationFromCalagopusStats([
            'stats' => [
                'memory' => ['total' => 100, 'used' => 40],
                'disk' => ['total' => 200, 'used' => 50],
                'cpu' => ['used' => 33.3],
            ],
        ]);
        $this->assertSame(100, $nested['memory_total']);
        $this->assertSame(40, $nested['memory_used']);
        $this->assertSame(200, $nested['disk_total']);
        $this->assertSame(50, $nested['disk_used']);
        $this->assertSame(33.3, $nested['cpu_percent']);

        $flat = SystemService::utilizationFromCalagopusStats([
            'memory' => ['total' => 10, 'used' => 5],
            'disk' => ['total' => 20, 'used' => 8],
            'cpu' => ['used' => 1.5],
        ]);
        $this->assertSame(10, $flat['memory_total']);
        $this->assertSame(1.5, $flat['cpu_percent']);
    }

    public function testUtilizationFromCalagopusOverviewMapsMemoryOnly(): void
    {
        $result = SystemService::utilizationFromCalagopusOverview([
            'memory' => ['total_bytes' => 4096, 'used_bytes' => 1024],
        ]);
        $this->assertSame(4096, $result['memory_total']);
        $this->assertSame(1024, $result['memory_used']);
        $this->assertSame(0.0, $result['cpu_percent']);
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function formatBytesCases(): iterable
    {
        yield 'bytes' => [100, '100 B'];
        yield 'kb' => [1024, '1 KB'];
        yield 'mb' => [1048576, '1 MB'];
    }

    #[DataProvider('formatBytesCases')]
    public function testFormatBytes(int $bytes, string $expected): void
    {
        $service = new SystemService($this->createMock(WingsConnection::class));
        $this->assertSame($expected, $service->formatBytes($bytes));
    }

    public function testGetSystemInfoAppendsV2Query(): void
    {
        $connection = $this->createMock(WingsConnection::class);
        $connection->expects($this->exactly(2))
            ->method('get')
            ->willReturnCallback(function (string $endpoint) {
                static $i = 0;
                $expected = $i === 0 ? '/api/system' : '/api/system?v=2';
                ++$i;
                $this->assertSame($expected, $endpoint);

                return ['version' => '1.0'];
            });

        $service = new SystemService($connection);
        $this->assertSame(['version' => '1.0'], $service->getSystemInfo('v1'));
        $this->assertSame(['version' => '1.0'], $service->getSystemInfo('v2'));
    }

    public function testGetSystemIPsSoftFailsOn404AndNormalizesShapes(): void
    {
        $missing = $this->createMock(WingsConnection::class);
        $missing->method('get')->willThrowException(new WingsRequestException('gone', 404));
        $this->assertSame(['ip_addresses' => []], (new SystemService($missing))->getSystemIPs());

        $top = $this->createMock(WingsConnection::class);
        $top->method('get')->willReturn(['ip_addresses' => ['1.1.1.1', 2, '2.2.2.2']]);
        $this->assertSame(['ip_addresses' => ['1.1.1.1', '2.2.2.2']], (new SystemService($top))->getSystemIPs());

        $nested = $this->createMock(WingsConnection::class);
        $nested->method('get')->willReturn(['data' => ['ip_addresses' => ['9.9.9.9']]]);
        $this->assertSame(['ip_addresses' => ['9.9.9.9']], (new SystemService($nested))->getSystemIPs());

        $empty = $this->createMock(WingsConnection::class);
        $empty->method('get')->willReturn(['other' => true]);
        $this->assertSame(['ip_addresses' => []], (new SystemService($empty))->getSystemIPs());
    }

    public function testGetSystemIPsRethrowsNon404(): void
    {
        $connection = $this->createMock(WingsConnection::class);
        $connection->method('get')->willThrowException(new WingsRequestException('auth', 401));

        $this->expectException(WingsRequestException::class);
        $this->expectExceptionCode(401);
        (new SystemService($connection))->getSystemIPs();
    }

    public function testGetBackupDestinationsFallsBackOnThrowable(): void
    {
        $connection = $this->createMock(WingsConnection::class);
        $connection->method('get')->willThrowException(new \RuntimeException('old daemon'));

        $this->assertSame(
            [
                'default_adapter' => 'wings',
                'pbs' => ['enabled' => false, 'configured' => false],
            ],
            (new SystemService($connection))->getBackupDestinations()
        );
    }

    public function testTriggerSelfUpdateChoosesEndpointAndRetries(): void
    {
        $connection = $this->createMock(WingsConnection::class);
        $connection->expects($this->exactly(2))
            ->method('post')
            ->willReturnCallback(function (string $endpoint, array $options, array $headers, int $maxRetries) {
                static $i = 0;
                if ($i === 0) {
                    $this->assertSame('/api/system/self-update', $endpoint);
                    $this->assertSame(0, $maxRetries);
                } else {
                    $this->assertSame('/api/system/upgrade', $endpoint);
                    $this->assertSame(3, $maxRetries);
                }
                ++$i;

                return ['ok' => true];
            });

        $service = new SystemService($connection);
        $this->assertSame(['ok' => true], $service->triggerSelfUpdate(['tag' => 'v1'], true, false));
        $this->assertSame(['ok' => true], $service->triggerSelfUpdate(['url' => 'https://x'], false, true));
    }

    public function testExecuteCommandBuildsOptionalPayloadFields(): void
    {
        $connection = $this->createMock(WingsConnection::class);
        $connection->expects($this->once())
            ->method('post')
            ->with('/api/system/terminal/exec', [
                'command' => 'uptime',
                'timeout_seconds' => 15,
                'working_directory' => '/tmp',
                'environment' => ['FOO' => 'bar'],
            ])
            ->willReturn(['exit_code' => 0]);

        $this->assertSame(
            ['exit_code' => 0],
            (new SystemService($connection))->executeCommand('uptime', 15, '/tmp', ['FOO' => 'bar'])
        );
    }

    public function testGetSystemLogFileEncodesAndCapsLines(): void
    {
        $connection = $this->createMock(WingsConnection::class);
        $connection->expects($this->once())
            ->method('getRaw')
            ->with('/api/system/logs/install.log?lines=500', ['Accept' => 'text/plain'])
            ->willReturn('line');

        $this->assertSame(
            'line',
            (new SystemService($connection))->getSystemLogFile('install.log', 900)
        );
    }

    public function testGetDiagnosticsBuildsQueryAndChoosesRawVsJson(): void
    {
        $rawConn = $this->createMock(WingsConnection::class);
        $rawConn->expects($this->once())
            ->method('getRaw')
            ->with(
                $this->callback(static function (string $endpoint): bool {
                    parse_str(parse_url($endpoint, PHP_URL_QUERY) ?: '', $q);

                    return str_starts_with($endpoint, '/api/diagnostics?')
                        && ($q['include_endpoints'] ?? null) === 'true'
                        && ($q['include_logs'] ?? null) === 'false'
                        && (int) ($q['log_lines'] ?? 0) === 1
                        && ($q['format'] ?? null) === 'text'
                        && !isset($q['upload_api_url']);
                }),
                ['Accept' => 'text/plain']
            )
            ->willReturn("diag\n");

        $this->assertSame(
            "diag\n",
            (new SystemService($rawConn))->getDiagnostics(true, false, 0, 'text', 'https://ignored')
        );

        $jsonConn = $this->createMock(WingsConnection::class);
        $jsonConn->expects($this->once())
            ->method('get')
            ->with($this->callback(static function (string $endpoint): bool {
                parse_str(parse_url($endpoint, PHP_URL_QUERY) ?: '', $q);

                return ($q['format'] ?? null) === 'url'
                    && ($q['upload_api_url'] ?? null) === 'https://upload.example';
            }))
            ->willReturn(['url' => 'https://report.example']);

        $this->assertSame(
            ['url' => 'https://report.example'],
            (new SystemService($jsonConn))->getDiagnostics(null, null, null, 'url', 'https://upload.example')
        );
    }

    public function testCreateNodeBackupPostsModeFlags(): void
    {
        $connection = $this->createMock(WingsConnection::class);
        $connection->expects($this->once())
            ->method('post')
            ->with(
                '/api/system/node-backup',
                ['mode' => 'incremental', 'migration' => true, 'quiesce' => false],
                [],
                1,
                60
            )
            ->willReturn(['uuid' => 'nb-1']);

        $this->assertSame(
            ['uuid' => 'nb-1'],
            (new SystemService($connection))->createNodeBackup('incremental', true, false)
        );
    }

    public function testUtilizationGettersComputePercentsFromMockedUtilization(): void
    {
        $connection = $this->createMock(WingsConnection::class);
        $connection->method('get')
            ->with('/api/system/utilization', [], 3)
            ->willReturn([
                'memory_total' => 1000,
                'memory_used' => 250,
                'swap_total' => 100,
                'swap_used' => 25,
                'disk_total' => 4000,
                'disk_used' => 1000,
                'cpu_percent' => 12.345,
                'load_average1' => 1.1,
                'load_average5' => 2.2,
                'load_average15' => 3.3,
                'disk_details' => [['path' => '/']],
            ]);

        $service = new SystemService($connection);
        $this->assertSame(1000, $service->getTotalMemory());
        $this->assertSame(250, $service->getUsedMemory());
        $this->assertSame(750, $service->getAvailableMemory());
        $this->assertSame(25.0, $service->getMemoryUsagePercent());
        $this->assertSame(25.0, $service->getSwapUsagePercent());
        $this->assertSame(25.0, $service->getDiskUsagePercent());
        $this->assertSame(12.35, $service->getCpuPercent());
        $this->assertSame(1.1, $service->getLoadAverage1());
        $this->assertSame([['path' => '/']], $service->getDiskDetails());
    }
}
