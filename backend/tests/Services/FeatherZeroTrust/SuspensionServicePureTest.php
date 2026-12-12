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
use App\Services\FeatherZeroTrust\SuspensionService;
use PHPUnit\Framework\Attributes\DataProvider;

class SuspensionServicePureTest extends TestCase
{
    #[DataProvider('decisionProvider')]
    public function testShouldAutoSuspend(bool $enabled, int $detections, bool $expected): void
    {
        $this->assertSame($expected, SuspensionService::shouldAutoSuspend($enabled, $detections));
    }

    public static function decisionProvider(): array
    {
        return [
            'disabled zero' => [false, 0, false],
            'disabled with hits' => [false, 3, false],
            'enabled zero' => [true, 0, false],
            'enabled negative' => [true, -1, false],
            'enabled one' => [true, 1, true],
            'enabled many' => [true, 12, true],
        ];
    }
}
