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

namespace Tests\Services\Placement;

use PHPUnit\Framework\TestCase;
use App\Services\Placement\NodePlacement;

final class NodePlacementTest extends TestCase
{
    private const GB = 1073741824;

    public function testPicksTheNodeWithTheLowestLiveLoad(): void
    {
        $result = NodePlacement::evaluate([
            $this->node(1, ['metrics' => $this->metrics(80, 0.7, 0.5)]),
            $this->node(2, ['metrics' => $this->metrics(10, 0.2, 0.3)]),
            $this->node(3, ['metrics' => $this->metrics(45, 0.4, 0.4)]),
        ], ['memory' => 2048, 'disk' => 10000]);

        $this->assertSame(2, $result['node']['node_id']);
        $this->assertSame([2, 3, 1], array_column($result['ranked'], 'node_id'));
        $this->assertSame(NodePlacement::SOURCE_LIVE, $result['node']['source']);
        $this->assertSame([], $result['excluded']);
    }

    public function testNodesInMaintenanceAreNeverChosen(): void
    {
        $result = NodePlacement::evaluate([
            $this->node(1, ['maintenance' => true, 'metrics' => $this->metrics(1, 0.01, 0.01)]),
            $this->node(2, ['metrics' => $this->metrics(90, 0.9, 0.9)]),
        ], ['memory' => 1024, 'disk' => 1024]);

        $this->assertSame(2, $result['node']['node_id']);
        $this->assertSame(NodePlacement::REASON_MAINTENANCE, $this->reasonFor($result['excluded'], 1));
    }

    public function testNodesWithoutAFreeAllocationAreSkipped(): void
    {
        $result = NodePlacement::evaluate([
            $this->node(1, ['free_allocations' => 0]),
            $this->node(2),
        ], ['memory' => 1024, 'disk' => 1024]);

        $this->assertSame(2, $result['node']['node_id']);
        $this->assertSame(NodePlacement::REASON_NO_ALLOCATION, $this->reasonFor($result['excluded'], 1));
    }

    public function testLocationAndPoolRestrictTheCandidates(): void
    {
        $nodes = [
            $this->node(1, ['location_id' => 1]),
            $this->node(2, ['location_id' => 2]),
            $this->node(3, ['location_id' => 2]),
        ];

        $byLocation = NodePlacement::evaluate($nodes, ['memory' => 512, 'disk' => 512, 'location_id' => 2]);
        $this->assertSame([2, 3], array_column($byLocation['ranked'], 'node_id'));
        $this->assertSame(NodePlacement::REASON_LOCATION, $this->reasonFor($byLocation['excluded'], 1));

        $byPool = NodePlacement::evaluate($nodes, ['memory' => 512, 'disk' => 512, 'node_ids' => [3, 1]]);
        $this->assertSame([1, 3], array_column($byPool['ranked'], 'node_id'));
        $this->assertSame(NodePlacement::REASON_NOT_IN_POOL, $this->reasonFor($byPool['excluded'], 2));

        $both = NodePlacement::evaluate($nodes, ['memory' => 512, 'disk' => 512, 'location_id' => 2, 'node_ids' => [1, 2]]);
        $this->assertSame([2], array_column($both['ranked'], 'node_id'));
    }

    public function testNodesThatDoNotAllowTheMountsAreSkipped(): void
    {
        $result = NodePlacement::evaluate([
            $this->node(1, ['mounts_ok' => false]),
            $this->node(2),
        ], ['memory' => 512, 'disk' => 512]);

        $this->assertSame(2, $result['node']['node_id']);
        $this->assertSame(NodePlacement::REASON_MOUNTS, $this->reasonFor($result['excluded'], 1));
    }

    public function testAllocatedMemoryAndDiskAreCheckedAgainstTheLimitWithoutOverallocation(): void
    {
        $result = NodePlacement::evaluate([
            $this->node(1, ['allocated_memory' => 31000]),
            $this->node(2, ['allocated_disk' => 495000]),
            $this->node(3, ['allocated_memory' => 30000, 'allocated_disk' => 400000]),
        ], ['memory' => 2048, 'disk' => 10000]);

        $this->assertSame(3, $result['node']['node_id']);
        $this->assertSame(NodePlacement::REASON_MEMORY, $this->reasonFor($result['excluded'], 1));
        $this->assertSame(NodePlacement::REASON_DISK, $this->reasonFor($result['excluded'], 2));
    }

