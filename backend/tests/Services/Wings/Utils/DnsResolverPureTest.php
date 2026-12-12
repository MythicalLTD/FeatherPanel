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

namespace App\Tests\Services\Wings\Utils;

use ReflectionClass;
use PHPUnit\Framework\TestCase;
use App\Services\Wings\Utils\DnsResolver;

/**
 * DnsResolver cache helpers only (no live DNS / HTTP).
 */
class DnsResolverPureTest extends TestCase
{
    protected function setUp(): void
    {
        DnsResolver::clearCache();
        DnsResolver::setCacheTimeout(300);
    }

    protected function tearDown(): void
    {
        DnsResolver::clearCache();
        DnsResolver::setCacheTimeout(300);
    }

    public function testClearCacheAndEmptyStats(): void
    {
        $this->seedCache([
            'example.com_ipv4' => ['ip' => '1.2.3.4', 'timestamp' => time()],
        ]);

        DnsResolver::clearCache();
        $stats = DnsResolver::getCacheStats();

        $this->assertSame(0, $stats['total_entries']);
        $this->assertSame(0, $stats['valid_entries']);
        $this->assertSame(0, $stats['expired_entries']);
        $this->assertSame(300, $stats['cache_timeout']);
    }

    public function testGetCacheStatsCountsValidAndExpired(): void
    {
        DnsResolver::setCacheTimeout(60);
        $now = time();
        $this->seedCache([
            'alive.example_ipv4' => ['ip' => '10.0.0.1', 'timestamp' => $now],
            'stale.example_ipv4' => ['ip' => '10.0.0.2', 'timestamp' => $now - 120],
            'alive.example_ipv6' => ['ip' => '::1', 'timestamp' => $now - 10],
        ]);

        $stats = DnsResolver::getCacheStats();
        $this->assertSame(3, $stats['total_entries']);
        $this->assertSame(2, $stats['valid_entries']);
        $this->assertSame(1, $stats['expired_entries']);
        $this->assertSame(60, $stats['cache_timeout']);
    }

    public function testSetCacheTimeoutAffectsStatsWindow(): void
    {
        $now = time();
        $this->seedCache([
            'host_ipv4' => ['ip' => '127.0.0.1', 'timestamp' => $now - 10],
        ]);

        DnsResolver::setCacheTimeout(5);
        $expired = DnsResolver::getCacheStats();
        $this->assertSame(0, $expired['valid_entries']);
        $this->assertSame(1, $expired['expired_entries']);

        DnsResolver::setCacheTimeout(30);
        $valid = DnsResolver::getCacheStats();
        $this->assertSame(1, $valid['valid_entries']);
        $this->assertSame(0, $valid['expired_entries']);
    }

    public function testResolveReturnsCachedIpv4WithoutDnsLookup(): void
    {
        $this->seedCache([
            'cached.local_ipv4' => ['ip' => '192.0.2.10', 'timestamp' => time()],
        ]);

        $this->assertSame('192.0.2.10', DnsResolver::resolve('cached.local', false));
    }

    public function testResolveReturnsCachedIpv6Key(): void
    {
        $this->seedCache([
            'cached.local_ipv6' => ['ip' => '2001:db8::1', 'timestamp' => time()],
        ]);

        $this->assertSame('2001:db8::1', DnsResolver::resolve('cached.local', true));
    }

    public function testResolveDropsExpiredCacheEntry(): void
    {
        DnsResolver::setCacheTimeout(1);
        $this->seedCache([
            // Unresolvable hostname ensures we do not get a live DNS hit after expiry.
            'definitely-not-a-real-host.invalid_ipv4' => [
                'ip' => '203.0.113.9',
                'timestamp' => time() - 10,
            ],
        ]);

        $this->assertNull(DnsResolver::resolve('definitely-not-a-real-host.invalid', false));
        $stats = DnsResolver::getCacheStats();
        $this->assertSame(0, $stats['total_entries']);
    }

    /**
     * @param array<string, array{ip: string, timestamp: int}> $entries
     */
    private function seedCache(array $entries): void
    {
        $ref = new ReflectionClass(DnsResolver::class);
        $prop = $ref->getProperty('dnsCache');
        $prop->setValue(null, $entries);
    }
}
