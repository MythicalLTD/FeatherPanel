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

namespace App\Tests\Services\FeatherZeroTrust;

use PHPUnit\Framework\TestCase;
use App\Services\FeatherZeroTrust\Scanner;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Pure ignore / size policy helpers used by the Wings scanner (no HTTP).
 */
class ScannerIgnorePolicyPureTest extends TestCase
{
    #[DataProvider('ignoredPathProvider')]
    public function testIsIgnoredPath(string $filePath, array $ignored, bool $expected): void
    {
        $this->assertSame($expected, Scanner::isIgnoredPath($filePath, $ignored));
    }

    public static function ignoredPathProvider(): array
    {
        return [
            'prefix match relative' => ['/logs/latest.log', ['logs'], true],
            'substring in absolute' => ['/plugins/Essentials/config.yml', ['plugins/Essentials'], true],
            'no match' => ['/plugins/Foo/bar.jar', ['logs', 'cache'], false],
            'empty ignored entry skipped' => ['/logs/a', ['', 'cache'], false],
            'non-string ignored skipped' => ['/logs/a', [12, null], false],
        ];
    }

    public function testIsIgnoredFileName(): void
    {
        $this->assertTrue(Scanner::isIgnoredFileName('latest.log', ['latest.log', 'debug.log']));
        $this->assertFalse(Scanner::isIgnoredFileName('Latest.log', ['latest.log']));
        $this->assertFalse(Scanner::isIgnoredFileName('other.log', ['latest.log']));
    }

    #[DataProvider('ignoredExtensionProvider')]
    public function testIsIgnoredExtension(string $fileName, array $exts, bool $expected): void
    {
        $this->assertSame($expected, Scanner::isIgnoredExtension($fileName, $exts));
    }

    public static function ignoredExtensionProvider(): array
    {
        return [
            'dot prefix' => ['world.mca', ['.mca', '.log'], true],
            'no dot case' => ['server.LOG', ['log'], true],
            'miss' => ['payload.exe', ['.jar', '.zip'], false],
            'no extension' => ['README', ['.txt'], false],
        ];
    }

    public function testExceedsMaxFileSize(): void
    {
        $this->assertFalse(Scanner::exceedsMaxFileSize(100, 100));
        $this->assertFalse(Scanner::exceedsMaxFileSize(99, 100));
        $this->assertTrue(Scanner::exceedsMaxFileSize(101, 100));
        $this->assertFalse(Scanner::exceedsMaxFileSize(0, 0));
    }
}
