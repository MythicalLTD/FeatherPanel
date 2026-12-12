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

namespace App\Tests\Services\UserDataExport;

use ReflectionClass;
use ReflectionMethod;
use PHPUnit\Framework\TestCase;
use App\Services\UserDataExport\UserDataExportService;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Pure path / archive / SQL identifier helpers (no DB or filesystem deletes).
 */
class UserDataExportPathHelpersPureTest extends TestCase
{
    private UserDataExportService $service;

    protected function setUp(): void
    {
        $this->service = (new ReflectionClass(UserDataExportService::class))->newInstanceWithoutConstructor();
    }

    private function invoke(string $method, mixed ...$args): mixed
    {
        return (new ReflectionMethod(UserDataExportService::class, $method))->invoke($this->service, ...$args);
    }

    public function testSanitizePathSegment(): void
    {
        $this->assertSame('export-uuid_1', $this->invoke('sanitizePathSegment', 'export-uuid_1'));
        $this->assertSame('a_b_c', $this->invoke('sanitizePathSegment', 'a/b\\c'));
        $this->assertSame('file.name.tar.gz', $this->invoke('sanitizePathSegment', 'file.name.tar.gz'));
        $this->assertSame('___', $this->invoke('sanitizePathSegment', '@@@'));
        $this->assertSame('export', $this->invoke('sanitizePathSegment', ''));
        $this->assertSame('hello_world', $this->invoke('sanitizePathSegment', 'hello world'));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function archivePathCases(): iterable
    {
        yield 'relative file' => ['files/config.yml', true];
        yield 'nested' => ['a/b/c.txt', true];
        yield 'absolute' => ['/etc/passwd', false];
        yield 'parent traversal' => ['../secret', false];
        yield 'mid traversal' => ['foo/../bar', false];
        yield 'windows parent' => ['..\\secret', false];
        yield 'dotdot alone' => ['..', false];
    }

    #[DataProvider('archivePathCases')]
    public function testIsSafeArchivePath(string $path, bool $expected): void
    {
        $this->assertSame($expected, $this->invoke('isSafeArchivePath', $path));
    }

    public function testNormalizePath(): void
    {
        $this->assertSame('/a/b', $this->invoke('normalizePath', '/a/./b/../b'));
        $this->assertSame('/var/www', $this->invoke('normalizePath', '/var/www/feather/../'));
        $this->assertSame('relative/path', $this->invoke('normalizePath', 'relative/./path/../path'));
        $this->assertSame('/', $this->invoke('normalizePath', '/'));
    }

    public function testUniqueIntsFiltersAndDedupes(): void
    {
        $this->assertSame(
            [1, 2, 5],
            $this->invoke('uniqueInts', [1, '2', 2, 0, -3, '5', null, ''])
        );
        $this->assertSame([], $this->invoke('uniqueInts', [0, -1, 'x']));
    }

    public function testQuoteMysqlIdentifierEscapesBackticks(): void
    {
        $this->assertSame('`users`', $this->invoke('quoteMysqlIdentifier', 'users'));
        $this->assertSame('`weird``name`', $this->invoke('quoteMysqlIdentifier', 'weird`name'));
    }

    public function testBuildOrderByClause(): void
    {
        $this->assertSame(' ORDER BY `id` ASC', $this->invoke('buildOrderByClause', ['id', 'name']));
        $this->assertSame(' ORDER BY `created_at` ASC', $this->invoke('buildOrderByClause', ['name', 'created_at']));
        $this->assertSame('', $this->invoke('buildOrderByClause', ['name', 'email']));
        $this->assertSame('', $this->invoke('buildOrderByClause', []));
    }
}
