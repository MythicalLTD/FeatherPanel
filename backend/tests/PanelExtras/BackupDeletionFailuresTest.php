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

namespace Tests\PanelExtras;

require_once __DIR__ . '/PanelFixture.php';

use App\Chat\Backup;
use App\Chat\Database;
use App\Helpers\UUIDUtils;
use PHPUnit\Framework\TestCase;
use App\Services\Backup\BackupDeletionFailures;
use App\Controllers\Admin\BackupDeletionFailuresController;

/**
 * Failed backup deletions are recorded, listed and retried in batch.
 */
final class BackupDeletionFailuresTest extends TestCase
{
    use PanelFixture;

    private const MIGRATION = '2026-12-11.23.40-server-backup-delete-failures.sql';

    /** @var list<int> */
    private array $backupIds = [];

    protected function setUp(): void
    {
        $this->bootPanel([self::MIGRATION]);
        $this->makeUser('owner');
        $this->makeRole('root', ['admin.root']);
        $this->makeUser('admin', $this->roleIds[0]);
    }

    protected function tearDown(): void
    {
        foreach ($this->backupIds as $id) {
            Database::getPdoConnection()->prepare('DELETE FROM featherpanel_server_backups WHERE id = :id')->execute(['id' => $id]);
        }
        $this->cleanupPanel();
    }

    public function testMigrationCanRunAgainAndDefaultsLeaveBackupsUntouched(): void
    {
        Database::getPdoConnection()->exec((string) file_get_contents(__DIR__ . '/../../storage/migrations/' . self::MIGRATION));
        $server = $this->makeServer('a', 'owner');
        $id = $this->makeBackup($server, 'plain');
        $row = Backup::getBackupById($id);
        $this->assertNull($row['delete_failed_at']);
        $this->assertNull($row['delete_error']);
        $this->assertSame(0, (int) $row['delete_attempts']);
        $this->assertSame(0, $this->listed()['total']);
    }

    public function testRecordListRetryAndDismiss(): void
    {
        $nodeA = $this->makeNode('nodeA');
        $nodeB = $this->makeNode('nodeB');
        $serverA = $this->makeServer('a', 'owner', $nodeA);
        $serverB = $this->makeServer('b', 'owner', $nodeB);
        $one = $this->makeBackup($serverA, 'one');
        $two = $this->makeBackup($serverA, 'two');
        $three = $this->makeBackup($serverB, 'three');

        BackupDeletionFailures::record($one, 'Wings returned 500: disk busy');
        BackupDeletionFailures::record($one, 'Wings returned 500: disk busy again');
        BackupDeletionFailures::record($two, 'connection refused');
        BackupDeletionFailures::record($three, str_repeat('x', 5000));

        $list = $this->listed();
        $this->assertSame(3, $list['total']);
        $byName = array_column($list['items'], null, 'name');
        $this->assertSame(2, $byName['one']['attempts']);
        $this->assertSame('Wings returned 500: disk busy again', $byName['one']['error']);
        $this->assertSame($nodeA, $byName['one']['node']['id']);
        $this->assertSame((int) $serverA['id'], $byName['one']['server']['id']);
        $this->assertNotNull($byName['one']['last_tried_at']);
        $this->assertSame(BackupDeletionFailures::MAX_ERROR_LENGTH, mb_strlen((string) $byName['three']['error']));

        // Node scoped admins only see their nodes.
        $this->assertSame(['three'], array_column(BackupDeletionFailures::list([$nodeB])['items'], 'name'));
        $this->assertSame(0, BackupDeletionFailures::list([])['total']);

        // Search.
        $this->assertSame(['two'], array_column(BackupDeletionFailures::list(null, 1, 25, 'two')['items'], 'name'));

        // Failing retry keeps the row and counts the attempt.
        $outcome = BackupDeletionFailures::retry(Backup::getBackupById($two), static function (): void {
            throw new \RuntimeException('still down');
        });
        $this->assertFalse($outcome['success']);
        $this->assertSame(2, (int) Backup::getBackupById($two)['delete_attempts']);
        $this->assertSame('still down', Backup::getBackupById($two)['delete_error']);

        // Batch retry: "one" deletes, "two" keeps failing, "three" is outside the node scope.
        $seen = [];
        $result = BackupDeletionFailures::retryAll([$nodeA], static function (array $backup) use (&$seen): void {
            $seen[] = $backup['name'];
            if ($backup['name'] === 'two') {
                throw new \RuntimeException('Wings returned 502');
            }
        });
        $this->assertSame(['one', 'two'], $seen);
        $this->assertSame(2, $result['attempted']);
        $this->assertSame(1, $result['succeeded']);
        $this->assertSame(1, $result['failed']);
        $this->assertSame(1, $result['remaining']);
        $this->assertNull(Backup::getBackupById($one), 'deleted backups are soft deleted');
        $this->assertSame(3, (int) Backup::getBackupById($two)['delete_attempts']);
        $this->assertNotNull(Backup::getBackupById($three));

        // Locked backups are not retried.
        Database::getPdoConnection()->prepare('UPDATE featherpanel_server_backups SET is_locked = 1 WHERE id = :id')->execute(['id' => $three]);
        $locked = BackupDeletionFailures::retry(Backup::getBackupById($three), static function (): void {
        });
        $this->assertFalse($locked['success']);
        $this->assertNotNull(Backup::getBackupById($three));

        // Dismiss keeps the backup and drops the marker.
        $this->assertTrue(BackupDeletionFailures::clear($two));
        $this->assertNotNull(Backup::getBackupById($two));
        $this->assertSame(['three'], array_column($this->listed()['items'], 'name'));
    }

