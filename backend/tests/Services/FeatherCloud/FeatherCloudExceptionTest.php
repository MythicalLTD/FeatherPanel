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

namespace App\Tests\Services\FeatherCloud;

use PHPUnit\Framework\TestCase;
use App\Services\FeatherCloud\FeatherCloudException;

class FeatherCloudExceptionTest extends TestCase
{
    public function testDefaults(): void
    {
        $e = new FeatherCloudException('boom');

        $this->assertSame('boom', $e->getMessage());
        $this->assertSame('FEATHERCLOUD_ERROR', $e->getErrorCode());
        $this->assertSame(500, $e->getHttpStatusCode());
        $this->assertNull($e->getPrevious());
    }

    public function testCustomCodeStatusAndPrevious(): void
    {
        $prev = new \RuntimeException('root');
        $e = new FeatherCloudException('denied', 'CLOUD_DISABLED_IN_DEMO', 403, $prev);

        $this->assertSame('denied', $e->getMessage());
        $this->assertSame('CLOUD_DISABLED_IN_DEMO', $e->getErrorCode());
        $this->assertSame(403, $e->getHttpStatusCode());
        $this->assertSame($prev, $e->getPrevious());
    }
}
