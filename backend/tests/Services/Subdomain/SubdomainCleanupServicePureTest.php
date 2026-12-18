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

namespace App\Tests\Services\Subdomain;

use PHPUnit\Framework\TestCase;
use App\Services\Subdomain\SubdomainCleanupService;

class SubdomainCleanupServicePureTest extends TestCase
{
    public function testRecordNameForCleanup(): void
    {
        $this->assertSame(
            'play.example.com',
            SubdomainCleanupService::recordNameForCleanup('A', 'play.example.com')
        );
        $this->assertSame(
            '_minecraft._tcp.play.example.com',
            SubdomainCleanupService::recordNameForCleanup('SRV', 'play.example.com', '_minecraft', 'tcp')
        );
        $this->assertSame(
            '._udp.host.example',
            SubdomainCleanupService::recordNameForCleanup('SRV', 'host.example', null, 'udp')
        );
    }

    public function testShouldCleanupAddressRecords(): void
    {
        $this->assertTrue(SubdomainCleanupService::shouldCleanupAddressRecords(''));
        $this->assertTrue(SubdomainCleanupService::shouldCleanupAddressRecords('1.2.3.4'));
        $this->assertTrue(SubdomainCleanupService::shouldCleanupAddressRecords('2001:db8::1'));
        $this->assertFalse(SubdomainCleanupService::shouldCleanupAddressRecords('node.example.net'));
    }

    public function testCleanupEarlyReturnForInvalidServerId(): void
    {
        $service = new SubdomainCleanupService();
        $service->cleanupServerSubdomains(0);
        $service->cleanupServerSubdomains(-5);
        $this->assertTrue(true);
    }
}
