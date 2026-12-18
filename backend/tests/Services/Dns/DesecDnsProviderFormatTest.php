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

namespace App\Tests\Services\Dns;

require_once __DIR__ . '/Support/CapturingDnsTransport.php';

use PHPUnit\Framework\TestCase;
use App\Services\Dns\Providers\DesecDnsProvider;
use App\Tests\Services\Dns\Support\CapturingDnsTransport;

/**
 * deSEC empty-apex subname, minimum TTL, quoted TXT via transport stubs.
 */
class DesecDnsProviderFormatTest extends TestCase
{
    public function testAuthHeaderUsesTokenScheme(): void
    {
        $p = new DesecFormatHarness('desec-tok', new CapturingDnsTransport());
        $this->assertSame(['Authorization' => 'Token desec-tok'], $p->pubAuthHeaders());
    }

    public function testStoreRrsetUsesEmptySubnameForApexAndRaisesTtl(): void
    {
        $t = new CapturingDnsTransport(static function (string $method, string $url): array {
            if (str_ends_with($url, '/domains/')) {
                return [
                    'status' => 200,
                    'body' => [['name' => 'example.com', 'minimum_ttl' => 3600]],
                ];
            }

            return ['status' => 200, 'body' => []];
        });
        $p = new DesecFormatHarness('tok', $t);

        $p->pubStoreRrset('example.com', 'example.com', 'MX', 'example.com', [
            ['content' => 'mail.example.net', 'priority' => 10],
        ], 60, ['ttl' => null, 'records' => []]);

        $put = $t->ofMethod('PUT')[0];
        $this->assertSame([[
            'subname' => '',
            'type' => 'MX',
            'ttl' => 3600,
            'records' => ['10 mail.example.net.'],
        ]], $put['json']);
    }

    public function testStoreRrsetQuotesTxtAndKeepsRelativeSubname(): void
    {
        $t = new CapturingDnsTransport(static function (string $method, string $url): array {
            if (str_ends_with($url, '/domains/')) {
                return [
                    'status' => 200,
                    'body' => [['name' => 'example.com', 'minimum_ttl' => 3600]],
                ];
            }

            return ['status' => 200, 'body' => []];
        });
        $p = new DesecFormatHarness('tok', $t);
        $p->pubStoreRrset('example.com', 'example.com', 'TXT', '_dmarc.example.com', [
            ['content' => 'v=DMARC1; p=reject', 'priority' => null],
        ], 7200, ['ttl' => null, 'records' => []]);

        $this->assertSame([[
            'subname' => '_dmarc',
            'type' => 'TXT',
            'ttl' => 7200,
            'records' => ['"v=DMARC1; p=reject"'],
        ]], $t->ofMethod('PUT')[0]['json']);
    }

    public function testFetchRrset404IsEmptyAndParsesWireValues(): void
    {
        $t = new CapturingDnsTransport(static function (string $method, string $url): array {
            if (str_contains($url, '/rrsets/@/MX/')) {
                return ['status' => 404, 'body' => ['detail' => 'Not found.']];
            }

            return [
                'status' => 200,
                'body' => [
                    'ttl' => 3600,
                    'records' => ['"v=spf1 ~all"', '10 Mail.Example.NET.'],
                ],
            ];
        });
        $p = new DesecFormatHarness('tok', $t);

        $this->assertSame(['ttl' => null, 'records' => []], $p->pubFetchRrset('example.com', 'example.com', 'MX', 'example.com'));

        $txt = $p->pubFetchRrset('example.com', 'example.com', 'TXT', 'example.com');
        $this->assertSame('v=spf1 ~all', $txt['records'][0]['content']);
        $this->assertSame(3600, $txt['ttl']);

        $mx = $p->pubFetchRrset('example.com', 'example.com', 'MX', 'www.example.com');
        $this->assertSame([
            ['content' => '"v=spf1 ~all"', 'priority' => null, 'id' => null],
            ['content' => 'mail.example.net', 'priority' => 10, 'id' => null],
        ], $mx['records']);
    }

    public function testFetchZonesStoresMinimumTtlAndUsesNameAsId(): void
    {
        $t = new CapturingDnsTransport(static fn (): array => [
            'status' => 200,
            'body' => [
                ['name' => 'Example.COM', 'minimum_ttl' => 120],
                ['minimum_ttl' => 3600],
            ],
        ]);
        $p = new DesecFormatHarness('tok', $t);
        $this->assertSame([['id' => 'example.com', 'name' => 'example.com']], $p->pubFetchZones());
    }

    public function testFetchZonesDefaultMinimumTtlIs3600WhenMissing(): void
    {
        $t = new CapturingDnsTransport(static function (string $method, string $url): array {
            if (str_ends_with($url, '/domains/')) {
                return ['status' => 200, 'body' => [['name' => 'example.com']]];
            }

            return ['status' => 200, 'body' => []];
        });
        $p = new DesecFormatHarness('tok', $t);
        $p->pubStoreRrset('example.com', 'example.com', 'A', 'example.com', [
            ['content' => '192.0.2.1', 'priority' => null],
        ], 60, ['ttl' => null, 'records' => []]);
        $this->assertSame(3600, $t->ofMethod('PUT')[0]['json'][0]['ttl']);
    }
}

final class DesecFormatHarness extends DesecDnsProvider
{
    public function pubAuthHeaders(): array
    {
        return $this->authHeaders();
    }

    public function pubFetchZones(): array
    {
        return $this->fetchZones();
    }

    public function pubFetchRrset(string $zoneId, string $zoneName, string $type, string $fqdn): array
    {
        return $this->fetchRrset($zoneId, $zoneName, $type, $fqdn);
    }

    /**
     * @param list<array{content: string, priority: ?int}> $desired
     * @param array{ttl: ?int, records: list<array{content: string, priority: ?int, id: ?string}>} $existing
     */
    public function pubStoreRrset(string $zoneId, string $zoneName, string $type, string $fqdn, array $desired, int $ttl, array $existing): void
    {
        $this->storeRrset($zoneId, $zoneName, $type, $fqdn, $desired, $ttl, $existing);
    }
}
