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
use App\Services\FeatherZeroTrust\Configuration;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Pure encode/decode helpers for ZeroTrust settings (no App/DB).
 */
class ConfigurationEncodeDecodePureTest extends TestCase
{
    #[DataProvider('encodeProvider')]
    public function testEncodeSettingValue(mixed $input, string $expected): void
    {
        $this->assertSame($expected, Configuration::encodeSettingValue($input));
    }

    public static function encodeProvider(): array
    {
        return [
            'bool true' => [true, 'true'],
            'bool false' => [false, 'false'],
            'int' => [15, '15'],
            'float' => [0.96, '0.96'],
            'string' => ['100', '100'],
            'array' => [['exe', 'dll'], '["exe","dll"]'],
            'assoc' => [['a' => 1], '{"a":1}'],
        ];
    }

    public function testDecodeJsonSettingNullUsesDefault(): void
    {
        $default = ['.jar', '.log'];
        $this->assertSame($default, Configuration::decodeJsonSetting(null, $default));
    }

    public function testDecodeJsonSettingValidArray(): void
    {
        $this->assertSame(['xmrig'], Configuration::decodeJsonSetting('["xmrig"]', []));
    }

    public function testDecodeJsonSettingInvalidFallsBack(): void
    {
        $default = ['cache'];
        $this->assertSame($default, Configuration::decodeJsonSetting('{not-json', $default));
        $this->assertSame($default, Configuration::decodeJsonSetting('"string-not-array"', $default));
        $this->assertSame($default, Configuration::decodeJsonSetting('42', $default));
    }
}
