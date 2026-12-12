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

namespace App\Tests\Services\Server\ScheduleChain;

use PHPUnit\Framework\TestCase;
use App\Services\Server\ScheduleChain\ScheduleStepDeferred;

/**
 * Pure tests for the ScheduleStepDeferred signal exception.
 */
class ScheduleStepDeferredTest extends TestCase
{
    public function testStoresRetryAtAndDefaultMessage(): void
    {
        $ex = new ScheduleStepDeferred(1_700_000_000);

        $this->assertSame(1_700_000_000, $ex->retryAt);
        $this->assertSame('Step continues on a later tick', $ex->getMessage());
        $this->assertInstanceOf(\RuntimeException::class, $ex);
    }

    public function testCustomMessage(): void
    {
        $ex = new ScheduleStepDeferred(99, 'still waiting for console line');
        $this->assertSame(99, $ex->retryAt);
        $this->assertSame('still waiting for console line', $ex->getMessage());
    }
}
