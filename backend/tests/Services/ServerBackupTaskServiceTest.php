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

use App\Services\Wings\Wings;
use PHPUnit\Framework\TestCase;
use App\Services\Backup\BackupQuota;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Services\Backup\ServerBackupTaskService;
use App\Services\Server\LifecycleHookExecutorService;

/**
 * Database/network free tests for the shared schedule + lifecycle-hook backup task.
 */
class ServerBackupTaskServiceTest extends TestCase
{
    public function testFilesBackupIsCreatedAndLocked(): void
    {
        $svc = new FakeBackupTaskService();
        $result = $svc->run($this->wings(), $this->server(['backup_limit' => 3]), '{"type":"files","ignored_files":"*.log"}', ['context' => 'lifecycle', 'name_prefix' => 'Lifecycle hook']);

        $this->assertSame('files', $result['type']);
        $this->assertSame(ServerBackupTaskService::STATUS_CREATED, $result['status']);
        $this->assertSame('uuid-b', $result['backup_uuid']);
        $this->assertCount(1, $svc->started);
        $this->assertSame('["*.log"]', $svc->started[0]['ignored']);
        $this->assertStringStartsWith('Lifecycle hook backup at ', $svc->started[0]['name']);
        $this->assertSame('lifecycle_backup_started', $svc->activities[0]['event']);
        $this->assertTrue(json_decode($svc->activities[0]['metadata'], true)['lifecycle_triggered']);
    }

    public function testScheduleContextKeepsLegacyActivityNames(): void
    {
        $svc = new FakeBackupTaskService();
        $svc->runFilesBackup($this->wings(), $this->server(['backup_limit' => 3]), '[]', ['context' => 'schedule', 'name_prefix' => 'Scheduled']);

        $this->assertSame('schedule_backup_started', $svc->activities[0]['event']);
        $this->assertStringStartsWith('Scheduled backup at ', $svc->started[0]['name']);
        $this->assertTrue(json_decode($svc->activities[0]['metadata'], true)['schedule_triggered']);
    }

    public function testBackupsDisabledIsSkipped(): void
    {
        $svc = new FakeBackupTaskService();
        $result = $svc->run($this->wings(), $this->server(['backup_limit' => 0]), '', ['context' => 'lifecycle']);

        $this->assertSame(ServerBackupTaskService::STATUS_SKIPPED, $result['status']);
        $this->assertSame(ServerBackupTaskService::SKIP_DISABLED, $result['reason']);
        $this->assertSame([], $svc->started);
        $this->assertSame('lifecycle_backup_skipped_disabled', $svc->activities[0]['event']);
    }

    public function testLimitReachedIsSkippedWhenNotFifo(): void
    {
        $svc = new FakeBackupTaskService();
        $svc->count = 3;
        $result = $svc->run($this->wings(), $this->server(['backup_limit' => 3]), '', ['context' => 'lifecycle']);

        $this->assertSame(ServerBackupTaskService::SKIP_LIMIT, $result['reason']);
        $this->assertSame([], $svc->started);
        $this->assertSame(0, $svc->evictions);
    }

    public function testFifoRollingEvictsOldestThenCreates(): void
    {
        $svc = new FakeBackupTaskService();
        $svc->count = 3;
        $svc->fifo = true;
        $result = $svc->run($this->wings(), $this->server(['backup_limit' => 3]), '', ['context' => 'lifecycle']);

        $this->assertSame(1, $svc->evictions);
        $this->assertSame(ServerBackupTaskService::STATUS_CREATED, $result['status']);
        $this->assertCount(1, $svc->started);
    }

    public function testFifoEvictionFailureIsSkipped(): void
    {
        $svc = new FakeBackupTaskService();
        $svc->count = 3;
        $svc->fifo = true;
        $svc->evictError = ['message' => 'all locked', 'code' => 'NO_UNLOCKED', 'status' => 409];
        $result = $svc->run($this->wings(), $this->server(['backup_limit' => 3]), '', ['context' => 'lifecycle']);

        $this->assertSame(ServerBackupTaskService::SKIP_FIFO, $result['reason']);
        $this->assertSame([], $svc->started);
    }

