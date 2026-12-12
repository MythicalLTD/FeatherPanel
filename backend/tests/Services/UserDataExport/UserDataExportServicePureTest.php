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

use ReflectionMethod;
use PHPUnit\Framework\TestCase;
use App\Services\UserDataExport\UserDataExportService;

class UserDataExportServicePureTest extends TestCase
{
    private UserDataExportService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new UserDataExportService();
    }

    private function invoke(string $method, mixed ...$args): mixed
    {
        $ref = new ReflectionMethod(UserDataExportService::class, $method);

        return $ref->invoke($this->service, ...$args);
    }

    public function testIsSafeArchivePath(): void
    {
        $this->assertTrue($this->invoke('isSafeArchivePath', 'files/server.properties'));
        $this->assertFalse($this->invoke('isSafeArchivePath', '/etc/passwd'));
        $this->assertFalse($this->invoke('isSafeArchivePath', '../escape.txt'));
        $this->assertFalse($this->invoke('isSafeArchivePath', '..'));
        $this->assertFalse($this->invoke('isSafeArchivePath', 'a/../../b'));
    }

    public function testBuildOrderByClause(): void
    {
        $this->assertSame(' ORDER BY `id` ASC', $this->invoke('buildOrderByClause', ['name', 'id']));
        $this->assertSame(' ORDER BY `created_at` ASC', $this->invoke('buildOrderByClause', ['created_at', 'name']));
        $this->assertSame('', $this->invoke('buildOrderByClause', ['name']));
    }

    public function testIsSecretColumnAndSecretMetadata(): void
    {
        $this->assertTrue($this->invoke('isSecretColumn', 'password'));
        $this->assertTrue($this->invoke('isSecretColumn', 'api_key_hash'));
        $this->assertFalse($this->invoke('isSecretColumn', 'username'));

        $empty = $this->invoke('secretMetadata', null);
        $this->assertSame(['present' => false, 'length' => 0], $empty);

        $meta = $this->invoke('secretMetadata', 'hunter2');
        $this->assertTrue($meta['present']);
        $this->assertTrue($meta['redacted']);
        $this->assertSame(7, $meta['length']);
        $this->assertSame(hash('sha256', 'hunter2'), $meta['sha256']);
    }

    public function testSanitizeRowsRedactsSecrets(): void
    {
        $rows = $this->invoke('sanitizeRows', [
            ['username' => 'ada', 'password' => 'secret', 'email' => 'a@x'],
        ]);

        $this->assertSame('ada', $rows[0]['username']);
        $this->assertSame('a@x', $rows[0]['email']);
        $this->assertIsArray($rows[0]['password']);
        $this->assertTrue($rows[0]['password']['redacted']);
    }

    public function testUniqueIntsNormalizePathSanitizeSegmentQuote(): void
    {
        $this->assertSame([1, 2], $this->invoke('uniqueInts', [1, '2', 0, -3, 1, 'x']));
        $this->assertSame('/a/b', $this->invoke('normalizePath', '/a/./b/../b'));
        $this->assertSame('safe_name.zip', $this->invoke('sanitizePathSegment', 'safe/name.zip'));
        $this->assertSame('___', $this->invoke('sanitizePathSegment', '!!!'));
        $this->assertSame('export', $this->invoke('sanitizePathSegment', ''));
        $this->assertSame('`col``name`', $this->invoke('quoteMysqlIdentifier', 'col`name'));
    }
}
