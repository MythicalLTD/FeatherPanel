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

namespace App\Tests\Services\Backup;

use PHPUnit\Framework\TestCase;
use App\Services\Backup\ServerFromBackupException;

class ServerFromBackupExceptionTest extends TestCase
{
    public function testDefaults(): void
    {
        $e = new ServerFromBackupException('cannot restore');

        $this->assertSame('cannot restore', $e->getMessage());
        $this->assertSame('BACKUP_RESTORE_ERROR', $e->errorCode());
        $this->assertSame(400, $e->status());
    }

    public function testCustomCodeAndStatus(): void
    {
        $e = new ServerFromBackupException('locked', 'BACKUP_LOCKED', 409);

        $this->assertSame('BACKUP_LOCKED', $e->errorCode());
        $this->assertSame(409, $e->status());
    }
}
