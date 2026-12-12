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
use App\Services\Dns\Providers\AbstractApiDnsProvider;
use App\Tests\Services\Dns\Support\CapturingDnsTransport;

/**
 * AbstractApiDnsProvider public helpers / seams beyond the low-level text helpers.
 */
class AbstractDnsProviderPublicSurfaceTest extends TestCase
{
    public function testUpdateAndDeleteRecordAreUnsupported(): void
    {
        $p = new SurfaceDnsProviderDouble();
        try {
            $p->updateRecord('z', 'r', []);
            $this->fail('update');
        } catch (\BadMethodCallException $e) {
            $this->assertStringContainsString('single records', $e->getMessage());
        }
        $this->expectException(\BadMethodCallException::class);
        $p->deleteRecord('z', 'r');
    }

    public function testListRecordsMapsNormalizedSet(): void
    {
        $p = new SurfaceDnsProviderDouble(rrsets: [
            'example.com|TXT|example.com' => [
                'ttl' => 120,
                'records' => [
                    ['content' => 'v=spf1 ~all', 'priority' => null, 'id' => 'a'],
                    ['content' => 'other=1', 'priority' => null, 'id' => 'b'],
                ],
            ],
        ], zones: [['id' => 'z1', 'name' => 'example.com']]);

        $out = $p->listRecords('z1', 'txt', 'Example.com.', 3, 50);
        $this->assertSame(1, $out['page']);
        $this->assertSame(50, $out['per_page']);
        $this->assertSame(2, $out['total_count']);
        $this->assertSame([
            [
                'id' => 'a',
                'type' => 'TXT',
                'name' => 'example.com',
                'content' => 'v=spf1 ~all',
                'priority' => null,
                'ttl' => 120,
            ],
            [
                'id' => 'b',
                'type' => 'TXT',
                'name' => 'example.com',
                'content' => 'other=1',
                'priority' => null,
                'ttl' => 120,
            ],
        ], $out['records']);
    }

    public function testFindZoneForDomainRejectsLabelSuffixCollisions(): void
    {
        $p = new SurfaceDnsProviderDouble(zones: [
            ['id' => '1', 'name' => 'example.com'],
            ['id' => '2', 'name' => 'ample.com'],
        ]);
        $this->assertSame('example.com', $p->findZoneForDomain('www.example.com')['name']);
        $this->assertNull($p->findZoneForDomain('notexample.com'));
        $this->assertSame('ample.com', $p->findZoneForDomain('mail.ample.com')['name']);
        $this->assertNull($p->findZoneForDomain(''));
    }

    public function testDryRunUpsertWritesNothingThroughTransport(): void
    {
        $t = new CapturingDnsTransport();
        $p = new SurfaceDnsProviderDouble(
            zones: [['id' => 'z1', 'name' => 'example.com']],
            transport: $t,
        );
        $p->setDryRun(true);
        $r = $p->upsertMxRecord('z1', 'example.com', 'mail.example.net', 10);
        $this->assertTrue($r['ok']);
        $this->assertSame('would_create', $r['action']);
        $this->assertSame([], $t->calls, 'dry-run must not call the transport for the write');
    }

    public function testUpsertARecordPicksAaaaForIpv6(): void
    {
        $stored = [];
        $p = new SurfaceDnsProviderDouble(
            zones: [['id' => 'z1', 'name' => 'example.com']],
            onStore: static function (string $type, string $fqdn, array $desired) use (&$stored): void {
                $stored[] = [$type, $fqdn, $desired];
            },
        );
        $r = $p->upsertARecord('z1', 'www.example.com', '2001:db8::1');
        $this->assertTrue($r['ok']);
        $this->assertSame('AAAA', $stored[0][0]);
        $this->assertSame('2001:db8::1', $stored[0][2][0]['content']);
    }

