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

namespace App\Tests\Services\Server\Schedules;

use PHPUnit\Framework\TestCase;
use App\Services\Server\Schedules\WingsScheduleStepGateway;

/**
 * Only the local clock helpers are pure; Wings/HTTP/DB methods are skipped.
 */
class WingsScheduleStepGatewayPureTest extends TestCase
{
    public function testSleepZeroIsNoOpAndNowReturnsUnixTime(): void
    {
        $gateway = new WingsScheduleStepGateway(
            ['id' => 1, 'uuid' => 'srv'],
            ['fqdn' => 'localhost', 'daemonListen' => 8080, 'scheme' => 'http', 'daemon_token' => 'x']
        );

        $before = time();
        $gateway->sleep(0);
        $gateway->sleep(-5);
        $now = $gateway->now();
        $after = time();

        $this->assertGreaterThanOrEqual($before, $now);
        $this->assertLessThanOrEqual($after, $now);
    }
}
