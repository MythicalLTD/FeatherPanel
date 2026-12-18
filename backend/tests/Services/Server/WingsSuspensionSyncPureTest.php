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

namespace App\Tests\Services\Server;

use PHPUnit\Framework\TestCase;
use App\Services\Server\WingsSuspensionSync;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Pure sync-target / payload-gate helpers (Wings HTTP skipped).
 */
class WingsSuspensionSyncPureTest extends TestCase
{
    /**
     * @return iterable<string, array{array<string, mixed>, bool}>
     */
    public static function targetCases(): iterable
    {
        yield 'complete' => [['uuid' => 'abc', 'node_id' => 1], true];
        yield 'uuid padded' => [['uuid' => '  abc  ', 'node_id' => 2], true];
        yield 'missing uuid' => [['node_id' => 1], false];
        yield 'blank uuid' => [['uuid' => '   ', 'node_id' => 1], false];
        yield 'zero node' => [['uuid' => 'abc', 'node_id' => 0], false];
        yield 'negative node' => [['uuid' => 'abc', 'node_id' => -1], false];
        yield 'empty' => [[], false];
    }

    /**
     * @param array<string, mixed> $server
     */
    #[DataProvider('targetCases')]
    public function testHasSyncTarget(array $server, bool $expected): void
    {
        $this->assertSame($expected, WingsSuspensionSync::hasSyncTarget($server));
    }

    public function testSyncTargetNormalizesUuidAndNodeId(): void
    {
        $this->assertSame(
            ['uuid' => 'srv-1', 'node_id' => 9],
            WingsSuspensionSync::syncTarget(['uuid' => '  srv-1  ', 'node_id' => '9'])
        );
        $this->assertNull(WingsSuspensionSync::syncTarget(['uuid' => '', 'node_id' => 1]));
        $this->assertNull(WingsSuspensionSync::syncTarget(['uuid' => 'x', 'node_id' => 0]));
    }

    public function testSyncAndKillShortCircuitWithoutWingsWhenTargetInvalid(): void
    {
        $this->assertFalse(WingsSuspensionSync::sync([]));
        $this->assertFalse(WingsSuspensionSync::kill(['uuid' => '', 'node_id' => 1]));
        $this->assertFalse(WingsSuspensionSync::afterUnsuspend(['node_id' => 1]));
        $this->assertFalse(WingsSuspensionSync::afterSuspend(['uuid' => '   ']));
    }
}
