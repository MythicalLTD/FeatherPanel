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
use App\Services\FeatherZeroTrust\SuspiciousFileHashService;
use PHPUnit\Framework\Attributes\DataProvider;

class SuspiciousFileHashServicePureTest extends TestCase
{
    #[DataProvider('hashProvider')]
    public function testNormalizeHash(?string $expected, string $input): void
    {
        $this->assertSame($expected, SuspiciousFileHashService::normalizeHash($input));
    }

    public static function hashProvider(): array
    {
        $valid = 'ABCDEF0123456789abcdef0123456789ABCDEF0123456789abcdef0123456789';

        return [
            'trim lower' => [strtolower($valid), '  ' . $valid . "\n"],
            'already lower' => [strtolower($valid), strtolower($valid)],
            'empty' => [null, ''],
            'whitespace' => [null, '   '],
            'too short' => [null, str_repeat('a', 63)],
            'too long' => [null, str_repeat('a', 65)],
            'non hex' => [null, str_repeat('g', 64)],
            'md5 length' => [null, str_repeat('a', 32)],
        ];
    }
}
