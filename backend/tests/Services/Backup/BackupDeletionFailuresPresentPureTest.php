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

namespace App\Tests\Services\Backup;

use ReflectionMethod;
use PHPUnit\Framework\TestCase;
use App\Services\Backup\BackupDeletionFailures;

/**
 * Pure present() shaping + list filter SQL (no PDO).
 */
class BackupDeletionFailuresPresentPureTest extends TestCase
{
    public function testBatchConstants(): void
    {
        $this->assertSame(1000, BackupDeletionFailures::MAX_ERROR_LENGTH);
        $this->assertSame(200, BackupDeletionFailures::MAX_BATCH);
    }

    public function testPresentShapesAttachedBackup(): void
    {
        $out = BackupDeletionFailures::present([
            'uuid' => 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee',
            'name' => 'nightly',
            'disk' => 'wings',
            'bytes' => '4096',
            'is_locked' => 1,
            'server_id' => 12,
            'server_name' => 'Alpha',
            'server_uuid_short' => 'abcd1234',
            'source_server_name' => null,
            'node_id' => 3,
            'node_name' => 'node-a',
            'delete_error' => 'timeout',
            'delete_attempts' => '2',
            'delete_failed_at' => '2026-01-01 00:00:00',
            'created_at' => '2025-12-01 00:00:00',
        ]);

        $this->assertSame('aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee', $out['uuid']);
        $this->assertSame('nightly', $out['name']);
        $this->assertSame('wings', $out['disk']);
        $this->assertSame(4096, $out['bytes']);
        $this->assertTrue($out['is_locked']);
        $this->assertFalse($out['kept']);
        $this->assertSame(['id' => 12, 'name' => 'Alpha', 'uuid_short' => 'abcd1234'], $out['server']);
        $this->assertSame(['id' => 3, 'name' => 'node-a'], $out['node']);
        $this->assertSame('timeout', $out['error']);
        $this->assertSame(2, $out['attempts']);
        $this->assertSame('2026-01-01 00:00:00', $out['last_tried_at']);
    }

    public function testPresentMarksKeptWhenServerIdEmpty(): void
    {
        $out = BackupDeletionFailures::present([
            'uuid' => 'u',
            'name' => 'kept',
            'server_id' => null,
            'node_id' => null,
        ]);

        $this->assertTrue($out['kept']);
        $this->assertNull($out['server']);
        $this->assertNull($out['node']);
        $this->assertFalse($out['is_locked']);
        $this->assertSame(0, $out['bytes']);
        $this->assertSame(0, $out['attempts']);
        $this->assertSame('', $out['disk']);
    }

    public function testWhereClauseBaseAndNodeFilterViaReflection(): void
    {
        $m = new ReflectionMethod(BackupDeletionFailures::class, 'whereClause');

        [$where, $params] = $m->invoke(null, null, '');
        $this->assertStringContainsString('delete_failed_at IS NOT NULL', $where);
        $this->assertSame([], $params);
        $this->assertStringNotContainsString('IN (', $where);

        [$whereNodes, $paramsNodes] = $m->invoke(null, [7, 9], '  ');
        $this->assertStringContainsString('IN (:node0,:node1)', $whereNodes);
        $this->assertSame(['node0' => 7, 'node1' => 9], $paramsNodes);
    }

    public function testWhereClauseSearchEscapesLikePatternViaReflection(): void
    {
        $m = new ReflectionMethod(BackupDeletionFailures::class, 'whereClause');
        [$where, $params] = $m->invoke(null, null, '  alpha  ');

        $this->assertStringContainsString('b.name LIKE :search', $where);
        $this->assertStringContainsString('b.source_server_name LIKE :search', $where);
        $this->assertSame(['search' => '%alpha%'], $params);
    }
}
