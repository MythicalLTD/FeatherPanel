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

namespace App\Tests\Services\Servers;

use PHPUnit\Framework\TestCase;
use App\Services\Servers\UserServerAccessRevoker;

/**
 * Pure early-return validators for revokeEverywhere / revokeOnServers (no Wings/DB).
 * Complements UserServerAccessRevokerTest node-grouping coverage via $sender.
 */
class UserServerAccessRevokerPureTest extends TestCase
{
    protected function tearDown(): void
    {
        UserServerAccessRevoker::$sender = null;
        parent::tearDown();
    }

    public function testRevokeEverywhereRejectsIncompleteUser(): void
    {
        $this->assertSame(0, UserServerAccessRevoker::revokeEverywhere([]));
        $this->assertSame(0, UserServerAccessRevoker::revokeEverywhere(['id' => -1, 'uuid' => 'u']));
        $this->assertSame(0, UserServerAccessRevoker::revokeEverywhere(['id' => 5]));
        $this->assertSame(0, UserServerAccessRevoker::revokeEverywhere(['uuid' => 'only-uuid']));
    }

    public function testRevokeOnServersRejectsEmptyUuidOrServerList(): void
    {
        $servers = [['node_id' => 1, 'uuid' => 'srv-1']];
        $this->assertSame(0, UserServerAccessRevoker::revokeOnServers([], $servers));
        $this->assertSame(0, UserServerAccessRevoker::revokeOnServers(['uuid' => ''], $servers));
        $this->assertSame(0, UserServerAccessRevoker::revokeOnServers(['uuid' => 'user-1'], []));
    }

    public function testRevokeOnServersSkipsInvalidServerRowsWithoutCallingSender(): void
    {
        $called = false;
        UserServerAccessRevoker::$sender = static function () use (&$called): void {
            $called = true;
        };

        $asked = UserServerAccessRevoker::revokeOnServers(
            ['uuid' => 'user-xyz'],
            [
                ['node_id' => 0, 'uuid' => 'srv-a'],
                ['node_id' => 9, 'uuid' => ''],
                ['uuid' => 'no-node'],
                [],
            ]
        );

        $this->assertSame(0, $asked);
        $this->assertFalse($called);
    }
}