    public function testRealNodeCallFailureIsRecordedThroughTheController(): void
    {
        // Port 1 on localhost refuses connections, like an offline node.
        $node = $this->makeNode('nodeDown', '127.0.0.1', 1);
        $server = $this->makeServer('down', 'owner', $node);
        $id = $this->makeBackup($server, 'offline');
        BackupDeletionFailures::record($id, 'first try');

        $controller = new BackupDeletionFailuresController();
        [$status, $body] = $this->call($controller->index($this->req('admin')));
        $this->assertSame(200, $status);
        $this->assertContains('offline', array_column($body['data']['failed_deletions'], 'name'));

        [$status, $body] = $this->call($controller->retryAll($this->req('admin')));
        $this->assertSame(200, $status, json_encode($body));
        $this->assertGreaterThanOrEqual(1, $body['data']['failed']);
        $row = Backup::getBackupById($id);
        $this->assertSame(2, (int) $row['delete_attempts']);
        $this->assertNotSame('first try', $row['delete_error']);

        [$status] = $this->call($controller->dismiss($this->req('admin'), (string) $row['uuid']));
        $this->assertSame(200, $status);
        $this->assertSame(404, $this->call($controller->retry($this->req('admin'), (string) $row['uuid']))[0]);
    }

    private function makeBackup(array $server, string $name): int
    {
        $pdo = Database::getPdoConnection();
        $pdo->prepare('INSERT INTO featherpanel_server_backups (server_id, uuid, name, ignored_files, disk, is_successful) VALUES (:s, :u, :n, :i, :d, 1)')
            ->execute(['s' => $server['id'], 'u' => UUIDUtils::generateV4(), 'n' => $name, 'i' => '[]', 'd' => 'wings']);
        $id = (int) $pdo->lastInsertId();
        $this->backupIds[] = $id;

        return $id;
    }

    /**
     * Failed deletions of this test only (other rows may exist in a shared database).
     *
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    private function listed(): array
    {
        $items = array_values(array_filter(
            BackupDeletionFailures::list(null, 1, 100)['items'],
            fn (array $item): bool => in_array((int) ($item['server']['id'] ?? 0), $this->serverIds, true)
        ));

        return ['items' => $items, 'total' => count($items)];
    }
}
