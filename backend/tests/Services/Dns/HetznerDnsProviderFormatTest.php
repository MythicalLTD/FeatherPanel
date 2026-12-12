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
use App\Services\Dns\Providers\HetznerDnsProvider;
use App\Tests\Services\Dns\Support\CapturingDnsTransport;

/**
 * Hetzner rrset wire values (@ apex, quoted TXT, priority+dot MX) via transport stubs.
 */
class HetznerDnsProviderFormatTest extends TestCase
{
    public function testAuthHeaderIsBearer(): void
    {
        $p = new HetznerFormatHarness('hz-tok', new CapturingDnsTransport());
        $this->assertSame(['Authorization' => 'Bearer hz-tok'], $p->pubAuthHeaders());
    }

    public function testStoreRrsetCreatesWithQuotedTxtAndMxWireForm(): void
    {
        $t = new CapturingDnsTransport(static fn (): array => ['status' => 201, 'body' => ['rrset' => []]]);
        $p = new HetznerFormatHarness('tok', $t);

        $p->pubStoreRrset('zid', 'example.com', 'TXT', '_dmarc.example.com', [
            ['content' => 'v=DMARC1; p=none', 'priority' => null],
        ], 300, ['ttl' => null, 'records' => []]);

        $this->assertSame('POST', $t->last()['method']);
        $this->assertStringEndsWith('/zones/zid/rrsets', $t->last()['url']);
        $this->assertSame([
            'name' => '_dmarc',
            'type' => 'TXT',
            'ttl' => 300,
            'records' => [['value' => '"v=DMARC1; p=none"']],
        ], $t->last()['json']);

        $p->pubStoreRrset('zid', 'example.com', 'MX', 'example.com', [
            ['content' => 'mail.example.net', 'priority' => 10],
        ], 300, ['ttl' => null, 'records' => []]);
        $this->assertSame('@', $t->last()['json']['name']);
        $this->assertSame([['value' => '10 mail.example.net.']], $t->last()['json']['records']);
    }

    public function testStoreRrsetUpdatesExistingViaSetRecords(): void
    {
        $t = new CapturingDnsTransport(static fn (): array => ['status' => 201, 'body' => ['action' => []]]);
        $p = new HetznerFormatHarness('tok', $t);
        $p->pubStoreRrset('zid', 'example.com', 'A', 'www.example.com', [
            ['content' => '192.0.2.10', 'priority' => null],
        ], 60, ['ttl' => 60, 'records' => [['content' => '198.51.100.1', 'priority' => null, 'id' => null]]]);

        $this->assertStringContainsString('/rrsets/www/A/actions/set_records', $t->last()['url']);
        $this->assertSame(['records' => [['value' => '192.0.2.10']]], $t->last()['json']);
    }

    public function testStoreRrsetEmptyDesiredDeletesSet(): void
    {
        $t = new CapturingDnsTransport(static fn (): array => ['status' => 200, 'body' => []]);
        $p = new HetznerFormatHarness('tok', $t);
        $p->pubStoreRrset('zid', 'example.com', 'TXT', 'example.com', [], 300, [
            'ttl' => 300,
            'records' => [['content' => 'x', 'priority' => null, 'id' => null]],
        ]);
        $this->assertSame('DELETE', $t->last()['method']);
        $this->assertStringContainsString('/rrsets/@/TXT', $t->last()['url']);
    }

    public function testFetchRrset404IsEmptyAndParsesMxTxt(): void
    {
        $t = new CapturingDnsTransport(static function (string $method, string $url): array {
            if (str_contains($url, '/@/MX')) {
                return ['status' => 404, 'body' => ['error' => ['code' => 'not_found']]];
            }

            return [
                'status' => 200,
                'body' => [
                    'rrset' => [
                        'ttl' => 300,
                        'records' => [
                            ['value' => '"hello\"world"'],
                            ['value' => '20 Backup.Example.NET.'],
                        ],
                    ],
                ],
            ];
        });
        $p = new HetznerFormatHarness('tok', $t);

        $missing = $p->pubFetchRrset('zid', 'example.com', 'MX', 'example.com');
        $this->assertSame(['ttl' => null, 'records' => []], $missing);

        $txt = $p->pubFetchRrset('zid', 'example.com', 'TXT', 'www.example.com');
        $this->assertSame('hello"world', $txt['records'][0]['content']);

        $mx = $p->pubFetchRrset('zid', 'example.com', 'MX', 'www.example.com');
        // second call uses the non-404 responder path with mixed values; MX branch parses priority
        $this->assertSame(20, $mx['records'][1]['priority']);
        $this->assertSame('backup.example.net', $mx['records'][1]['content']);
    }

    public function testFetchZonesStopsWithoutNextPage(): void
    {
        $hits = 0;
        $t = new CapturingDnsTransport(static function () use (&$hits): array {
            ++$hits;

            return [
                'status' => 200,
                'body' => [
                    'zones' => [['id' => '1', 'name' => 'example.com'], ['id' => '2']],
                    'meta' => ['pagination' => ['next_page' => null]],
                ],
            ];
        });
        $p = new HetznerFormatHarness('tok', $t);
        $this->assertSame([['id' => '1', 'name' => 'example.com']], $p->pubFetchZones());
        $this->assertSame(1, $hits);
    }

    public function testWaitForActionErrorSurfacesMessage(): void
    {
        $t = new CapturingDnsTransport(static fn (): array => [
            'status' => 201,
            'body' => ['action' => ['id' => 7, 'status' => 'error', 'error' => ['message' => 'record value is invalid']]],
        ]);
        $p = new HetznerFormatHarness('tok', $t);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('record value is invalid');
        $p->pubStoreRrset('zid', 'example.com', 'A', 'www.example.com', [
            ['content' => '192.0.2.1', 'priority' => null],
        ], 300, ['ttl' => null, 'records' => []]);
    }
}

final class HetznerFormatHarness extends HetznerDnsProvider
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
