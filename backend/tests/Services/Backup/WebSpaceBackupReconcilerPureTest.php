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

use PHPUnit\Framework\TestCase;
use App\Services\Backup\WebSpaceBackupReconciler;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Pure completed-archive predicate (WebSpaceBackup / PDO sync skipped).
 */
class WebSpaceBackupReconcilerPureTest extends TestCase
{
    private const UUID = '71281b01-8c95-4fac-9f58-6d68aac179d7';

    /**
     * @return iterable<string, array{array<string, mixed>, bool}>
     */
    public static function archiveCases(): iterable
    {
        yield 'legacy no status' => [['uuid' => self::UUID, 'bytes' => 123], true];
        yield 'completed' => [['uuid' => self::UUID, 'bytes' => 1, 'status' => 'completed'], true];
        yield 'successful alias' => [['uuid' => self::UUID, 'bytes' => 99, 'status' => 'successful'], true];
        yield 'uppercase uuid' => [['uuid' => strtoupper(self::UUID), 'bytes' => 10], true];
        yield 'numeric string bytes' => [['uuid' => self::UUID, 'bytes' => '2048'], true];

        yield 'pending' => [['uuid' => self::UUID, 'bytes' => 123, 'status' => 'pending'], false];
        yield 'failed' => [['uuid' => self::UUID, 'bytes' => 123, 'status' => 'failed'], false];
        yield 'creating' => [['uuid' => self::UUID, 'bytes' => 123, 'status' => 'creating'], false];
        yield 'zero bytes' => [['uuid' => self::UUID, 'bytes' => 0], false];
        yield 'negative bytes' => [['uuid' => self::UUID, 'bytes' => -1], false];
        yield 'missing bytes' => [['uuid' => self::UUID], false];
        yield 'non numeric bytes' => [['uuid' => self::UUID, 'bytes' => 'big'], false];
        yield 'missing uuid' => [['bytes' => 123], false];
        yield 'path traversal uuid' => [['uuid' => '../bad', 'bytes' => 123], false];
        yield 'short uuid' => [['uuid' => '71281b01-8c95-4fac-9f58', 'bytes' => 123], false];
        yield 'non string uuid' => [['uuid' => 12345, 'bytes' => 123], false];
    }

    /**
     * @param array<string, mixed> $archive
     */
    #[DataProvider('archiveCases')]
    public function testIsCompletedArchive(array $archive, bool $expected): void
    {
        $this->assertSame($expected, WebSpaceBackupReconciler::isCompletedArchive($archive));
    }

    public function testMarkFailedOnlyTouchesOwnedInProgressRows(): void
    {
        $db = new \PDO('sqlite::memory:');
        $db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $db->exec('CREATE TABLE featherpanel_webspace_backups (uuid TEXT, webspace_id INTEGER, status TEXT, completed_at TEXT)');
        $db->exec("INSERT INTO featherpanel_webspace_backups VALUES
            ('a', 1, 'pending', NULL),
            ('b', 1, 'running', NULL),
            ('c', 1, 'creating', NULL),
            ('d', 1, 'completed', '2026-01-01'),
            ('e', 2, 'pending', NULL)");

        WebSpaceBackupReconciler::markFailed($db, 1, 'a');
        WebSpaceBackupReconciler::markFailed($db, 1, 'b');
        WebSpaceBackupReconciler::markFailed($db, 1, 'c');
        WebSpaceBackupReconciler::markFailed($db, 1, 'd');
        WebSpaceBackupReconciler::markFailed($db, 1, 'e');

        $rows = $db->query('SELECT uuid, status FROM featherpanel_webspace_backups ORDER BY uuid')->fetchAll(\PDO::FETCH_KEY_PAIR);
        $this->assertSame([
            'a' => 'failed',
            'b' => 'failed',
            'c' => 'failed',
            'd' => 'completed',
            'e' => 'pending',
        ], $rows);
    }
}
