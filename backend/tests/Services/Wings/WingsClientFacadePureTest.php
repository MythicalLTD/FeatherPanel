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

namespace App\Tests\Services\Wings;

use App\Services\Wings\Wings;
use PHPUnit\Framework\TestCase;
use App\Services\Wings\Services\JwtService;
use App\Services\Wings\Services\ConfigService;
use App\Services\Wings\Services\DockerService;
use App\Services\Wings\Services\ModuleService;
use App\Services\Wings\Services\ServerService;
use App\Services\Wings\Services\SystemService;
use App\Services\Wings\Services\TransferService;

/**
 * Wings facade wiring from node rows (constructs client only — no daemon HTTP).
 */
class WingsClientFacadePureTest extends TestCase
{
    public function testFromNodeBuildsServicesAndBaseUrl(): void
    {
        $wings = Wings::fromNode([
            'fqdn' => 'node.example.test',
            'daemonListen' => 8080,
            'scheme' => 'https',
            'daemon_token' => 'secret-token',
            'behind_proxy' => false,
            'daemon_type' => 'featherwings',
        ], 15);

        $this->assertSame('https://node.example.test:8080', $wings->getBaseUrl());
        $this->assertSame('secret-token', $wings->getAuthToken());
        $this->assertInstanceOf(SystemService::class, $wings->getSystem());
        $this->assertInstanceOf(ServerService::class, $wings->getServer());
        $this->assertInstanceOf(DockerService::class, $wings->getDocker());
        $this->assertInstanceOf(TransferService::class, $wings->getTransfer());
        $this->assertInstanceOf(JwtService::class, $wings->getJwt());
        $this->assertInstanceOf(ConfigService::class, $wings->getConfig());
        $this->assertInstanceOf(ModuleService::class, $wings->getModule());
        $this->assertSame($wings->getAuthToken(), $wings->getConnection()->getAuthToken());
    }

    public function testSetAuthTokenPropagatesToConnection(): void
    {
        $wings = new Wings('127.0.0.1', 8443, 'http', 'old', 10);
        $wings->setAuthToken('new-token');
        $this->assertSame('new-token', $wings->getAuthToken());
        $this->assertSame('new-token', $wings->getConnection()->getAuthToken());
    }

    public function testFromNodeBehindProxyOmitsPort(): void
    {
        $wings = Wings::fromNode([
            'fqdn' => 'proxy.example.test',
            'daemonListen' => 8443,
            'scheme' => 'https',
            'daemon_token' => 't',
            'behind_proxy' => true,
        ]);
        $this->assertSame('https://proxy.example.test', $wings->getBaseUrl());
    }
}
