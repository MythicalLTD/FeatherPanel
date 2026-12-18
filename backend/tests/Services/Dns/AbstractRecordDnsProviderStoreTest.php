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

use PHPUnit\Framework\TestCase;
use App\Services\Dns\Providers\AbstractRecordDnsProvider;

/**
 * storeRrset create-then-delete ordering without HTTP.
 */
class AbstractRecordDnsProviderStoreTest extends TestCase
{
    public function testCreatesMissingThenDeletesSurplus(): void
    {
        $p = new RecordDnsProviderDouble();
        $existing = [
            'ttl' => 300,
            'records' => [
                ['id' => 'keep', 'content' => 'mail.example.net', 'priority' => 10],
                ['id' => 'drop', 'content' => 'old.example.net', 'priority' => 20],
            ],
        ];
        $desired = [
            ['content' => 'mail.example.net', 'priority' => 10],
            ['content' => 'backup.example.net', 'priority' => 30],
        ];

        $p->pubStore('z', 'example.com', 'MX', 'example.com', $desired, 300, $existing);

        $this->assertSame(
            [['z', 'example.com', 'MX', 'example.com', 'backup.example.net', 30, 300]],
            $p->created
        );
        $this->assertSame([['z', 'example.com', 'drop']], $p->deleted);
    }

    public function testEmptyDesiredDeletesAll(): void
    {
        $p = new RecordDnsProviderDouble();
        $p->pubStore('z', 'example.com', 'TXT', 'example.com', [], 300, [
            'ttl' => 300,
            'records' => [
                ['id' => 'a', 'content' => 'one', 'priority' => null],
                ['id' => 'b', 'content' => 'two', 'priority' => null],
            ],
        ]);
        $this->assertSame([], $p->created);
        $this->assertSame([
            ['z', 'example.com', 'a'],
            ['z', 'example.com', 'b'],
        ], $p->deleted);
    }

    public function testMatchingRecordsAreLeftAlone(): void
    {
        $p = new RecordDnsProviderDouble();
        $p->pubStore('z', 'example.com', 'A', 'www.example.com', [
            ['content' => '192.0.2.1', 'priority' => null],
        ], 300, [
            'ttl' => 300,
            'records' => [
                ['id' => 'r1', 'content' => '192.0.2.1', 'priority' => null],
            ],
        ]);
        $this->assertSame([], $p->created);
        $this->assertSame([], $p->deleted);
    }

    public function testSkipsDeleteWhenRecordIdEmpty(): void
    {
        $p = new RecordDnsProviderDouble();
        $p->pubStore('z', 'example.com', 'TXT', 'example.com', [], 300, [
            'ttl' => 300,
            'records' => [
                ['id' => '', 'content' => 'orphan', 'priority' => null],
            ],
        ]);
        $this->assertSame([], $p->deleted);
    }
}

final class RecordDnsProviderDouble extends AbstractRecordDnsProvider
{
    /** @var list<array{0: string, 1: string, 2: string, 3: string, 4: string, 5: ?int, 6: int}> */
    public array $created = [];

    /** @var list<array{0: string, 1: string, 2: string}> */
    public array $deleted = [];

    public function __construct()
    {
        parent::__construct('tok', static fn (): array => ['status' => 200, 'body' => []]);
    }

    public static function id(): string
    {
        return 'record-test';
    }

    public static function label(): string
    {
        return 'Record Test';
    }

    public static function help(): string
    {
        return 'test double';
    }

    /**
     * @param list<array{content: string, priority: ?int}> $desired
     * @param array{ttl: ?int, records: list<array{content: string, priority: ?int, id: ?string}>} $existing
     */
    public function pubStore(string $zoneId, string $zoneName, string $type, string $fqdn, array $desired, int $ttl, array $existing): void
    {
        $this->storeRrset($zoneId, $zoneName, $type, $fqdn, $desired, $ttl, $existing);
    }

    protected function authHeaders(): array
    {
        return [];
    }

    protected function fetchZones(): array
    {
        return [];
    }

    protected function fetchRrset(string $zoneId, string $zoneName, string $type, string $fqdn): array
    {
        return ['ttl' => 300, 'records' => []];
    }

    protected function createOne(string $zoneId, string $zoneName, string $type, string $fqdn, string $content, ?int $priority, int $ttl): void
    {
        $this->created[] = [$zoneId, $zoneName, $type, $fqdn, $content, $priority, $ttl];
    }

    protected function deleteOne(string $zoneId, string $zoneName, string $recordId): void
    {
        $this->deleted[] = [$zoneId, $zoneName, $recordId];
    }
}
