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
use App\Services\Dns\Providers\DigitalOceanDnsProvider;
use App\Tests\Services\Dns\Support\CapturingDnsTransport;

/**
 * DigitalOcean relative-name / trailing-dot MX formatting via transport stubs.
 */
class DigitalOceanDnsProviderFormatTest extends TestCase
{
    public function testAuthHeaderIsBearer(): void
    {
        $p = new DigitalOceanFormatHarness('do-tok', new CapturingDnsTransport());
        $this->assertSame(['Authorization' => 'Bearer do-tok'], $p->pubAuthHeaders());
    }

    public function testCreateOneUsesRelativeNameAndTrailingDotMx(): void
    {
        $t = new CapturingDnsTransport(static fn (): array => ['status' => 201, 'body' => ['domain_record' => ['id' => 1]]]);
        $p = new DigitalOceanFormatHarness('tok', $t);

        $p->pubCreateOne('example.com', 'example.com', 'MX', 'example.com', 'mail.example.net', 10, 300);
        $this->assertSame([
            'type' => 'MX',
            'name' => '@',
            'data' => 'mail.example.net.',
            'ttl' => 300,
            'priority' => 10,
        ], $t->last()['json']);

        $p->pubCreateOne('example.com', 'example.com', 'TXT', 'mail._domainkey.example.com', 'v=DKIM1; p=X', null, 10);
        $this->assertSame([
            'type' => 'TXT',
            'name' => 'mail._domainkey',
            'data' => 'v=DKIM1; p=X',
            'ttl' => 30,
        ], $t->last()['json'], 'TTL is floored at 30');
    }

    public function testFetchRrsetFiltersWrongTypeAndRelativeNameMismatch(): void
    {
        $t = new CapturingDnsTransport(static fn (): array => [
            'status' => 200,
            'body' => [
                'domain_records' => [
                    ['id' => 1, 'type' => 'TXT', 'name' => '@', 'data' => '"hello"', 'ttl' => 60],
                    ['id' => 2, 'type' => 'A', 'name' => '@', 'data' => '192.0.2.1', 'ttl' => 60],
                    ['id' => 3, 'type' => 'TXT', 'name' => 'www', 'data' => 'other', 'ttl' => 60],
                    ['id' => 4, 'type' => 'MX', 'name' => '@', 'data' => 'Mail.Example.NET.', 'priority' => 5, 'ttl' => 120],
                ],
            ],
        ]);
        $p = new DigitalOceanFormatHarness('tok', $t);

        $txt = $p->pubFetchRrset('example.com', 'example.com', 'TXT', 'example.com');
        $this->assertSame([['content' => 'hello', 'priority' => null, 'id' => '1']], $txt['records']);

        $mx = $p->pubFetchRrset('example.com', 'example.com', 'MX', 'example.com');
        $this->assertSame([['content' => 'mail.example.net', 'priority' => 5, 'id' => '4']], $mx['records']);
        $this->assertSame(120, $mx['ttl']);
    }

    public function testFetchZonesStopsWhenNoNextLink(): void
    {
        $hits = 0;
        $t = new CapturingDnsTransport(static function () use (&$hits): array {
            ++$hits;

            return [
                'status' => 200,
                'body' => [
                    'domains' => [['name' => 'example.com'], ['nope' => true]],
                    'links' => ['pages' => []],
                ],
            ];
        });
        $p = new DigitalOceanFormatHarness('tok', $t);
        $this->assertSame([['id' => 'example.com', 'name' => 'example.com']], $p->pubFetchZones());
        $this->assertSame(1, $hits);
    }

    public function testDeleteOneUsesNumericRecordPath(): void
    {
        $t = new CapturingDnsTransport(static fn (): array => ['status' => 204, 'body' => null]);
        $p = new DigitalOceanFormatHarness('tok', $t);
        $p->pubDeleteOne('example.com', 'example.com', '42');
        $this->assertStringEndsWith('/domains/example.com/records/42', $t->last()['url']);
    }
}

final class DigitalOceanFormatHarness extends DigitalOceanDnsProvider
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
