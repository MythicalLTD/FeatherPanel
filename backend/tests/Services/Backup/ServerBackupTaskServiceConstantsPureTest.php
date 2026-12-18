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
use App\Services\Backup\ServerBackupTaskService;

/**
 * Pure schedule-task status / skip-reason vocabulary.
 */
class ServerBackupTaskServiceConstantsPureTest extends TestCase
{
    public function testStatusConstants(): void
    {
        $this->assertSame('created', ServerBackupTaskService::STATUS_CREATED);
        $this->assertSame('skipped', ServerBackupTaskService::STATUS_SKIPPED);
    }

    public function testSkipReasonConstants(): void
    {
        $this->assertSame('backups_disabled', ServerBackupTaskService::SKIP_DISABLED);
        $this->assertSame('backup_limit_reached', ServerBackupTaskService::SKIP_LIMIT);
        $this->assertSame('fifo_rotation_failed', ServerBackupTaskService::SKIP_FIFO);
        $this->assertSame('no_databases', ServerBackupTaskService::SKIP_NO_DATABASES);
        $this->assertSame('destination_unavailable', ServerBackupTaskService::SKIP_DESTINATION);
    }

    public function testSkipReasonsAreUnique(): void
    {
        $reasons = [
            ServerBackupTaskService::SKIP_DISABLED,
            ServerBackupTaskService::SKIP_LIMIT,
            ServerBackupTaskService::SKIP_FIFO,
            ServerBackupTaskService::SKIP_NO_DATABASES,
            ServerBackupTaskService::SKIP_DESTINATION,
        ];
        $this->assertSame(count($reasons), count(array_unique($reasons)));
    }
}
