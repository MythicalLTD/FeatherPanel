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
use App\Services\Wings\Services\ConfigService;

class ConfigServicePureTest extends TestCase
{
    public function testGetConfigRequestsYamlAcceptHeader(): void
    {
        $connection = $this->createMock(WingsConnection::class);
        $connection->expects($this->once())
            ->method('getRaw')
            ->with('/api/config', [
                'Accept' => 'application/x-yaml, text/yaml, application/json',
            ])
            ->willReturn("debug: true\n");

        $service = new ConfigService($connection);
        $this->assertSame("debug: true\n", $service->getConfig());
    }

    public function testPutConfigWrapsContentAndRestartFlag(): void
    {
        $connection = $this->createMock(WingsConnection::class);
        $connection->expects($this->once())
            ->method('put')
            ->with(
                '/api/config',
                ['content' => "api:\n  port: 8443\n", 'restart' => true],
                ['Content-Type' => 'application/json']
            )
            ->willReturn(['ok' => true]);

        $service = new ConfigService($connection);
        $this->assertSame(['ok' => true], $service->putConfig("api:\n  port: 8443\n", true));
    }

    public function testPushPanelConfigurationPostsUpdateOnce(): void
    {
        $payload = ['uuid' => 'node-uuid', 'token_id' => 'id', 'token' => 'secret'];
        $connection = $this->createMock(WingsConnection::class);
        $connection->expects($this->once())
            ->method('post')
            ->with('/api/update', $payload, ['Content-Type' => 'application/json'], 1)
            ->willReturn(['applied' => true]);

        $service = new ConfigService($connection);
        $this->assertSame(['applied' => true], $service->pushPanelConfiguration($payload));
    }

    public function testPatchConfigWrapsUpdatesPayload(): void
    {
        $connection = $this->createMock(WingsConnection::class);
        $connection->expects($this->once())
            ->method('patch')
            ->with('/api/config/patch', [
                'updates' => ['api.port' => 8443, 'system.timezone' => 'UTC'],
                'restart' => false,
            ])
            ->willReturn(['applied' => true]);

        $service = new ConfigService($connection);
        $this->assertSame(
            ['applied' => true],
            $service->patchConfig(['api.port' => 8443, 'system.timezone' => 'UTC'])
        );
    }

    public function testGetConfigSchemaHitsSchemaEndpoint(): void
    {
        $connection = $this->createMock(WingsConnection::class);
        $connection->expects($this->once())
            ->method('get')
            ->with('/api/config/schema')
            ->willReturn(['type' => 'object']);

        $service = new ConfigService($connection);
        $this->assertSame(['type' => 'object'], $service->getConfigSchema());
    }
}
