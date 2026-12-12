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
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Pure power-state helpers for post-transfer restore (Wings/DB paths skipped).
 */
class TransferPowerRestorerTest extends TestCase
{
    public function testMaxAttemptsConstant(): void
    {
        $this->assertSame(5, TransferPowerRestorer::MAX_ATTEMPTS);
    }

    /**
     * @return iterable<string, array{?string, bool}>
     */
    public static function runningStateCases(): iterable
    {
        yield 'running' => ['running', true];
        yield 'starting' => ['starting', true];
        yield 'RUNNING' => ['RUNNING', true];
        yield 'Starting' => ['Starting', true];
        yield 'offline' => ['offline', false];
        yield 'stopping' => ['stopping', false];
        yield 'empty' => ['', false];
        yield 'null' => [null, false];
        yield 'installing' => ['installing', false];
    }

    #[DataProvider('runningStateCases')]
    public function testWasRunning(?string $state, bool $expected): void
    {
        $this->assertSame($expected, TransferPowerRestorer::wasRunning($state));
    }

    public function testOnTransferSucceededIgnoresNonPositiveIdsWithoutDb(): void
    {
        TransferPowerRestorer::onTransferSucceeded(0);
        TransferPowerRestorer::onTransferSucceeded(-1);
        $this->assertTrue(true);
    }
}
