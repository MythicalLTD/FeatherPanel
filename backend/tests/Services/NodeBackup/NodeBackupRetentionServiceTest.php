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

namespace App\Tests\Services\NodeBackup;

use PHPUnit\Framework\TestCase;
use App\Services\NodeBackup\NodeBackupRetentionService;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Pure retention cutoff / path / mtime math (remote delete skipped).
 */
class NodeBackupRetentionServiceTest extends TestCase
{
    public function testRetentionCutoffDisabledWhenDaysNonPositive(): void
    {
        $this->assertNull(NodeBackupRetentionService::retentionCutoffUnix(0));
        $this->assertNull(NodeBackupRetentionService::retentionCutoffUnix(-1));
    }

    public function testRetentionCutoffUsesDaySeconds(): void
    {
        $now = 1_700_000_000;
        $this->assertSame($now - (90 * 86400), NodeBackupRetentionService::retentionCutoffUnix(90, $now));
        $this->assertSame($now - 86400, NodeBackupRetentionService::retentionCutoffUnix(1, $now));
    }

    public function testPurgePolicyDestinationsShortCircuitsWhenRetentionDisabled(): void
    {
        $svc = new NodeBackupRetentionService();
        $this->assertSame(
            ['deleted' => 0, 'errors' => []],
            $svc->purgePolicyDestinations(['retention_days' => 0, 'id' => 1, 'primary_destination_id' => 9])
        );
    }

    public function testResolveObjectMtimePrefersStoredThenFilename(): void
    {
        $this->assertSame(12345, NodeBackupRetentionService::resolveObjectMtime([
            'mtime' => 12345,
            'path' => 'wings/n/backup_20200101_000000.tar.zst',
        ]));

        $parsed = NodeBackupRetentionService::resolveObjectMtime([
            'mtime' => 0,
            'path' => 'wings/node-uuid/backup_20240115_120000.tar.zst',
        ]);
        $expected = (new \DateTimeImmutable('2024-01-15 12:00:00', new \DateTimeZone('UTC')))->getTimestamp();
        $this->assertSame($expected, $parsed);

        $this->assertSame(0, NodeBackupRetentionService::resolveObjectMtime([
            'path' => 'wings/node/no-stamp.tar.zst',
        ]));
    }

    /**
     * @return iterable<string, array{string, list<string>|null, bool}>
     */
    public static function pathCases(): iterable
    {
        yield 'empty' => ['', null, false];
        yield 'no wings prefix content' => ['other/path', null, false];
        yield 'any node when filter null' => ['wings/abc/file.tar', null, true];
        yield 'allowed match' => ['wings/abc/file.tar', ['abc', 'def'], true];
        yield 'allowed miss' => ['wings/zzz/file.tar', ['abc'], false];
        yield 'prefix only' => ['wings/', ['abc'], false];
    }

    /**
     * @param list<string>|null $allowed
     */
    #[DataProvider('pathCases')]
    public function testPathEligibleForPurge(string $path, ?array $allowed, bool $expected): void
    {
        $this->assertSame($expected, NodeBackupRetentionService::pathEligibleForPurge($path, $allowed));
    }

    public function testShouldPurgeObject(): void
    {
        $cutoff = 1_700_000_000;
        $old = $cutoff - 10;
        $this->assertTrue(NodeBackupRetentionService::shouldPurgeObject(
            ['path' => 'wings/n1/x.tar', 'mtime' => $old],
            $cutoff,
            null
        ));
        $this->assertFalse(NodeBackupRetentionService::shouldPurgeObject(
            ['path' => 'wings/n1/x.tar', 'mtime' => $cutoff],
            $cutoff,
            null
        ));
        $this->assertFalse(NodeBackupRetentionService::shouldPurgeObject(
            ['path' => 'wings/other/x.tar', 'mtime' => $old],
            $cutoff,
            ['n1']
        ));
        $this->assertFalse(NodeBackupRetentionService::shouldPurgeObject(
            ['path' => 'wings/n1/x.tar', 'mtime' => 0],
            $cutoff,
            null
        ));
    }
}
