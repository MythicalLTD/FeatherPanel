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
 * Pure early-return and node grouping via the $sender test seam (no Wings/DB).
 */
class UserServerAccessRevokerTest extends TestCase
{
    protected function tearDown(): void
    {
        UserServerAccessRevoker::$sender = null;
        parent::tearDown();
    }

    public function testRevokeEverywhereRequiresUserIdAndUuid(): void
    {
        $this->assertSame(0, UserServerAccessRevoker::revokeEverywhere([]));
        $this->assertSame(0, UserServerAccessRevoker::revokeEverywhere(['id' => 0, 'uuid' => 'x']));
        $this->assertSame(0, UserServerAccessRevoker::revokeEverywhere(['id' => 1, 'uuid' => '']));
    }

    public function testRevokeOnServersRequiresUuidAndServers(): void
    {
        $this->assertSame(0, UserServerAccessRevoker::revokeOnServers(['uuid' => ''], [['node_id' => 1, 'uuid' => 's']]));
        $this->assertSame(0, UserServerAccessRevoker::revokeOnServers(['uuid' => 'user-1'], []));
    }

    public function testRevokeOnServersGroupsByNodeAndDedupesUuids(): void
    {
        $calls = [];
        UserServerAccessRevoker::$sender = static function (array $node, string $userUuid, array $serverUuids) use (&$calls): void {
            $calls[] = [
                'node_id' => (int) ($node['id'] ?? 0),
                'user' => $userUuid,
                'servers' => $serverUuids,
            ];
        };

        $asked = UserServerAccessRevoker::revokeOnServers(
            ['uuid' => 'user-abc'],
            [
                ['node_id' => 2, 'uuid' => 'srv-a'],
                ['node_id' => 2, 'uuid' => 'srv-a'],
                ['node_id' => 2, 'uuid' => 'srv-b'],
                ['node_id' => 3, 'uuid' => 'srv-c'],
                ['node_id' => 0, 'uuid' => 'ignored'],
                ['node_id' => 4, 'uuid' => ''],
                ['uuid' => 'no-node'],
            ]
        );

        $this->assertSame(2, $asked);
        $this->assertCount(2, $calls);
        $byNode = [];
        foreach ($calls as $call) {
            $byNode[$call['node_id']] = $call;
            $this->assertSame('user-abc', $call['user']);
        }
        $this->assertSame(['srv-a', 'srv-b'], $byNode[2]['servers']);
        $this->assertSame(['srv-c'], $byNode[3]['servers']);
    }
}
