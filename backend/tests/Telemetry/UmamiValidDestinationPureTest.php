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

namespace Tests\Telemetry;

use ReflectionMethod;
use PHPUnit\Framework\TestCase;
use App\Telemetry\UmamiTelemetry;

final class UmamiValidDestinationPureTest extends TestCase
{
    public function testValidDestinationRequiresBothEndpointAndWebsiteId(): void
    {
        $m = new ReflectionMethod(UmamiTelemetry::class, 'validDestination');
        $id = '71281b01-8c95-4fac-9f58-6d68aac179d7';

        self::assertTrue($m->invoke(null, 'https://dynhost.mythical.systems', $id));
        self::assertFalse($m->invoke(null, 'https://user:pass@evil.example', $id));
        self::assertFalse($m->invoke(null, 'https://dynhost.mythical.systems', 'not-a-uuid'));
        self::assertFalse($m->invoke(null, 'ftp://dynhost.mythical.systems', $id));
        self::assertFalse($m->invoke(null, 'https://dynhost.mythical.systems?x=1', $id));
    }
}
