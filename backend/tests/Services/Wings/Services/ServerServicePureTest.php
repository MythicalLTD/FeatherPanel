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
use App\Services\Wings\Services\ServerService;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Services\Wings\Exceptions\WingsRequestException;

/**
 * ServerService pure normalizers + mocked path/payload builders (no Wings HTTP).
 */
class ServerServicePureTest extends TestCase
{
    public function testNormalizeCalagopusTrashEntryMapsFields(): void
    {
        $mapped = ServerService::normalizeCalagopusTrashEntry([
            'uuid' => 'u-1',
            'name' => '',
            'path' => 'saves\\world',
            'directory' => true,
            'size' => 99,
            'deleted' => '2026-01-01T00:00:00Z',
            'restorations' => [['id' => 'r1'], 'skip-me'],
        ]);

        $this->assertSame('u-1', $mapped['id']);
        $this->assertSame('/saves', $mapped['original_root']);
        $this->assertSame('world', $mapped['original_name']);
        $this->assertSame('2026-01-01T00:00:00Z', $mapped['deleted_at']);
        $this->assertSame(99, $mapped['size']);
        $this->assertTrue($mapped['is_directory']);
        $this->assertSame([['id' => 'r1']], $mapped['restorations']);
    }

    public function testNormalizeCalagopusTrashListSumsSizesAndTotals(): void
    {
        $result = ServerService::normalizeCalagopusTrashList([
            'total' => 7,
            'entries' => [
                ['uuid' => 'a', 'name' => 'a.txt', 'path' => 'a.txt', 'size' => 10, 'file' => true],
                'bad',
                ['uuid' => 'b', 'name' => 'b.txt', 'path' => '/dir/b.txt', 'size' => 5, 'is_directory' => false],
            ],
        ]);

        $this->assertSame(15, $result['total_size']);
        $this->assertSame(7, $result['total']);
        $this->assertCount(2, $result['entries']);
        $this->assertSame('/', $result['entries'][0]['original_root']);
        $this->assertSame('/dir', $result['entries'][1]['original_root']);
    }

    public function testPowerActionsPostExpectedPayloads(): void
    {
        $connection = $this->createMock(WingsConnection::class);
        $connection->expects($this->exactly(4))
            ->method('post')
            ->willReturnCallback(function (string $path, array $body) {
                $this->assertSame('/api/servers/srv/power', $path);
                static $actions = ['start', 'stop', 'restart', 'kill'];
                static $i = 0;
                $this->assertSame($actions[$i], $body['action']);
                $this->assertSame($body['action'] === 'kill' ? 60 : 30, $body['wait_seconds']);
                ++$i;

                return [];
            });

        $service = new ServerService($connection);
        $this->assertTrue($service->startServer('srv')->isSuccessful());
        $this->assertTrue($service->stopServer('srv')->isSuccessful());
        $this->assertTrue($service->restartServer('srv')->isSuccessful());
        $this->assertTrue($service->killServer('srv')->isSuccessful());
    }

    public function testDeleteServerKeepBackupsQuery(): void
    {
        $connection = $this->createMock(WingsConnection::class);
        $connection->expects($this->exactly(2))
            ->method('delete')
            ->willReturnCallback(function (string $path) {
                static $i = 0;
                $expected = $i === 0 ? '/api/servers/srv' : '/api/servers/srv?keep_backups=1';
                ++$i;
                $this->assertSame($expected, $path);

                return [];
            });

        $service = new ServerService($connection);
        $this->assertTrue($service->deleteServer('srv')->isSuccessful());
        $this->assertTrue($service->deleteServer('srv', true)->isSuccessful());
    }

    public function testSendCommandsAndLogsPaths(): void
    {
        $connection = $this->createMock(WingsConnection::class);
        $connection->expects($this->once())
            ->method('post')
            ->with('/api/servers/srv/commands', ['commands' => ['say hi']])
            ->willReturn([]);
        $connection->expects($this->once())
            ->method('get')
            ->with('/api/servers/srv/logs?size=50')
            ->willReturn(['data' => 'log']);

        $service = new ServerService($connection);
        $cmd = $service->sendCommand('srv', 'say hi');
        $this->assertTrue($cmd->isSuccessful());
        $this->assertSame(204, $cmd->getStatusCode());
        $this->assertSame(['data' => 'log'], $service->getServerLogs('srv', 50)->getData());
    }

    public function testCompressFilesValidatesEmptyAndMapsFormats(): void
    {
        $empty = new ServerService($this->createMock(WingsConnection::class));
        $this->assertSame(422, $empty->compressFiles('srv', '/', [])->getStatusCode());
        $this->assertSame(422, $empty->compressFiles('srv', '/', ['  '])->getStatusCode());

        $fw = $this->createMock(WingsConnection::class);
        $fw->method('isWingsRs')->willReturn(false);
        $fw->expects($this->once())
            ->method('post')
            ->with(
                '/api/servers/srv/files/compress',
                $this->callback(static function (array $data): bool {
                    return $data['root'] === '/'
                        && $data['files'] === ['a.txt']
                        && $data['name'] === 'pack'
                        && $data['extension'] === 'tar.gz'
                        && $data['foreground'] === false
                        && $data['ignored_files'] === ['*.log'];
                }),
                [],
                3,
                120
            )
            ->willReturn(['name' => 'pack.tar.gz']);

        $response = (new ServerService($fw))->compressFiles('srv', '/', ['a.txt'], 'pack', 'tar_gz', 120, false, ['*.log']);
        $this->assertSame(202, $response->getStatusCode());

        $rs = $this->createMock(WingsConnection::class);
        $rs->method('isWingsRs')->willReturn(true);
        $rs->expects($this->once())
            ->method('post')
            ->with(
                '/api/servers/srv/files/compress',
                $this->callback(static function (array $data): bool {
                    return ($data['format'] ?? null) === 'seven_zip' && !isset($data['extension']);
                }),
                [],
                3,
                60 * 15
            )
            ->willReturn([]);

        $this->assertTrue((new ServerService($rs))->compressFiles('srv', '/', ['a.txt'], '', '7z')->isSuccessful());
    }

