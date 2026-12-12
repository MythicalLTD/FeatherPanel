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
 * Pure secret-column detection and metadata redaction (no DB / zip I/O).
 */
class UserDataExportSanitizePureTest extends TestCase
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

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function secretColumnCases(): iterable
    {
        yield 'password exact' => ['password', true];
        yield 'remember_token' => ['remember_token', true];
        yield 'two_fa_key' => ['two_fa_key', true];
        yield 'api_key substring' => ['client_api_key', true];
        yield 'TOKEN upper' => ['ACCESS_TOKEN', true];
        yield 'root_password' => ['root_password', true];
        yield 'username safe' => ['username', false];
        yield 'email safe' => ['email', false];
        yield 'uuid safe' => ['uuid', false];
        yield 'first_name safe' => ['first_name', false];
    }

    #[DataProvider('secretColumnCases')]
    public function testIsSecretColumn(string $column, bool $expected): void
    {
        $this->assertSame($expected, $this->invoke('isSecretColumn', $column));
    }

    public function testSecretMetadataEmpty(): void
    {
        $this->assertSame(
            ['present' => false, 'length' => 0],
            $this->invoke('secretMetadata', null)
        );
        $this->assertSame(
            ['present' => false, 'length' => 0],
            $this->invoke('secretMetadata', '')
        );
    }

    public function testSecretMetadataPresentIncludesHashAndLength(): void
    {
        $value = 'super-secret';
        $meta = $this->invoke('secretMetadata', $value);

        $this->assertTrue($meta['present']);
        $this->assertTrue($meta['redacted']);
        $this->assertSame(strlen($value), $meta['length']);
        $this->assertSame(hash('sha256', $value), $meta['sha256']);
        $this->assertArrayNotHasKey('value', $meta);
    }

    public function testSanitizeRowsRedactsSecretsKeepsPlain(): void
    {
        $rows = $this->invoke('sanitizeRows', [
            [
                'username' => 'ada',
                'password' => 'hunter2',
                'email' => 'ada@example.com',
                'api_key' => 'k-123',
                'remember_token' => '',
            ],
        ]);

        $this->assertCount(1, $rows);
        $row = $rows[0];
        $this->assertSame('ada', $row['username']);
        $this->assertSame('ada@example.com', $row['email']);
        $this->assertTrue($row['password']['present']);
        $this->assertSame(7, $row['password']['length']);
        $this->assertTrue($row['api_key']['redacted']);
        $this->assertFalse($row['remember_token']['present']);
        $this->assertSame(0, $row['remember_token']['length']);
    }
}
