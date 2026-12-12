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
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Pure path / directory helpers for scheduled DB dumps.
 */
class ServerDatabaseDumpPathHelpersTest extends TestCase
{
    public function testDefaultAndLegacyDirectoryConstants(): void
    {
        $this->assertSame('/.featherpanel-database-backups', ServerDatabaseDumpService::DEFAULT_BACKUP_DIRECTORY);
        $this->assertSame('/database-backups', ServerDatabaseDumpService::LEGACY_BACKUP_DIRECTORY);
        $this->assertSame(10000, ServerDatabaseDumpService::DEFAULT_MAX_ROWS_PER_TABLE);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function normalizePathCases(): iterable
    {
        yield 'leading slash' => ['backups/db', '/backups/db'];
        yield 'backslash' => ['\\a\\b', '/a/b'];
        yield 'dot segments' => ['/a/./b', '/a/b'];
        yield 'trailing slash collapsed' => ['/a/b/', '/a/b'];
        yield 'already absolute' => ['/.featherpanel-database-backups', '/.featherpanel-database-backups'];
    }

    #[DataProvider('normalizePathCases')]
    public function testNormalizeServerPath(string $input, string $expected): void
    {
        $this->assertSame($expected, ServerDatabaseDumpService::normalizeServerPath($input));
    }

    public function testNormalizeServerPathRejectsEmptyAndNullByte(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ServerDatabaseDumpService::normalizeServerPath('  ');
    }

    public function testNormalizeServerPathRejectsTraversal(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Path must not contain ".." segments');
        ServerDatabaseDumpService::normalizeServerPath('/a/../b');
    }

    public function testNormalizeServerPathRejectsNullByte(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ServerDatabaseDumpService::normalizeServerPath("/ok\0evil");
    }

    public function testNormalizeDumpDirectoryRemapsLegacy(): void
    {
        $this->assertSame(
            ServerDatabaseDumpService::DEFAULT_BACKUP_DIRECTORY,
            ServerDatabaseDumpService::normalizeDumpDirectory(ServerDatabaseDumpService::LEGACY_BACKUP_DIRECTORY)
        );
        $this->assertSame(
            '/custom/dumps',
            ServerDatabaseDumpService::normalizeDumpDirectory('custom/dumps')
        );
    }

    public function testDumpPathInDirectorySanitizesNameAndTimestamp(): void
    {
        $path = ServerDatabaseDumpService::dumpPathInDirectory('/.featherpanel-database-backups', 'my db!name');
        $this->assertMatchesRegularExpression(
            '#^/\.featherpanel-database-backups/my_db_name_\d{4}-\d{2}-\d{2}_\d{2}-\d{2}-\d{2}\.sql$#',
            $path
        );
    }

    public function testDefaultBackupPathUsesDefaultDirectory(): void
    {
        $path = ServerDatabaseDumpService::defaultBackupPath('alpha');
        $this->assertStringStartsWith(ServerDatabaseDumpService::DEFAULT_BACKUP_DIRECTORY . '/alpha_', $path);
        $this->assertStringEndsWith('.sql', $path);
    }
}
