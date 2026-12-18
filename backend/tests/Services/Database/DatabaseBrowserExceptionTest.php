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

namespace App\Tests\Services\Database;

use PHPUnit\Framework\TestCase;
use App\Services\Database\DatabaseBrowserException;

class DatabaseBrowserExceptionTest extends TestCase
{
    public function testDefaultStatusIs422(): void
    {
        $e = new DatabaseBrowserException('bad query', 'INVALID_SQL');

        $this->assertSame('bad query', $e->getMessage());
        $this->assertSame('INVALID_SQL', $e->errorCode());
        $this->assertSame(422, $e->status());
    }

    public function testCustomStatus(): void
    {
        $e = new DatabaseBrowserException('gone', 'TABLE_GONE', 404);

        $this->assertSame(404, $e->status());
        $this->assertSame('TABLE_GONE', $e->errorCode());
    }
}
