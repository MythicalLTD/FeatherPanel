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
use App\Services\Backup\ServerBackupTaskService;
use App\Services\Server\LifecycleHookExecutorService;

/**
 * The lifecycle-hook `backup` step delegates to the shared backup task service.
 */
class LifecycleHookBackupStepTest extends TestCase
{
    public function testBackupStepPassesPayloadAndContextToSharedService(): void
    {
        $service = $this->createMock(ServerBackupTaskService::class);
        $service->expects($this->once())
            ->method('run')
            ->with(
                $this->isInstanceOf(Wings::class),
                $this->callback(fn ($s) => $s['uuid'] === 'uuid-1'),
                '{"type":"files","ignored_files":"*.log"}',
                ['context' => 'lifecycle', 'name_prefix' => 'Lifecycle hook']
            )
            ->willReturn([
                'type' => 'files', 'status' => 'created', 'reason' => null,
                'backup_uuid' => 'b-1', 'backup_id' => 5, 'name' => 'n', 'details' => [],
            ]);

        $meta = $this->executor($service)->runBackup(['type' => 'files', 'ignored_files' => '*.log']);

        $this->assertSame('b-1', $meta['backup_uuid']);
        $this->assertSame(5, $meta['backup_id']);
        $this->assertArrayNotHasKey('skipped', $meta);
    }

    public function testSkippedBackupIsReportedAsSkippedStepNotFailure(): void
    {
        $service = $this->createMock(ServerBackupTaskService::class);
        $service->method('run')->willReturn([
            'type' => 'files', 'status' => 'skipped', 'reason' => 'backup_limit_reached',
            'backup_uuid' => null, 'backup_id' => null, 'name' => null, 'details' => [],
        ]);

        $executor = $this->executor($service);
        $meta = $executor->runBackup([]);

        $this->assertTrue($meta['skipped']);
        $this->assertSame('backup_limit_reached', $meta['reason']);
        $this->assertStringContainsString('backup_limit_reached', $executor->infoLog[0]);
    }

    public function testDaemonFailuresPropagateAsStepFailures(): void
    {
        $service = $this->createMock(ServerBackupTaskService::class);
        $service->method('run')->willThrowException(new RuntimeException('Failed to initiate Wings backup: busy'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Failed to initiate Wings backup');
        $this->executor($service)->runBackup([]);
    }

    public function testBackupIsDispatchedByTaskType(): void
    {
        $service = $this->createMock(ServerBackupTaskService::class);
        $service->expects($this->once())->method('run')->willReturn([
            'type' => 'files', 'status' => 'created', 'reason' => null,
            'backup_uuid' => 'b', 'backup_id' => 1, 'name' => 'n', 'details' => [],
        ]);

        $meta = $this->executor($service)->dispatch('backup', ['type' => 'files']);
        $this->assertSame('b', $meta['backup_uuid']);
    }

    private function executor(ServerBackupTaskService $service): TestableBackupStepExecutor
    {
        return new TestableBackupStepExecutor($service, $this->createMock(Wings::class));
    }
}

class TestableBackupStepExecutor extends LifecycleHookExecutorService
{
    /** @var list<string> */
    public array $infoLog = [];

    public function __construct(private ServerBackupTaskService $service, private Wings $wings)
    {
        parent::__construct();
    }

    public function runBackup(array $payload): array
    {
        return $this->executeBackup($payload, ['uuid' => 'uuid-1', 'id' => 1, 'node_id' => 1], ['fqdn' => 'x']);
    }

    public function dispatch(string $type, array $payload): array
    {
        return $this->dispatchTaskByType($type, $payload, ['uuid' => 'uuid-1', 'id' => 1, 'node_id' => 1], ['fqdn' => 'x']);
    }

    protected function createBackupTaskService(): ServerBackupTaskService
    {
        return $this->service;
    }

    protected function createWingsClientFromNode(array $node, int $timeout): Wings
    {
        return $this->wings;
    }

    protected function logInfo(string $message): void
    {
        $this->infoLog[] = $message;
    }
}
