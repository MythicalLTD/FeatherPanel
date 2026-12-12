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
use App\Telemetry\SentryTelemetry;

final class SentryOptionsPathsPureTest extends TestCase
{
    public function testInAppPathsTimeoutsAndDefaultRelease(): void
    {
        $opts = SentryTelemetry::options([]);

        self::assertNull($opts['dsn']);
        self::assertSame('production', $opts['environment']);
        self::assertStringStartsWith('featherpanel@', $opts['release']);
        self::assertSame(1, $opts['http_connect_timeout']);
        self::assertSame(2, $opts['http_timeout']);
        self::assertSame(50, $opts['max_breadcrumbs']);
        self::assertTrue($opts['attach_stacktrace']);

        $include = $opts['in_app_include'];
        self::assertIsArray($include);
        self::assertNotEmpty($include);
        self::assertDirectoryExists($include[0]);
        self::assertStringEndsWith('/app', rtrim(str_replace('\\', '/', $include[0]), '/'));

        $exclude = $opts['in_app_exclude'];
        self::assertIsArray($exclude);
        self::assertStringContainsString('storage/packages', str_replace('\\', '/', $exclude[0]));
        self::assertSame([SentryTelemetry::class, 'sanitizeEvent'], $opts['before_send_transaction']);
    }
}
