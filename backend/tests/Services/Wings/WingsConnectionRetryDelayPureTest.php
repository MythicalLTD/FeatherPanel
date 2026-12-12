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

namespace App\Tests\Services\Wings;

use ReflectionMethod;
use PHPUnit\Framework\TestCase;
use App\Services\Wings\WingsConnection;

/**
 * Pure exponential backoff delay bounds (no HTTP).
 */
class WingsConnectionRetryDelayPureTest extends TestCase
{
    public function testCalculateRetryDelayStaysWithinJitterWindow(): void
    {
        $connection = new WingsConnection('127.0.0.1', 8443, 'http', 'token', 5);
        $method = new ReflectionMethod(WingsConnection::class, 'calculateRetryDelay');

        for ($attempt = 0; $attempt <= 4; $attempt++) {
            $base = (int) pow(2, $attempt);
            $delay = $method->invoke($connection, $attempt);
            $this->assertGreaterThanOrEqual((int) ($base * 0.5), $delay);
            $this->assertLessThanOrEqual((int) ($base * 1.5) + 1, $delay);
        }
    }
}
