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
use App\Services\Wings\Utils\TokenGenerator;
use App\Services\Wings\Services\TransferService;

/**
 * TransferService path builders and status helpers via mocked WingsConnection (no HTTP).
 */
class TransferServicePureTest extends TestCase
{
    public function testGetTransferTokenUsesTokenGenerator(): void
    {
        $generator = $this->createMock(TokenGenerator::class);
        $generator->expects($this->once())
            ->method('generateTransferToken')
            ->with('srv-uuid')
            ->willReturn('transfer.jwt');

        $connection = $this->createMock(WingsConnection::class);
        $connection->expects($this->once())
            ->method('getTokenGenerator')
            ->willReturn($generator);

        $this->assertSame('transfer.jwt', (new TransferService($connection))->getTransferToken('srv-uuid'));
    }

    public function testStatusLifecycleEndpoints(): void
    {
        $connection = $this->createMock(WingsConnection::class);
        $connection->expects($this->once())
            ->method('get')
            ->with('/api/servers/srv/transfer')
            ->willReturn(['status' => 'in_progress']);
        $connection->expects($this->once())
            ->method('post')
            ->with('/api/servers/srv/transfer', ['url' => 'https://dest'])
            ->willReturn(['started' => true]);
        $connection->expects($this->once())
            ->method('delete')
            ->with('/api/servers/srv/transfer')
            ->willReturn(['cancelled' => true]);

        $service = new TransferService($connection);
        $this->assertSame(['status' => 'in_progress'], $service->getTransferStatus('srv'));
        $this->assertSame(['started' => true], $service->startTransfer('srv', ['url' => 'https://dest']));
        $this->assertSame(['cancelled' => true], $service->cancelTransfer('srv'));
    }

    public function testGetTransferLogsHitsLogsEndpoint(): void
    {
        $connection = $this->createMock(WingsConnection::class);
        $connection->expects($this->once())
            ->method('get')
            ->with('/api/servers/srv/transfer/logs')
            ->willReturn(['lines' => ['ok']]);

        $this->assertSame(['lines' => ['ok']], (new TransferService($connection))->getTransferLogs('srv'));
    }

    public function testStatusHelpersReadFieldsAndSoftFail(): void
    {
        $ok = $this->createMock(WingsConnection::class);
        $ok->method('get')->willReturn([
            'status' => 'completed',
            'progress' => 87.5,
            'started_at' => '2026-01-01T00:00:00Z',
            'completed_at' => '2026-01-01T01:00:00Z',
            'error' => '',
        ]);
        $service = new TransferService($ok);
        $this->assertFalse($service->isTransferInProgress('srv'));
        $this->assertTrue($service->isTransferCompleted('srv'));
        $this->assertFalse($service->isTransferFailed('srv'));
        $this->assertSame(87.5, $service->getTransferProgress('srv'));
        $this->assertSame('2026-01-01T00:00:00Z', $service->getTransferStartTime('srv'));
        $this->assertSame('2026-01-01T01:00:00Z', $service->getTransferCompletionTime('srv'));
        $this->assertSame('', $service->getTransferError('srv'));

        $failed = $this->createMock(WingsConnection::class);
        $failed->method('get')->willReturn(['status' => 'failed', 'error' => 'disk full']);
        $failedService = new TransferService($failed);
        $this->assertTrue($failedService->isTransferFailed('srv'));
        $this->assertSame('disk full', $failedService->getTransferError('srv'));

        $broken = $this->createMock(WingsConnection::class);
        $broken->method('get')->willThrowException(new \RuntimeException('down'));
        $soft = new TransferService($broken);
        $this->assertFalse($soft->isTransferInProgress('srv'));
        $this->assertFalse($soft->isTransferCompleted('srv'));
        $this->assertFalse($soft->isTransferFailed('srv'));
        $this->assertSame(0.0, $soft->getTransferProgress('srv'));
        $this->assertSame('', $soft->getTransferStartTime('srv'));
        $this->assertSame('', $soft->getTransferCompletionTime('srv'));
        $this->assertSame('', $soft->getTransferError('srv'));
    }

    public function testInProgressStatusHelper(): void
    {
        $connection = $this->createMock(WingsConnection::class);
        $connection->method('get')->willReturn(['status' => 'in_progress', 'progress' => 10.0]);

        $this->assertTrue((new TransferService($connection))->isTransferInProgress('srv'));
    }
}
