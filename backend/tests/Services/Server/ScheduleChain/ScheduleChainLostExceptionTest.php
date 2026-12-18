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
use App\Services\Server\ScheduleChain\ScheduleChainLostException;

class ScheduleChainLostExceptionTest extends TestCase
{
    public function testConstructAndGetters(): void
    {
        $prev = new \RuntimeException('taken over');
        $e = new ScheduleChainLostException('schedule ownership lost', 409, $prev);

        $this->assertInstanceOf(\RuntimeException::class, $e);
        $this->assertSame('schedule ownership lost', $e->getMessage());
        $this->assertSame(409, $e->getCode());
        $this->assertSame($prev, $e->getPrevious());
    }

    public function testEmptyDefaults(): void
    {
        $e = new ScheduleChainLostException();

        $this->assertSame('', $e->getMessage());
        $this->assertSame(0, $e->getCode());
    }
}
