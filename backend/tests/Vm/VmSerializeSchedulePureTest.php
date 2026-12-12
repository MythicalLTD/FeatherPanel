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

namespace App\Tests\Vm;

use PHPUnit\Framework\TestCase;
use App\Controllers\User\Vds\VmUserAutomationController;

/**
 * Schedule API DTO casting (complements validateSchedule pure tests).
 */
class VmSerializeSchedulePureTest extends TestCase
{
    public function testSerializeScheduleCastsAndBoolEnabled(): void
    {
        $out = VmUserAutomationController::serializeSchedule([
            'id' => '12',
            'name' => 'Nightly',
            'action' => 'snapshot',
            'frequency' => 'daily',
            'minute' => '15',
            'hour' => '3',
            'weekday' => '1',
            'keep' => '2',
            'enabled' => '1',
            'next_run_at' => '2025-01-02 03:15:00',
            'last_run_at' => null,
            'last_status' => 'ok',
            'last_error' => null,
        ]);

        $this->assertSame([
            'id' => 12,
            'name' => 'Nightly',
            'action' => 'snapshot',
            'frequency' => 'daily',
            'minute' => 15,
            'hour' => 3,
            'weekday' => 1,
            'keep' => 2,
            'enabled' => true,
            'next_run_at' => '2025-01-02 03:15:00',
            'last_run_at' => null,
            'last_status' => 'ok',
            'last_error' => null,
        ], $out);
    }

    public function testSerializeScheduleDisabledWhenZero(): void
    {
        $out = VmUserAutomationController::serializeSchedule([
            'id' => 1,
            'name' => 'x',
            'action' => 'reboot',
            'frequency' => 'weekly',
            'minute' => 0,
            'hour' => 0,
            'weekday' => 0,
            'keep' => 1,
            'enabled' => 0,
        ]);
        $this->assertFalse($out['enabled']);
    }
}