    public function testFullBackupGoesThroughFullBackupService(): void
    {
        $svc = new FakeBackupTaskService();
        $result = $svc->run($this->wings(), $this->server(['backup_limit' => 2]), '{"type":"full","include_metadata":true}', ['context' => 'lifecycle', 'name_prefix' => 'Lifecycle hook']);

        $this->assertSame('full', $result['type']);
        $this->assertSame('uuid-full', $result['backup_uuid']);
        $this->assertCount(1, $svc->fullRuns);
        $this->assertSame('full', $svc->fullRuns[0]['type']);
        $this->assertTrue($svc->fullRuns[0]['include_metadata']);
        $this->assertSame([], $svc->started);
    }

    public function testDatabaseBackupFailureThrows(): void
    {
        $svc = new FakeBackupTaskService();
        $svc->dump = ['backed_up' => [], 'errors' => ['db1: access denied']];

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Some database backups failed: db1: access denied');
        $svc->run($this->wings(), $this->server(), '{"type":"database","databases":"all"}', ['context' => 'lifecycle']);
    }

    public function testDatabaseBackupWithNothingToDumpIsSkipped(): void
    {
        $svc = new FakeBackupTaskService();
        $svc->dump = ['backed_up' => [], 'errors' => []];
        $result = $svc->run($this->wings(), $this->server(), '{"type":"database","databases":"all"}', ['context' => 'lifecycle']);

        $this->assertSame(ServerBackupTaskService::SKIP_NO_DATABASES, $result['reason']);
    }

    public function testInvalidPayloadIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new FakeBackupTaskService())->run($this->wings(), $this->server(), '{"type":"bogus"}', ['context' => 'lifecycle']);
    }

    #[DataProvider('hookTypes')]
    public function testBackupStepsAreAllowedOnEveryHookType(string $hookType): void
    {
        $this->assertTrue(LifecycleHookExecutorService::isTaskTypeAllowedForHookType('backup', $hookType));
    }

    public static function hookTypes(): array
    {
        return array_map(fn ($t) => [$t], ['pre_start', 'pre_stop', 'post_start', 'post_stop', 'server_crash']);
    }

    private function wings(): Wings
    {
        return $this->createMock(Wings::class);
    }

    private function server(array $override = []): array
    {
        return array_merge(['id' => 7, 'node_id' => 2, 'uuid' => 'srv-uuid', 'name' => 'srv', 'backup_limit' => 5], $override);
    }
}

class FakeBackupTaskService extends ServerBackupTaskService
{
    public int $count = 0;
    public bool $fifo = false;
    public int $evictions = 0;
    public ?array $evictError = null;
    /** @var list<array{ignored: string, name: string}> */
    public array $started = [];
    /** @var list<array<string, mixed>> */
    public array $fullRuns = [];
    /** @var list<array<string, mixed>> */
    public array $activities = [];
    public array $dump = ['backed_up' => [['database_name' => 'db1']], 'errors' => []];

    protected function countBackups(int $serverId): int
    {
        return $this->count;
    }

    protected function countsTowardLimit(?int $destinationId): bool
    {
        return BackupQuota::counts($destinationId, false);
    }

    protected function isFifoRolling(array $server): bool
    {
        return $this->fifo;
    }

    protected function evictOldestBackup(Wings $wings, array $server, ?int $destinationId = null): ?array
    {
        ++$this->evictions;

        return $this->evictError;
    }

    protected function resolveDestination(?int $destinationId, array $server): ?int
    {
        return $destinationId;
    }

    protected function startWingsBackup(Wings $wings, array $server, string $ignoredFiles, string $name, ?int $destinationId = null): array
    {
        $this->started[] = ['ignored' => $ignoredFiles, 'name' => $name];

        return ['id' => 11, 'uuid' => 'uuid-b', 'name' => $name, 'adapter' => 'wings'];
    }

    protected function startFullBackup(Wings $wings, array $server, array $parsed, string $name, ?int $destinationId = null): array
    {
        $this->fullRuns[] = $parsed;

        return [
            'wings_backup' => ['id' => 12, 'uuid' => 'uuid-full', 'name' => $name, 'adapter' => 'wings'],
            'backed_up' => [],
            'dump_errors' => [],
            'metadata_included' => !empty($parsed['include_metadata']),
            'metadata_path' => null,
            'metadata_size_bytes' => null,
        ];
    }

    protected function dumpDatabases(Wings $wings, array $server, array $parsed): array
    {
        return $this->dump;
    }

    protected function createActivity(array $data): void
    {
        $this->activities[] = $data;
    }
}
