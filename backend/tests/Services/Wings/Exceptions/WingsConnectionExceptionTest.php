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

namespace App\Tests\Services\Wings\Exceptions;

use PHPUnit\Framework\TestCase;
use App\Services\Wings\Exceptions\WingsConnectionException;

class WingsConnectionExceptionTest extends TestCase
{
    public function testDefaults(): void
    {
        $e = new WingsConnectionException();

        $this->assertSame('', $e->getMessage());
        $this->assertSame(0, $e->getCode());
        $this->assertNull($e->getPrevious());
    }

    public function testMessageCodeAndPrevious(): void
    {
        $prev = new \RuntimeException('timed out');
        $e = new WingsConnectionException('Cannot reach node', 503, $prev);

        $this->assertSame('Cannot reach node', $e->getMessage());
        $this->assertSame(503, $e->getCode());
        $this->assertSame($prev, $e->getPrevious());
    }
}
