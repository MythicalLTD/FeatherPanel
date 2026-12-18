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
use App\Services\Dns\Providers\CloudflareDnsProvider;
use App\Tests\Services\Dns\Support\CapturingDnsTransport;

/**
 * Cloudflare create/fetch wire formatting via transport stubs (no HTTP).
 */
class CloudflareDnsProviderFormatTest extends TestCase
{
    public function testAuthHeaderIsBearerToken(): void
    {
        $p = new CloudflareFormatHarness('cf-secret', new CapturingDnsTransport());
        $this->assertSame(['Authorization' => 'Bearer cf-secret'], $p->pubAuthHeaders());
    }

    public function testCreateOneMxAddsPriorityAndUsesFqdn(): void
    {
        $t = new CapturingDnsTransport();
        $p = new CloudflareFormatHarness('tok', $t);
        $p->pubCreateOne('zid', 'example.com', 'MX', 'example.com', 'mail.example.net', 10, 300);

        $last = $t->last();
        $this->assertSame('POST', $last['method']);
        $this->assertStringContainsString('/zones/zid/dns_records', $last['url']);
        $this->assertSame([
            'type' => 'MX',
            'name' => 'example.com',
            'content' => 'mail.example.net',
            'ttl' => 300,
            'priority' => 10,
        ], $last['json']);
    }

    public function testCreateOneAddressForcesProxiedFalse(): void
    {
        $t = new CapturingDnsTransport();
        $p = new CloudflareFormatHarness('tok', $t);
        $p->pubCreateOne('zid', 'example.com', 'A', 'mail.example.com', '192.0.2.10', null, 120);

        $this->assertSame([
            'type' => 'A',
            'name' => 'mail.example.com',
            'content' => '192.0.2.10',
            'ttl' => 120,
            'proxied' => false,
        ], $t->last()['json']);
    }

    public function testCreateOneRejectsSuccessFalseBody(): void
    {
        $t = new CapturingDnsTransport(static fn (): array => [
            'status' => 200,
            'body' => ['success' => false, 'errors' => [['message' => 'bad record']]],
        ]);
        $p = new CloudflareFormatHarness('tok', $t);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Cloudflare rejected the record');
        $p->pubCreateOne('zid', 'example.com', 'TXT', 'example.com', 'v=spf1', null, 300);
    }

    public function testFetchRrsetNormalizesTxtAndMx(): void
    {
        $t = new CapturingDnsTransport(static function (string $method, string $url): array {
            $type = str_contains($url, 'type=TXT') ? 'TXT' : 'MX';

            return [
                'status' => 200,
                'body' => [
                    'result' => $type === 'TXT'
                        ? [['id' => '1', 'content' => '"v=spf1 ~all"', 'ttl' => 300]]
                        : [['id' => '2', 'content' => 'Mail.Example.NET.', 'priority' => 10, 'ttl' => 600]],
                    'result_info' => ['total_pages' => 1],
                ],
            ];
        });
        $p = new CloudflareFormatHarness('tok', $t);

        $txt = $p->pubFetchRrset('zid', 'example.com', 'TXT', 'example.com');
        $this->assertSame([['content' => 'v=spf1 ~all', 'priority' => null, 'id' => '1']], $txt['records']);
        $this->assertSame(300, $txt['ttl']);

        $mx = $p->pubFetchRrset('zid', 'example.com', 'MX', 'example.com');
        $this->assertSame([['content' => 'mail.example.net', 'priority' => 10, 'id' => '2']], $mx['records']);
    }

    public function testFetchZonesStopsAtTotalPagesAndSkipsBadRows(): void
    {
        $page = 0;
        $t = new CapturingDnsTransport(static function () use (&$page): array {
            ++$page;

            return [
                'status' => 200,
                'body' => [
                    'result' => $page === 1
                        ? [['id' => 'a', 'name' => 'example.com'], ['broken' => true], ['id' => 'b', 'name' => 'other.org']]
                        : [['id' => 'c', 'name' => 'should-not-load.org']],
                    'result_info' => ['total_pages' => 1],
                ],
            ];
        });
        $p = new CloudflareFormatHarness('tok', $t);
        $zones = $p->pubFetchZones();
        $this->assertSame([
            ['id' => 'a', 'name' => 'example.com'],
            ['id' => 'b', 'name' => 'other.org'],
        ], $zones);
        $this->assertSame(1, $page);
    }

    public function testDeleteOneHitsRecordUrl(): void
    {
        $t = new CapturingDnsTransport();
        $p = new CloudflareFormatHarness('tok', $t);
        $p->pubDeleteOne('zid', 'example.com', 'rec-9');
        $this->assertSame('DELETE', $t->last()['method']);
        $this->assertStringEndsWith('/zones/zid/dns_records/rec-9', $t->last()['url']);
    }
}

final class CloudflareFormatHarness extends CloudflareDnsProvider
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

    public function pubDeleteOne(string $zoneId, string $zoneName, string $recordId): void
    {
        $this->deleteOne($zoneId, $zoneName, $recordId);
    }
}
