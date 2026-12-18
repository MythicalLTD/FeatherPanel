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

namespace App\Tests\Services\NodeAlerts;

use PHPUnit\Framework\TestCase;
use App\Services\NodeAlerts\NodeAlertService;

/**
 * Alert type catalogue integrity (no DB / Wings).
 */
class NodeAlertTypesCataloguePureTest extends TestCase
{
    public function testTypesListContainsNamedConstants(): void
    {
        $this->assertSame('node_down', NodeAlertService::TYPE_NODE_DOWN);
        $this->assertSame('disk_full', NodeAlertService::TYPE_DISK_FULL);
        $this->assertSame('backup_failed', NodeAlertService::TYPE_BACKUP_FAILED);
        $this->assertSame('test', NodeAlertService::TYPE_TEST);

        foreach ([
            NodeAlertService::TYPE_NODE_DOWN,
            NodeAlertService::TYPE_DISK_FULL,
            NodeAlertService::TYPE_BACKUP_FAILED,
            NodeAlertService::TYPE_TEST,
        ] as $type) {
            $this->assertContains($type, NodeAlertService::TYPES);
        }

        $this->assertCount(4, NodeAlertService::TYPES);
        $this->assertSame(NodeAlertService::TYPES, array_values(array_unique(NodeAlertService::TYPES)));
    }
}
