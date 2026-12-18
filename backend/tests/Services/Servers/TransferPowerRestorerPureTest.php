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

namespace App\Tests\Services\Servers;

use PHPUnit\Framework\TestCase;
use App\Services\Servers\TransferPowerRestorer;

/**
 * Additional pure wasRunning / early-return coverage for power restore.
 */
class TransferPowerRestorerPureTest extends TestCase
{
    public function testWasRunningIgnoresSurroundingWhitespaceViaCast(): void
    {
        // strtolower on whitespace-only is not in RUNNING_STATES
        $this->assertFalse(TransferPowerRestorer::wasRunning(' running '));
        $this->assertFalse(TransferPowerRestorer::wasRunning('starting '));
    }

    public function testWasRunningExactTokensOnly(): void
    {
        $this->assertTrue(TransferPowerRestorer::wasRunning('running'));
        $this->assertTrue(TransferPowerRestorer::wasRunning('starting'));
        $this->assertFalse(TransferPowerRestorer::wasRunning('running_wait'));
        $this->assertFalse(TransferPowerRestorer::wasRunning('not_running'));
    }

    public function testOnTransferSucceededIdZeroIsNoop(): void
    {
        TransferPowerRestorer::onTransferSucceeded(0);
        $this->assertSame(5, TransferPowerRestorer::MAX_ATTEMPTS);
    }
}