    public function testDeAuthUserFromServersSkipsEmptyAndSoftSucceedsMissingEndpoint(): void
    {
        $noop = new ServerService($this->createMock(WingsConnection::class));
        $skipped = $noop->deAuthUserFromServers('user', ['', '']);
        $this->assertTrue($skipped->isSuccessful());
        $this->assertSame(['skipped' => true, 'reason' => 'no servers'], $skipped->getData());
        $this->assertSame(['skipped' => true, 'reason' => 'no servers'], $noop->deAuthUserFromServers('user', [])->getData());

        $missing = $this->createMock(WingsConnection::class);
        $missing->method('post')->willThrowException(new WingsRequestException('not implemented', 404));
        $soft = (new ServerService($missing))->deAuthUser('user', 'srv');
        $this->assertTrue($soft->isSuccessful());
        $this->assertTrue($soft->getData()['skipped'] ?? false);

        $auth = $this->createMock(WingsConnection::class);
        $auth->method('post')->willThrowException(new WingsRequestException('forbidden', 403));
        $hard = (new ServerService($auth))->deAuthUserFromServers('user', ['srv']);
        $this->assertFalse($hard->isSuccessful());
        $this->assertSame(403, $hard->getStatusCode());
    }

    public function testGetFileFingerprintsUsesRepeatedFilesQuery(): void
    {
        $connection = $this->createMock(WingsConnection::class);
        $connection->expects($this->once())
            ->method('get')
            ->with($this->callback(static function (string $endpoint): bool {
                return str_starts_with($endpoint, '/api/servers/srv/files/fingerprints?')
                    && str_contains($endpoint, 'algorithm=sha256')
                    && str_contains($endpoint, 'root=%2F')
                    && str_contains($endpoint, 'files=a.txt')
                    && str_contains($endpoint, 'files=b.txt')
                    && !str_contains($endpoint, 'files%5B0%5D');
            }))
            ->willReturn(['fingerprints' => []]);

        $this->assertTrue(
            (new ServerService($connection))->getFileFingerprints('srv', ['a.txt', 'b.txt'])->isSuccessful()
        );
    }

    public function testCopyFilesBuildsQueryAndOptionalBodyFields(): void
    {
        $connection = $this->createMock(WingsConnection::class);
        $connection->expects($this->once())
            ->method('post')
            ->with(
                '/api/servers/srv/files/copy?file=src%2Fa.txt',
                ['location' => '/dest', 'name' => 'renamed.txt', 'overwrite' => true]
            )
            ->willReturn([]);

        $response = (new ServerService($connection))->copyFiles('srv', 'src/a.txt', '/dest', 'renamed.txt', true);
        $this->assertTrue($response->isSuccessful());
        $this->assertSame(204, $response->getStatusCode());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function daemonFilePathCases(): iterable
    {
        yield 'relative' => ['plugins/x.yml', '/plugins/x.yml'];
        yield 'absolute' => ['/plugins/x.yml', '/plugins/x.yml'];
        yield 'backslash' => ['plugins\\x.yml', '/plugins/x.yml'];
        yield 'collapse' => ['//plugins///x.yml', '/plugins/x.yml'];
        yield 'root' => ['/', '/'];
        yield 'blank' => ['', '/'];
    }

    #[DataProvider('daemonFilePathCases')]
    public function testNormalizeDaemonFilePathViaGetFileContents(string $input, string $normalized): void
    {
        $connection = $this->createMock(WingsConnection::class);
        $connection->expects($this->once())
            ->method('get')
            ->with('/api/servers/srv/files/contents?file=' . urlencode($normalized) . '&download=false')
            ->willReturn(['ok' => true]);

        $this->assertTrue((new ServerService($connection))->getFileContents('srv', $input)->isSuccessful());
    }

    public function testCreateProxyFallsBackWhenCreatePathMissing(): void
    {
        $connection = $this->createMock(WingsConnection::class);
        $connection->expects($this->exactly(2))
            ->method('post')
            ->willReturnCallback(function (string $path, array $data) {
                static $i = 0;
                ++$i;
                if ($i === 1) {
                    $this->assertSame('/api/servers/srv/proxy/create', $path);
                    throw new WingsRequestException('missing', 404);
                }
                $this->assertSame('/api/servers/srv/proxy', $path);
                $this->assertSame(['domain' => 'ex.com'], $data);

                return ['accepted' => true];
            });

        $response = (new ServerService($connection))->createProxy('srv', ['domain' => 'ex.com']);
        $this->assertTrue($response->isSuccessful());
        $this->assertSame(202, $response->getStatusCode());
    }
}
