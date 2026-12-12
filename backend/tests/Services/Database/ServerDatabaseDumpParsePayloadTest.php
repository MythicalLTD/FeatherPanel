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

namespace App\Tests\Services\Database;

use PHPUnit\Framework\TestCase;
use App\Services\Database\ServerDatabaseDumpService;

/**
 * Pure schedule backup payload parsing (no Wings / PDO).
 */
class ServerDatabaseDumpParsePayloadTest extends TestCase
{
    public function testEmptyAndBracketLegacyBecomeFiles(): void
    {
        $empty = ServerDatabaseDumpService::parseBackupPayload('');
        $this->assertSame('files', $empty['type']);
        $this->assertSame('', $empty['ignored_files']);
        $this->assertSame([], $empty['databases']);
        $this->assertSame(ServerDatabaseDumpService::DEFAULT_BACKUP_DIRECTORY, $empty['directory']);
        $this->assertFalse($empty['include_metadata']);

        $brackets = ServerDatabaseDumpService::parseBackupPayload('[]');
        $this->assertSame('files', $brackets['type']);
        $this->assertSame('[]', $brackets['ignored_files']);
    }

    public function testPlainIgnoreStringIsFiles(): void
    {
        $parsed = ServerDatabaseDumpService::parseBackupPayload('*.log,cache/');
        $this->assertSame('files', $parsed['type']);
        $this->assertSame('*.log,cache/', $parsed['ignored_files']);
    }

    public function testFilesJson(): void
    {
        $parsed = ServerDatabaseDumpService::parseBackupPayload(json_encode([
            'type' => 'files',
            'ignored_files' => ['a.log', 'b.tmp'],
        ]));
        $this->assertSame('files', $parsed['type']);
        $this->assertSame('a.log,b.tmp', $parsed['ignored_files']);
        $this->assertSame([], $parsed['databases']);
    }

    public function testLegacyDatabaseIdPayload(): void
    {
        $parsed = ServerDatabaseDumpService::parseBackupPayload(json_encode([
            'database_id' => 7,
            'path' => '/database-backups/old.sql',
        ]));
        $this->assertSame('database', $parsed['type']);
        $this->assertSame([7], $parsed['databases']);
        $this->assertSame(ServerDatabaseDumpService::DEFAULT_BACKUP_DIRECTORY, $parsed['directory']);
    }

    public function testLegacyDatabaseIdWithDirectoryPath(): void
    {
        $parsed = ServerDatabaseDumpService::parseBackupPayload(json_encode([
            'database_id' => 3,
            'path' => '/custom/db-dumps',
        ]));
        $this->assertSame([3], $parsed['databases']);
        $this->assertSame('/custom/db-dumps', $parsed['directory']);
    }

    public function testLegacyDatabaseIdMustBePositive(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ServerDatabaseDumpService::parseBackupPayload(json_encode(['database_id' => 0]));
    }

    public function testDatabaseTypeWithAllAndStar(): void
    {
        foreach (['all', '*', true] as $databases) {
            $parsed = ServerDatabaseDumpService::parseBackupPayload(json_encode([
                'type' => 'database',
                'databases' => $databases,
                'directory' => '/dumps',
            ]));
            $this->assertSame('all', $parsed['databases']);
            $this->assertSame('/dumps', $parsed['directory']);
        }
    }

    public function testDatabaseTypeWithIdListDedupes(): void
    {
        $parsed = ServerDatabaseDumpService::parseBackupPayload(json_encode([
            'type' => 'Database',
            'databases' => [1, 2, 2, 0, -1],
            'directory' => '',
        ]));
        $this->assertSame('database', $parsed['type']);
        $this->assertSame([1, 2], $parsed['databases']);
        $this->assertSame(ServerDatabaseDumpService::DEFAULT_BACKUP_DIRECTORY, $parsed['directory']);
    }

    public function testDatabaseTypeRejectsEmptyIdList(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Select at least one database');
        ServerDatabaseDumpService::parseBackupPayload(json_encode([
            'type' => 'database',
            'databases' => [0, -5],
        ]));
    }

    public function testDatabaseTypeRejectsSqlFileAsDirectory(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('directory must be a folder path');
        ServerDatabaseDumpService::parseBackupPayload(json_encode([
            'type' => 'database',
            'databases' => 'all',
            'directory' => '/x/dump.sql',
        ]));
    }

    public function testFullTypeDefaultsMetadataTrueAndDatabasesAll(): void
    {
        $parsed = ServerDatabaseDumpService::parseBackupPayload(json_encode([
            'type' => 'full',
            'ignored_files' => '',
            'include_encrypted' => true,
            'include_activities' => 1,
        ]));
        $this->assertSame('full', $parsed['type']);
        $this->assertSame('all', $parsed['databases']);
        $this->assertTrue($parsed['include_metadata']);
        $this->assertTrue($parsed['include_encrypted']);
        $this->assertTrue($parsed['include_activities']);
    }

    public function testFullTypeCanDisableMetadata(): void
    {
        $parsed = ServerDatabaseDumpService::parseBackupPayload(json_encode([
            'type' => 'full',
            'include_metadata' => false,
        ]));
        $this->assertFalse($parsed['include_metadata']);
    }

    public function testInvalidTypeRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ServerDatabaseDumpService::parseBackupPayload(json_encode(['type' => 'incremental']));
    }

    public function testDatabaseTypeRequiresDatabasesKey(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('databases must be "all"');
        ServerDatabaseDumpService::parseBackupPayload(json_encode(['type' => 'database']));
    }
}
