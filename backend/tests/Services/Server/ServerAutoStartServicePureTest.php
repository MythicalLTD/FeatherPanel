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

namespace App\Tests\Services\Server;

use PHPUnit\Framework\TestCase;
use App\Services\Server\ServerAutoStartService;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Pure eligibility / intent-gate helpers (queue/Wings skipped).
 */
class ServerAutoStartServicePureTest extends TestCase
{
    private ServerAutoStartService $service;

    protected function setUp(): void
    {
        $this->service = new ServerAutoStartService();
    }

    public function testEligibleServer(): void
    {
        $this->assertTrue($this->service->isEligibleForAutoStart([
            'auto_start' => 1,
            'manually_stopped' => 0,
            'suspended' => 0,
            'status' => 'offline',
        ]));
        $this->assertTrue($this->service->isEligibleForAutoStart([
            'auto_start' => true,
            'status' => 'Installed',
        ]));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function ineligibleCases(): iterable
    {
        yield 'auto start off' => [['auto_start' => 0, 'status' => 'offline']];
        yield 'manually stopped' => [['auto_start' => 1, 'manually_stopped' => 1, 'status' => 'offline']];
        yield 'suspended flag' => [['auto_start' => 1, 'suspended' => 1, 'status' => 'offline']];
        yield 'status suspended' => [['auto_start' => 1, 'status' => 'suspended']];
        yield 'installing' => [['auto_start' => 1, 'status' => 'installing']];
        yield 'install failed' => [['auto_start' => 1, 'status' => 'install_failed']];
        yield 'restoring' => [['auto_start' => 1, 'status' => 'restoring_backup']];
        yield 'transferring' => [['auto_start' => 1, 'status' => 'transferring']];
        yield 'transferring upper' => [['auto_start' => 1, 'status' => 'TRANSFERRING']];
    }

    /**
     * @param array<string, mixed> $server
     */
    #[DataProvider('ineligibleCases')]
    public function testIneligibleServers(array $server): void
    {
        $this->assertFalse($this->service->isEligibleForAutoStart($server));
    }

    public function testMarkPowerIntentIgnoresNonPositiveServerId(): void
    {
        ServerAutoStartService::markPowerIntent(0, 'stop');
        ServerAutoStartService::markPowerIntent(-5, 'start');
        $this->assertTrue(true);
    }
}
