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
use App\Services\Dns\Providers\IonosDnsProvider;
use App\Tests\Services\Dns\Support\CapturingDnsTransport;

/**
 * IONOS full-name / prio / disabled-record formatting via transport stubs.
 */
class IonosDnsProviderFormatTest extends TestCase
{
    public function testAuthUsesXApiKeyHeader(): void
    {
        $p = new IonosFormatHarness('pub.sec', new CapturingDnsTransport());
        $this->assertSame(['X-API-Key' => 'pub.sec'], $p->pubAuthHeaders());
    }

    public function testCreateOnePostsFullNameAndPrioWithMinTtl(): void
    {
        $t = new CapturingDnsTransport(static fn (): array => ['status' => 201, 'body' => []]);
        $p = new IonosFormatHarness('tok', $t);
        $p->pubCreateOne('zid', 'example.com', 'MX', 'example.com', 'mail.example.net', 10, 30);

        $this->assertSame([[
            'name' => 'example.com',
            'type' => 'MX',
            'content' => 'mail.example.net',
            'ttl' => 60,
            'disabled' => false,
            'prio' => 10,
        ]], $t->last()['json']);
        $this->assertSame('POST', $t->last()['method']);
    }

    public function testCreateOneReenablesMatchingDisabledRecord(): void
    {
        $t = new CapturingDnsTransport(static function (string $method): array {
            if ($method === 'GET') {
                return [
                    'status' => 200,
                    'body' => [
                        'records' => [[
                            'id' => 'dis-1',
                            'name' => 'example.com',
                            'type' => 'TXT',
                            'content' => '"v=spf1 ~all"',
                            'disabled' => true,
                            'ttl' => 300,
                        ]],
                    ],
                ];
            }

            return ['status' => 200, 'body' => null];
        });
        $p = new IonosFormatHarness('tok', $t);
        $fetched = $p->pubFetchRrset('zid', 'example.com', 'TXT', 'example.com');
        $this->assertSame([], $fetched['records'], 'disabled rows are not present');

        $p->pubCreateOne('zid', 'example.com', 'TXT', 'example.com', 'v=spf1 ~all', null, 300);
        $this->assertSame('PUT', $t->last()['method']);
        $this->assertStringContainsString('/records/dis-1', $t->last()['url']);
        $this->assertSame([
            'content' => 'v=spf1 ~all',
            'ttl' => 300,
            'disabled' => false,
        ], $t->last()['json']);
    }

    public function testFetchRrsetSkipsOtherTypesAndNames(): void
    {
        $t = new CapturingDnsTransport(static fn (): array => [
            'status' => 200,
            'body' => [
                'records' => [
                    ['id' => '1', 'name' => 'example.com', 'type' => 'TXT', 'content' => '"keep"', 'ttl' => 300],
                    ['id' => '2', 'name' => 'www.example.com', 'type' => 'TXT', 'content' => '"skip"', 'ttl' => 300],
                    ['id' => '3', 'name' => 'example.com', 'type' => 'A', 'content' => '192.0.2.1', 'ttl' => 300],
                    ['id' => '4', 'name' => 'example.com.', 'type' => 'MX', 'content' => 'Mail.Example.NET.', 'prio' => 10, 'ttl' => 600],
                ],
            ],
        ]);
        $p = new IonosFormatHarness('tok', $t);

        $txt = $p->pubFetchRrset('zid', 'example.com', 'TXT', 'example.com');
        $this->assertSame([['content' => 'keep', 'priority' => null, 'id' => '1']], $txt['records']);

        $mx = $p->pubFetchRrset('zid', 'example.com', 'MX', 'example.com');
        $this->assertSame([['content' => 'mail.example.net', 'priority' => 10, 'id' => '4']], $mx['records']);
    }

    public function testFetchZonesMapsIdAndName(): void
    {
        $t = new CapturingDnsTransport(static fn (): array => [
            'status' => 200,
            'body' => [
                ['id' => 'z1', 'name' => 'example.com'],
                ['name' => 'orphan.org'],
            ],
        ]);
        $p = new IonosFormatHarness('tok', $t);
        $this->assertSame([['id' => 'z1', 'name' => 'example.com']], $p->pubFetchZones());
    }
}

final class IonosFormatHarness extends IonosDnsProvider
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

    public function pubCreateOne(string $zoneId, string $zoneName, string $type, string $fqdn, string $content, ?int $priority, int $ttl): void
    {
        $this->createOne($zoneId, $zoneName, $type, $fqdn, $content, $priority, $ttl);
    }
}
