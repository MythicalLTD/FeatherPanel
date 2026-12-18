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

use PHPUnit\Framework\TestCase;
use App\Telemetry\UmamiTelemetry;

final class UmamiValidationHelpersTest extends TestCase
{
    public function testValidEndpointAcceptsPlainHttpHttpsUrls(): void
    {
        self::assertTrue(UmamiTelemetry::validEndpoint('https://dynhost.mythical.systems'));
        self::assertTrue(UmamiTelemetry::validEndpoint('http://collector.example'));
        self::assertTrue(UmamiTelemetry::validEndpoint('https://example.com/path'));
    }

    public function testValidEndpointRejectsCredentialsQueryFragmentAndSchemes(): void
    {
        self::assertFalse(UmamiTelemetry::validEndpoint('https://user:pass@example.com'));
        self::assertFalse(UmamiTelemetry::validEndpoint('https://example.com?x=1'));
        self::assertFalse(UmamiTelemetry::validEndpoint('https://example.com#frag'));
        self::assertFalse(UmamiTelemetry::validEndpoint('ftp://example.com'));
        self::assertFalse(UmamiTelemetry::validEndpoint('not-a-url'));
        self::assertFalse(UmamiTelemetry::validEndpoint(''));
    }

    public function testValidWebsiteIdRequiresUuidShape(): void
    {
        self::assertTrue(UmamiTelemetry::validWebsiteId('71281b01-8c95-4fac-9f58-6d68aac179d7'));
        self::assertTrue(UmamiTelemetry::validWebsiteId('AAAAAAAA-BBBB-CCCC-DDDD-EEEEEEEEEEEE'));
        self::assertFalse(UmamiTelemetry::validWebsiteId('71281b01-8c95-4fac-9f58-6d68aac179d'));
        self::assertFalse(UmamiTelemetry::validWebsiteId('not-a-uuid'));
        self::assertFalse(UmamiTelemetry::validWebsiteId(''));
    }
}
