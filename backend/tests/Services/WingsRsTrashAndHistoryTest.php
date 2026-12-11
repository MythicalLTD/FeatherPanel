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
use App\Services\Wings\WingsConnection;
use App\Services\Wings\Services\ServerService;
use App\Services\Wings\Exceptions\WingsRequestException;
use App\Controllers\User\Server\Files\ServerFilesController;

/**
 * Calagopus wings-rs trash, file history and file operation calls go to the right daemon routes.
 */
class WingsRsTrashAndHistoryTest extends TestCase
{
    private const ENTRY = '123e4567-e89b-42d3-a456-426614174000';

    public function testListTrashMapsCalagopusEntries(): void
    {
        $connection = $this->connection(true);
        $connection->expects($this->once())->method('get')
            ->with($this->stringStartsWith('/api/servers/srv/files/trash?per_page='))
            ->willReturn([
                'total' => 2,
                'entries' => [
                    ['uuid' => self::ENTRY, 'name' => 'world', 'path' => 'saves/world', 'directory' => true, 'file' => false, 'size' => 2048, 'deleted' => '2026-12-11T10:00:00Z'],
                    ['uuid' => 'b23e4567-e89b-42d3-a456-426614174000', 'name' => 'server.properties', 'path' => 'server.properties', 'directory' => false, 'file' => true, 'size' => 100, 'deleted' => '2026-12-11T11:00:00Z'],
                ],
            ]);

        $response = (new ServerService($connection))->listTrash('srv');
        $data = $response->getData();

        $this->assertTrue($response->isSuccessful());
        $this->assertSame(2148, $data['total_size']);
        $this->assertSame(2, $data['total']);
        $this->assertSame([
            'id' => self::ENTRY,
            'original_root' => '/saves',
            'original_name' => 'world',
            'deleted_at' => '2026-12-11T10:00:00Z',
            'size' => 2048,
            'is_directory' => true,
        ], $data['entries'][0]);
        $this->assertSame('/', $data['entries'][1]['original_root']);
    }

    public function testFeatherWingsTrashListingIsUnchanged(): void
    {
        $connection = $this->connection(false);
        $connection->expects($this->once())->method('get')
            ->with('/api/servers/srv/files/trash?max_size_bytes=10&retention_days=3')
            ->willReturn(['entries' => [], 'total_size' => 0]);

        $this->assertTrue((new ServerService($connection))->listTrash('srv', 10, 3)->isSuccessful());
    }

    public function testRestoreAndPurgeUseCalagopusPayloads(): void
    {
        $connection = $this->connection(true);
        $connection->expects($this->exactly(2))->method('post')
            ->willReturnCallback(function (string $path, array $body): array {
                if ($path === '/api/servers/srv/files/trash/restore') {
                    $this->assertSame(['entries' => [['uuid' => self::ENTRY]], 'overwrite' => true], $body);

                    return ['restored' => [], 'conflicts' => []];
                }
                $this->assertSame('/api/servers/srv/files/trash/purge', $path);
                $this->assertSame(['entries' => [self::ENTRY]], $body);

                return ['deleted' => 1];
            });

        $service = new ServerService($connection);
        $this->assertTrue($service->restoreTrash('srv', [self::ENTRY], true)->isSuccessful());
        $this->assertSame(['deleted' => 1], $service->deleteTrashEntries('srv', [self::ENTRY])->getData());
    }

    public function testDeleteMovesToCalagopusTrash(): void
    {
        $connection = $this->connection(true);
        $connection->expects($this->once())->method('post')
            ->with('/api/servers/srv/files/trash', ['root' => '/', 'files' => ['a.txt']])
            ->willReturn(['entries' => [], 'skipped' => []]);

        $response = (new ServerService($connection))->deleteFiles('srv', '/', ['a.txt'], ['use_trash' => true, 'permanent' => false]);
        $this->assertTrue($response->isSuccessful());
    }

    public function testDeleteFallsBackWhenDaemonTrashIsOff(): void
    {
        $connection = $this->connection(true);
        $calls = [];
        $connection->method('post')->willReturnCallback(function (string $path, array $body) use (&$calls): array {
            $calls[] = [$path, $body];
            if ($path === '/api/servers/srv/files/trash') {
                throw new WingsRequestException('trash is disabled for this server', 417);
            }

            return [];
        });

        $response = (new ServerService($connection))->deleteFiles('srv', '/', ['a.txt'], ['use_trash' => true, 'permanent' => false, 'trash' => ['max_size_bytes' => 1]]);

        $this->assertTrue($response->isSuccessful());
        $this->assertSame(['/api/servers/srv/files/delete', ['root' => '/', 'files' => ['a.txt']]], $calls[1]);
    }

    public function testPermanentDeleteSkipsTrash(): void
    {
        $connection = $this->connection(true);
        $connection->expects($this->once())->method('post')
            ->with('/api/servers/srv/files/delete', ['root' => '/', 'files' => ['a.txt'], 'permanent' => true])
            ->willReturn([]);

        $this->assertTrue((new ServerService($connection))->deleteFiles('srv', '/', ['a.txt'], ['permanent' => true])->isSuccessful());
    }

