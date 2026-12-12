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
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Pure cleanup naming / address-record policy helpers (no Cloudflare/DB).
 */
class SubdomainCleanupHelpersTest extends TestCase
{
    public function testRecordNameForNonSrvIsHostName(): void
    {
        $this->assertSame(
            'play.example.com',
            SubdomainCleanupService::recordNameForCleanup('A', 'play.example.com', '_minecraft', 'tcp')
        );
        $this->assertSame(
            'play.example.com',
            SubdomainCleanupService::recordNameForCleanup('AAAA', 'play.example.com')
        );
        $this->assertSame(
            'play.example.com',
            SubdomainCleanupService::recordNameForCleanup('CNAME', 'play.example.com', '_ignored', 'udp')
        );
    }

    public function testRecordNameForSrvBuildsServiceProtoHost(): void
    {
        $this->assertSame(
            '_minecraft._tcp.play.example.com',
            SubdomainCleanupService::recordNameForCleanup('SRV', 'play.example.com', '_minecraft', 'tcp')
        );
        $this->assertSame(
            '_minecraft._udp.play.example.com',
            SubdomainCleanupService::recordNameForCleanup('SRV', 'play.example.com', '_minecraft', 'udp')
        );
    }

    public function testRecordNameForSrvDefaultsProtocolAndNullService(): void
    {
        $this->assertSame(
            '._tcp.host.example.com',
            SubdomainCleanupService::recordNameForCleanup('SRV', 'host.example.com')
        );
        $this->assertSame(
            '._tcp.host.example.com',
            SubdomainCleanupService::recordNameForCleanup('SRV', 'host.example.com', null)
        );
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function addressCleanupCases(): iterable
    {
        yield 'empty alias' => ['', true];
        yield 'ipv4 alias' => ['203.0.113.50', true];
        yield 'ipv6 alias' => ['2001:db8::9', true];
        yield 'dns hostname alias' => ['node.example.net', false];
        yield 'fqdn with dots' => ['alloc.panel.local', false];
        yield 'whitespace only is empty-like host' => ['   ', false];
    }

    #[DataProvider('addressCleanupCases')]
    public function testShouldCleanupAddressRecords(string $ipAlias, bool $expected): void
    {
        $this->assertSame($expected, SubdomainCleanupService::shouldCleanupAddressRecords($ipAlias));
    }

    public function testCleanupServerSubdomainsNoopsOnNonPositiveId(): void
    {
        $service = new SubdomainCleanupService();
        $service->cleanupServerSubdomains(0);
        $service->cleanupServerSubdomains(-5);
        $this->assertTrue(true);
    }
}