    public function testOverallocationRaisesTheLimitAndMinusOneRemovesIt(): void
    {
        $nodes = [
            // 32768 MB + 50% = 49152 MB
            $this->node(1, ['memory_overallocate' => 50, 'allocated_memory' => 40000]),
            $this->node(2, ['memory_overallocate' => 50, 'allocated_memory' => 48000]),
            $this->node(3, ['memory_overallocate' => -1, 'allocated_memory' => 900000]),
        ];

        $result = NodePlacement::evaluate($nodes, ['memory' => 4096, 'disk' => 1000]);

        $this->assertSame([1, 3], array_column($result['ranked'], 'node_id'));
        $this->assertSame(NodePlacement::REASON_MEMORY, $this->reasonFor($result['excluded'], 2));
    }

    public function testExactlyFillingTheLimitIsAllowed(): void
    {
        $this->assertTrue(NodePlacement::fits(1000, 0, 800, 200));
        $this->assertFalse(NodePlacement::fits(1000, 0, 800, 201));
        $this->assertTrue(NodePlacement::fits(1000, 10, 1000, 100));
        $this->assertFalse(NodePlacement::fits(1000, 10, 1000, 101));
    }

    public function testOverallocationPercentagesThatAreNotExactAsFloatsStillAllowAnExactFill(): void
    {
        // 10000 * 1.13 is 11299.999999999998 as a float.
        $this->assertTrue(NodePlacement::fits(10000, 13, 10000, 1300));
        $this->assertFalse(NodePlacement::fits(10000, 13, 10000, 1301));
    }

    public function testUnlimitedRequestsAndUnlimitedNodesAreNotRefused(): void
    {
        $this->assertTrue(NodePlacement::fits(1000, 0, 5000, 0));
        $this->assertTrue(NodePlacement::fits(0, 0, 5000, 1000));
        $this->assertTrue(NodePlacement::fits(1000, -1, 5000, 1000));
    }

    public function testFreshOfflineNodesAreSkippedButAnOldOfflineReadingIsIgnored(): void
    {
        $result = NodePlacement::evaluate([
            $this->node(1, ['metrics' => ['online' => false, 'age' => 20]]),
            $this->node(2, ['metrics' => ['online' => false, 'age' => 9000]]),
            $this->node(3),
        ], ['memory' => 512, 'disk' => 512], 300);

        $this->assertSame(NodePlacement::REASON_OFFLINE, $this->reasonFor($result['excluded'], 1));
        $this->assertSame([2, 3], array_column($result['ranked'], 'node_id'));
        $this->assertSame(NodePlacement::SOURCE_ALLOCATION, $result['ranked'][0]['source']);
    }

    public function testAnOfflineReadingDatedInTheFutureDoesNotExcludeTheNode(): void
    {
        $result = NodePlacement::evaluate([
            $this->node(1, ['metrics' => ['online' => false, 'age' => -60]]),
            $this->node(2),
        ], ['memory' => 512, 'disk' => 512], 300);

        $this->assertContains(1, array_column($result['ranked'], 'node_id'));
        $this->assertSame([], $result['excluded']);
    }

    public function testStaleLiveMetricsFallBackToTheAllocatedShare(): void
    {
        // Node 1 looks idle but its reading is old, and it is almost fully promised; node 2 is fresh and busy-ish.
        $result = NodePlacement::evaluate([
            $this->node(1, ['allocated_memory' => 30000, 'allocated_disk' => 450000, 'metrics' => $this->metrics(1, 0.01, 0.01, 4000)]),
            $this->node(2, ['allocated_memory' => 4000, 'allocated_disk' => 50000, 'metrics' => $this->metrics(40, 0.3, 0.2, 5)]),
        ], ['memory' => 1024, 'disk' => 1000], 300);

        $this->assertSame(2, $result['node']['node_id']);
        $bySource = [];
        foreach ($result['ranked'] as $row) {
            $bySource[$row['node_id']] = $row['source'];
        }
        $this->assertSame(NodePlacement::SOURCE_ALLOCATION, $bySource[1]);
        $this->assertSame(NodePlacement::SOURCE_LIVE, $bySource[2]);
    }

    public function testWithoutAnyMetricsTheLeastAllocatedNodeWins(): void
    {
        $result = NodePlacement::evaluate([
            $this->node(1, ['allocated_memory' => 20000, 'allocated_disk' => 100000]),
            $this->node(2, ['allocated_memory' => 8000, 'allocated_disk' => 120000]),
            $this->node(3, ['allocated_memory' => 16000, 'allocated_disk' => 20000]),
        ], ['memory' => 1024, 'disk' => 5000]);

        // 0.6 * memory share + 0.4 * disk share, including the new server.
        $this->assertSame([2, 3, 1], array_column($result['ranked'], 'node_id'));
    }

