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

namespace App\Tests\Services\NodeBackup;

use PHPUnit\Framework\TestCase;
use App\Services\NodeBackup\NodeBackupAgentRunner;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Pure run-status / path / retention-scope helpers (Wings + destinations skipped).
 */
class NodeBackupAgentRunnerPureTest extends TestCase
{
    public function testSkipOfflineConstant(): void
    {
        $this->assertSame('node_offline', NodeBackupAgentRunner::SKIP_OFFLINE);
    }

    public function testRunRejectsInvalidPolicyId(): void
    {
        $runner = new NodeBackupAgentRunner();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid node backup policy');
        $runner->run(['id' => 0]);
    }

    public function testRunRejectsMissingPolicyId(): void
    {
        $runner = new NodeBackupAgentRunner();

        $this->expectException(\InvalidArgumentException::class);
        $runner->run([]);
    }

    /**
     * @return iterable<string, array{int, int, string}>
     */
    public static function runStatusCases(): iterable
    {
        yield 'all ok' => [3, 0, 'completed'];
        yield 'all skipped counts as completed' => [0, 0, 'completed'];
        yield 'mixed' => [2, 1, 'partial'];
        yield 'all failed' => [0, 4, 'failed'];
        yield 'one fail only' => [0, 1, 'failed'];
    }

    #[DataProvider('runStatusCases')]
    public function testResolveRunStatus(int $ok, int $failed, string $expected): void
    {
        $this->assertSame($expected, NodeBackupAgentRunner::resolveRunStatus($ok, $failed));
    }

    public function testBuildRemoteArchivePath(): void
    {
        $now = gmmktime(14, 30, 5, 3, 15, 2026);
        $this->assertSame(
            'wings/node-abc/20260315_143005_full.tar.gz',
            NodeBackupAgentRunner::buildRemoteArchivePath('node-abc', 'full', $now)
        );
        $this->assertSame(
            'wings/42/20260315_143005_incremental.tar.gz',
            NodeBackupAgentRunner::buildRemoteArchivePath('42', 'incremental', $now)
        );
    }

    public function testRetentionScopeNullWhenScheduled(): void
    {
        $this->assertNull(NodeBackupAgentRunner::retentionScopeNodeUuids(null, [
            ['uuid' => 'a'],
            ['uuid' => 'b'],
        ]));
    }

    public function testRetentionScopeUsesUuidOrIdFromManualSnapshot(): void
    {
        $nodes = [
            ['uuid' => 'aaa'],
            ['id' => 7],
            ['uuid' => ''],
            [],
        ];
        $this->assertSame(
            ['aaa', '7'],
            NodeBackupAgentRunner::retentionScopeNodeUuids($nodes, $nodes)
        );
    }
}