    public function testCreateTxtRecordOverwritesSameTagAndFloorsTtl(): void
    {
        $ttls = [];
        $p = new SurfaceDnsProviderDouble(
            zones: [['id' => 'z1', 'name' => 'example.com']],
            rrsets: [
                'example.com|TXT|mail._domainkey.example.com' => [
                    'ttl' => 120,
                    'records' => [
                        ['content' => 'v=DKIM1; k=rsa; p=OLD', 'priority' => null, 'id' => '1'],
                        ['content' => 'google-site-verification=abc', 'priority' => null, 'id' => '2'],
                    ],
                ],
            ],
            onStore: static function (string $type, string $fqdn, array $desired, int $ttl) use (&$ttls): void {
                $ttls[] = [$desired, $ttl];
            },
        );
        $r = $p->createTxtRecord('z1', 'mail._domainkey.example.com', 'v=DKIM1; k=rsa; p=NEW', 30);
        $this->assertTrue($r['ok']);
        $this->assertSame('updated', $r['action']);
        $this->assertEqualsCanonicalizing(
            [
                ['content' => 'v=DKIM1; k=rsa; p=NEW', 'priority' => null],
                ['content' => 'google-site-verification=abc', 'priority' => null],
            ],
            $ttls[0][0]
        );
        $this->assertSame(60, $ttls[0][1], 'createTxtRecord floors TTL at 60');
    }

    public function testTxtTagDataProviderEdges(): void
    {
        $this->assertSame('spf1', AbstractApiDnsProvider::txtTag("\tv=SpF1 include:_spf"));
        $this->assertNull(AbstractApiDnsProvider::txtTag('v='));
        $this->assertSame('dkim1', AbstractApiDnsProvider::txtTag('p=ABCD;'));
        // A bare p= tag after another key still counts as DKIM (RFC 6376).
        $this->assertSame('dkim1', AbstractApiDnsProvider::txtTag('prefix=1; p=ABCD'));
    }
}

/**
 * @phpstan-type Rrset array{ttl: ?int, records: list<array{content: string, priority: ?int, id: ?string}>}
 */
final class SurfaceDnsProviderDouble extends AbstractApiDnsProvider
{
    /** @var array<string, Rrset> */
    private array $rrsets;

    /** @var list<array{id: string, name: string}> */
    private array $zoneRows;

    /** @var (callable(string, string, list<array{content: string, priority: ?int}>, int): void)|null */
    private $onStore;

    /**
     * @param list<array{id: string, name: string}> $zones
     * @param array<string, Rrset> $rrsets
     * @param (callable(string, string, list<array{content: string, priority: ?int}>, int): void)|null $onStore
     * @param (callable(string, string, array<string, string>, ?array<mixed>): array{status: int, body: mixed})|null $transport
     */
    public function __construct(
        array $zones = [],
        array $rrsets = [],
        ?callable $onStore = null,
        ?callable $transport = null,
    ) {
        parent::__construct('surface-token', $transport ?? new CapturingDnsTransport());
        $this->zoneRows = $zones;
        $this->rrsets = $rrsets;
        $this->onStore = $onStore;
    }

    public static function id(): string
    {
        return 'surface-test';
    }

    public static function label(): string
    {
        return 'Surface Test';
    }

    public static function help(): string
    {
        return 'test double for abstract public surface';
    }

    protected function authHeaders(): array
    {
        return [];
    }

    protected function fetchZones(): array
    {
        return $this->zoneRows;
    }

    protected function fetchRrset(string $zoneId, string $zoneName, string $type, string $fqdn): array
    {
        return $this->rrsets["$zoneName|$type|$fqdn"] ?? ['ttl' => null, 'records' => []];
    }

    protected function storeRrset(string $zoneId, string $zoneName, string $type, string $fqdn, array $desired, int $ttl, array $existing): void
    {
        if ($this->onStore !== null) {
            ($this->onStore)($type, $fqdn, $desired, $ttl);
        }
        $this->rrsets["$zoneName|$type|$fqdn"] = [
            'ttl' => $ttl,
            'records' => array_map(
                static fn (array $r): array => [
                    'content' => $r['content'],
                    'priority' => $r['priority'],
                    'id' => 'n' . substr(md5($r['content']), 0, 6),
                ],
                $desired,
            ),
        ];
    }
}