    public function testPromisedShareStopsAFreshNodeFromAttractingEveryNewServer(): void
    {
        // Same live reading, but node 1 already carries many servers that have not started using anything.
        $same = $this->metrics(20, 0.2, 0.2);
        $result = NodePlacement::evaluate([
            $this->node(1, ['allocated_memory' => 28000, 'allocated_disk' => 400000, 'metrics' => $same]),
            $this->node(2, ['allocated_memory' => 6000, 'allocated_disk' => 60000, 'metrics' => $same]),
        ], ['memory' => 1024, 'disk' => 1000]);

        $this->assertSame(2, $result['node']['node_id']);
    }

    public function testNodesReportingOnlySomeFiguresAreStillRankedLive(): void
    {
        $result = NodePlacement::evaluate([
            $this->node(1, ['metrics' => ['online' => true, 'age' => 5, 'cpu_percent' => 70.0]]),
            $this->node(2, ['metrics' => ['online' => true, 'age' => 5, 'cpu_percent' => 5.0]]),
        ], ['memory' => 512, 'disk' => 512]);

        $this->assertSame(2, $result['node']['node_id']);
        $this->assertSame(NodePlacement::SOURCE_LIVE, $result['node']['source']);
    }

    public function testAnEmptyReadingFallsBackToAllocation(): void
    {
        $result = NodePlacement::evaluate([
            $this->node(1, ['metrics' => ['online' => true, 'age' => 5, 'cpu_percent' => null, 'memory_total' => null, 'disk_total' => null]]),
        ], ['memory' => 512, 'disk' => 512]);

        $this->assertSame(NodePlacement::SOURCE_ALLOCATION, $result['node']['source']);
    }

    public function testTiesGoToTheNodeWithFewerServersThenTheLowestId(): void
    {
        $result = NodePlacement::evaluate([
            $this->node(5, ['server_count' => 3]),
            $this->node(4, ['server_count' => 3]),
            $this->node(9, ['server_count' => 1]),
        ], ['memory' => 0, 'disk' => 0]);

        $this->assertSame([9, 4, 5], array_column($result['ranked'], 'node_id'));
    }

    public function testNothingFitsGivesNoNodeAndEveryReason(): void
    {
        $result = NodePlacement::evaluate([
            $this->node(1, ['maintenance' => true]),
            $this->node(2, ['free_allocations' => 0]),
            $this->node(3, ['allocated_memory' => 32768]),
        ], ['memory' => 1024, 'disk' => 1024]);

        $this->assertNull($result['node']);
        $this->assertSame([], $result['ranked']);
        $this->assertCount(3, $result['excluded']);
    }

    public function testNoCandidatesIsNotAnError(): void
    {
        $result = NodePlacement::evaluate([], ['memory' => 1, 'disk' => 1]);

        $this->assertNull($result['node']);
        $this->assertSame([], $result['excluded']);
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private function node(int $id, array $overrides = []): array
    {
        return array_merge([
            'id' => $id,
            'name' => 'node-' . $id,
            'location_id' => 1,
            'maintenance' => false,
            'memory' => 32768,
            'memory_overallocate' => 0,
            'disk' => 500000,
            'disk_overallocate' => 0,
            'allocated_memory' => 0,
            'allocated_disk' => 0,
            'server_count' => 0,
            'free_allocations' => 10,
            'mounts_ok' => true,
            'metrics' => null,
        ], $overrides);
    }

    /**
     * @return array<string, mixed>
     */
    private function metrics(float $cpu, float $memUsed, float $diskUsed, int $age = 10, bool $online = true): array
    {
        return [
            'online' => $online,
            'age' => $age,
            'cpu_percent' => $cpu,
            'memory_used' => (int) ($memUsed * 32 * self::GB),
            'memory_total' => 32 * self::GB,
            'disk_used' => (int) ($diskUsed * 500 * self::GB),
            'disk_total' => 500 * self::GB,
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $excluded
     */
    private function reasonFor(array $excluded, int $nodeId): ?string
    {
        foreach ($excluded as $row) {
            if ($row['node_id'] === $nodeId) {
                return $row['reason'];
            }
        }

        return null;
    }
}
