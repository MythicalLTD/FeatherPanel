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

namespace App\Tests\Services\Files;

use PHPUnit\Framework\TestCase;
use App\Services\Files\CrossServerTransfer;
use PHPUnit\Framework\Attributes\DataProvider;

class CrossServerTransferValidationTest extends TestCase
{
    #[DataProvider('cleanPathCases')]
    public function testCleanPath(string $input, ?string $expected): void
    {
        $this->assertSame($expected, CrossServerTransfer::cleanPath($input));
    }

    public static function cleanPathCases(): array
    {
        return [
            'root slash' => ['/', '/'],
            'empty' => ['', '/'],
            'relative' => ['plugins/foo', '/plugins/foo'],
            'backslashes' => ['\\logs\\a', '/logs/a'],
            'trim slashes' => ['///a/b///', '/a/b'],
            'dot segments ok' => ['/a/./b', '/a/./b'],
            'parent rejected' => ['/a/../b', null],
            'parent alone' => ['..', null],
            'nul rejected' => ["a/\0/b", null],
        ];
    }

    public function testNormalizeFilesKeepsSafeNamesOnly(): void
    {
        $this->assertSame(
            ['world.zip', 'config.yml'],
            CrossServerTransfer::normalizeFiles([
                'world.zip',
                '',
                '.',
                '..',
                'nested/path',
                "bad\0name",
                12,
                null,
                'config.yml',
            ])
        );
        $this->assertSame([], CrossServerTransfer::normalizeFiles(null));
        $this->assertSame([], CrossServerTransfer::normalizeFiles('not-array'));
    }
}
