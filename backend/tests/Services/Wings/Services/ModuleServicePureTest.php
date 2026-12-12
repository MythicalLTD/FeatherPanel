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
use App\Services\Wings\Services\ModuleService;

class ModuleServicePureTest extends TestCase
{
    public function testListModules(): void
    {
        $connection = $this->createMock(WingsConnection::class);
        $connection->expects($this->once())
            ->method('get')
            ->with('/api/modules')
            ->willReturn(['modules' => ['sftp']]);

        $this->assertSame(['modules' => ['sftp']], (new ModuleService($connection))->listModules());
    }

    public function testGetModuleConfigEncodesModuleNameInPath(): void
    {
        $connection = $this->createMock(WingsConnection::class);
        $connection->expects($this->once())
            ->method('get')
            ->with('/api/modules/sftp/config')
            ->willReturn(['enabled' => true]);

        $this->assertSame(['enabled' => true], (new ModuleService($connection))->getModuleConfig('sftp'));
    }

    public function testUpdateModuleConfigPutsWrappedConfig(): void
    {
        $connection = $this->createMock(WingsConnection::class);
        $connection->expects($this->once())
            ->method('put')
            ->with('/api/modules/sftp/config', ['config' => ['port' => 2022]])
            ->willReturn(['ok' => true]);

        $this->assertSame(
            ['ok' => true],
            (new ModuleService($connection))->updateModuleConfig('sftp', ['port' => 2022])
        );
    }

    public function testEnableAndDisableModulePostToLifecycleEndpoints(): void
    {
        $connection = $this->createMock(WingsConnection::class);
        $connection->expects($this->exactly(2))
            ->method('post')
            ->willReturnCallback(function (string $endpoint) {
                static $i = 0;
                $expected = $i === 0
                    ? '/api/modules/firewall/enable'
                    : '/api/modules/firewall/disable';
                ++$i;
                $this->assertSame($expected, $endpoint);

                return ['ok' => true];
            });

        $service = new ModuleService($connection);
        $this->assertSame(['ok' => true], $service->enableModule('firewall'));
        $this->assertSame(['ok' => true], $service->disableModule('firewall'));
    }
}
