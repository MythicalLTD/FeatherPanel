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
use App\Services\Wings\Exceptions\WingsRequestException;

class WingsRequestExceptionTest extends TestCase
{
    public function testDefaults(): void
    {
        $e = new WingsRequestException();

        $this->assertSame('', $e->getMessage());
        $this->assertSame(0, $e->getCode());
        $this->assertNull($e->getPrevious());
        $this->assertNull($e->getRequestId());
        $this->assertNull($e->getResponseBody());
    }

    public function testMessageCodePreviousAndContext(): void
    {
        $prev = new \RuntimeException('root');
        $body = ['error' => 'not_found', 'status' => 404];
        $e = new WingsRequestException('Wings request failed', 404, $prev, 'req-abc-123', $body);

        $this->assertSame('Wings request failed', $e->getMessage());
        $this->assertSame(404, $e->getCode());
        $this->assertSame($prev, $e->getPrevious());
        $this->assertSame('req-abc-123', $e->getRequestId());
        $this->assertSame($body, $e->getResponseBody());
    }
}
