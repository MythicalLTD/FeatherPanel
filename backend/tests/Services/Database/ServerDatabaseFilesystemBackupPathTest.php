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

use App\Services\Wings\Wings;
use PHPUnit\Framework\TestCase;
use App\Services\Wings\WingsResponse;
use App\Services\Wings\Services\ServerService;
use App\Services\Database\ServerDatabaseFilesystemBackupService;

/**
 * Path-walk helper for ensureServerDirectoryExists (Wings createDirectory stubbed).
 */
class ServerDatabaseFilesystemBackupPathTest extends TestCase
{
    public function testRootFilePathSkipsDirectoryCreation(): void
    {
        $wings = $this->createMock(Wings::class);
        $wings->expects($this->never())->method('getServer');

        ServerDatabaseFilesystemBackupService::ensureServerDirectoryExists($wings, 'srv-uuid', '/dump.sql');
        ServerDatabaseFilesystemBackupService::ensureServerDirectoryExists($wings, 'srv-uuid', 'file.sql');
    }

    public function testNestedPathCreatesEachSegmentUnderParent(): void
    {
        $calls = [];
        $server = $this->createMock(ServerService::class);
        $ok = new WingsResponse([], 204);
        $server->expects($this->exactly(2))
            ->method('createDirectory')
            ->willReturnCallback(function (string $uuid, string $part, string $current) use (&$calls, $ok): WingsResponse {
                $calls[] = [$uuid, $part, $current];

                return $ok;
            });

        $wings = $this->createMock(Wings::class);
        $wings->method('getServer')->willReturn($server);

        ServerDatabaseFilesystemBackupService::ensureServerDirectoryExists(
            $wings,
            'abc-uuid',
            '/.featherpanel-database-backups/nested/db.sql'
        );

        $this->assertSame([
            ['abc-uuid', '.featherpanel-database-backups', '/'],
            ['abc-uuid', 'nested', '/.featherpanel-database-backups'],
        ], $calls);
    }
}
