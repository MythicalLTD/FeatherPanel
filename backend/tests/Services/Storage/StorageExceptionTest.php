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

namespace App\Tests\Services\Storage;

use PHPUnit\Framework\TestCase;
use App\Services\Storage\StorageException;

final class StorageExceptionTest extends TestCase
{
    public function testDefaults(): void
    {
        $e = new StorageException('boom');

        $this->assertSame('boom', $e->getMessage());
        $this->assertSame('STORAGE_ERROR', $e->errorCode());
        $this->assertSame(500, $e->status());
        $this->assertInstanceOf(\RuntimeException::class, $e);
    }

    public function testCustomCodeAndStatus(): void
    {
        $e = new StorageException('private endpoint', 'ENDPOINT_PRIVATE_ADDRESS', 422);

        $this->assertSame('ENDPOINT_PRIVATE_ADDRESS', $e->errorCode());
        $this->assertSame(422, $e->status());
    }
}