    public function testEntryRestoreAndReturn(): void
    {
        $connection = $this->connection(true);
        $connection->expects($this->exactly(2))->method('post')
            ->willReturnCallback(function (string $path, array $body): array {
                if (str_ends_with($path, '/restore')) {
                    $this->assertSame('/api/servers/srv/files/trash/' . self::ENTRY . '/restore', $path);
                    $this->assertSame(['files' => [['from' => 'region/r.0.0.mca'], ['from' => 'level.dat', 'to' => '/backup/level.dat']], 'overwrite' => false], $body);

                    return ['restored' => [['from' => 'region/r.0.0.mca', 'to' => '/saves/world/region/r.0.0.mca', 'restoration' => null]], 'conflicts' => []];
                }
                $this->assertSame('/api/servers/srv/files/trash/' . self::ENTRY . '/return', $path);
                $this->assertSame(['restorations' => ['r1']], $body);

                return ['returned' => ['r1'], 'unavailable' => []];
            });

        $service = new ServerService($connection);
        $this->assertTrue($service->restoreTrashEntryFiles('srv', self::ENTRY, [['from' => 'region/r.0.0.mca'], ['from' => 'level.dat', 'to' => '/backup/level.dat']])->isSuccessful());
        $this->assertSame(['r1'], $service->returnTrashRestorations('srv', self::ENTRY, ['r1'])->getData()['returned']);
    }

    public function testGetTrashEntryNormalizes(): void
    {
        $connection = $this->connection(true);
        $connection->method('get')->willReturn(['entry' => ['uuid' => self::ENTRY, 'name' => 'w', 'path' => 'w', 'directory' => true, 'size' => 1, 'deleted' => 'x']]);

        $data = (new ServerService($connection))->getTrashEntry('srv', self::ENTRY)->getData();
        $this->assertSame(self::ENTRY, $data['entry']['id']);
        $this->assertTrue($data['entry']['is_directory']);
    }

    public function testRevisionCallsAndOperationCancel(): void
    {
        $connection = $this->connection(true);
        $connection->method('get')->with('/api/servers/srv/files/revisions?file=%2Fconfig.yml')->willReturn(['revisions' => [['id' => 2]]]);
        $connection->method('getRaw')->with('/api/servers/srv/files/revisions/2?file=%2Fconfig.yml')->willReturn("motd: hi\n");
        $connection->expects($this->once())->method('delete')->with('/api/servers/srv/files/operations/op-1')->willReturn([]);

        $service = new ServerService($connection);
        $this->assertSame([['id' => 2]], $service->getFileRevisions('srv', 'config.yml')->getData()['revisions']);
        $this->assertSame("motd: hi\n", $service->getFileRevisionContents('srv', 2, 'config.yml')->getRawBody());
        $this->assertTrue($service->cancelFileOperation('srv', 'op-1')->isSuccessful());
    }

    public function testInstallAbortHitsDaemon(): void
    {
        $connection = $this->connection(true);
        $connection->expects($this->once())->method('post')->with('/api/servers/srv/install/abort')->willReturn([]);

        $this->assertSame(202, (new ServerService($connection))->abortInstall('srv')->getStatusCode());
    }

    public function testRevisionMappingResolvesUsersOnceAndSortsNewestFirst(): void
    {
        $lookups = 0;
        $mapped = ServerFilesController::mapFileRevisions([
            ['id' => 1, 'user' => 'u-1', 'size' => 10, 'created' => '2026-12-10T10:00:00Z'],
            'junk',
            ['id' => 3, 'user' => 'u-1', 'size' => 12, 'is_snapshot' => true, 'created' => '2026-12-11T10:00:00Z'],
            ['id' => 2, 'user' => null, 'size' => 11, 'created' => '2026-12-10T12:00:00Z'],
        ], function (string $uuid) use (&$lookups): ?array {
            ++$lookups;

            return ['username' => 'cassian', 'avatar' => null];
        });

        $this->assertSame([3, 2, 1], array_column($mapped, 'id'));
        $this->assertSame(1, $lookups);
        $this->assertSame('cassian', $mapped[0]['user']['username']);
        $this->assertTrue($mapped[0]['is_snapshot']);
        $this->assertNull($mapped[1]['user']);
    }

    public function testUuidCheck(): void
    {
        $this->assertTrue(ServerFilesController::isUuidString(self::ENTRY));
        $this->assertFalse(ServerFilesController::isUuidString('../etc/passwd'));
        $this->assertFalse(ServerFilesController::isUuidString('123'));
    }

    private function connection(bool $wingsRs): WingsConnection
    {
        $connection = $this->createMock(WingsConnection::class);
        $connection->method('isWingsRs')->willReturn($wingsRs);

        return $connection;
    }
}
