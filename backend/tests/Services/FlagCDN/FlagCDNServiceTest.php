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

namespace App\Tests\Services\FlagCDN;

use PHPUnit\Framework\TestCase;
use App\Services\FlagCDN\FlagCDNService;
use PHPUnit\Framework\Attributes\DataProvider;

class FlagCDNServiceTest extends TestCase
{
    public function testGetFlagUrlLowercasesCodeAndUsesDefaults(): void
    {
        $this->assertSame(
            'https://flagcdn.com/16x12/us.png',
            FlagCDNService::getFlagUrl('US')
        );
    }

    #[DataProvider('flagUrlProvider')]
    public function testGetFlagUrlCustomDimensions(string $code, int $w, int $h, string $expected): void
    {
        $this->assertSame($expected, FlagCDNService::getFlagUrl($code, $w, $h));
    }

    public static function flagUrlProvider(): array
    {
        return [
            ['ua', 32, 24, 'https://flagcdn.com/32x24/ua.png'],
            ['De', 64, 48, 'https://flagcdn.com/64x48/de.png'],
            ['gb', 20, 15, 'https://flagcdn.com/20x15/gb.png'],
            ['', 1, 1, 'https://flagcdn.com/1x1/.png'],
            ['xx', 0, 0, 'https://flagcdn.com/0x0/xx.png'],
        ];
    }

    public function testGetFlagUrlDoesNotFetchHttp(): void
    {
        // Pure URL builder: never touches Cache or Guzzle.
        $url = FlagCDNService::getFlagUrl('NL', 40, 30);
        $this->assertSame('https://flagcdn.com/40x30/nl.png', $url);
        $this->assertStringStartsWith('https://flagcdn.com/', $url);
    }
}
