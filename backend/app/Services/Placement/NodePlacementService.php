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

namespace App\Services\Placement;

use App\App;
use App\Chat\Node;
use App\Chat\Mount;
use App\Chat\Database;
use App\Chat\Allocation;
use App\Config\ConfigInterface;
use App\Helpers\NodeStatusHelper;

/**
 * Picks the node (and a free allocation on it) for a new game server when the caller asks for "auto".
 *
 * Reads what the panel already knows: nodes and their limits, what servers have been promised on each,
 * free allocations, and the last health reading stored by the node health cron
 * (featherpanel_node_health). Nodes without a fresh reading are probed live (same probe as the status
 * page); nodes that cannot be probed or report no usage are ranked by their promised share only.
 * The ranking itself is in {@see NodePlacement}.
 */
final class NodePlacementService
{
    public const MODE_AUTO = 'auto';
    public const DEFAULT_MAX_METRICS_AGE = 300;
    public const MIN_METRICS_AGE = 30;
    public const MAX_METRICS_AGE = 3600;
    public const LOCK_NAME = 'featherpanel_auto_node_placement';

    /** @var (callable(array<int, array<string, mixed>>): array<int, array<string, mixed>>)|null test hook for the live probe */
    private static $prober;

    /**
     * @param (callable(array<int, array<string, mixed>>): array<int, array<string, mixed>>)|null $prober
     */
    public static function setProber(?callable $prober): void
    {
        self::$prober = $prober;
    }

    public static function isEnabled(): bool
    {
        return self::flag(ConfigInterface::SERVER_AUTO_NODE_ENABLED, 'true');
    }

    /** Auto is the default only while it is enabled. */
    public static function isDefault(): bool
    {
        return self::isEnabled() && self::flag(ConfigInterface::SERVER_AUTO_NODE_DEFAULT, 'false');
    }

    public static function maxMetricsAge(): int
    {
        $value = (int) App::getInstance(true)->getConfig()->getSetting(
            ConfigInterface::SERVER_AUTO_NODE_METRICS_MAX_AGE,
            (string) self::DEFAULT_MAX_METRICS_AGE
        );

        return max(self::MIN_METRICS_AGE, min(self::MAX_METRICS_AGE, $value > 0 ? $value : self::DEFAULT_MAX_METRICS_AGE));
    }

    /**
     * Rank the nodes for a server with these limits.
     *
     * @param int[]|null $nodeIds optional pool: only these nodes are considered
     * @param int[] $mountIds mounts the server will get; a node must allow each of them
     *
     * @return array{node: ?array<string, mixed>, ranked: array<int, array<string, mixed>>, excluded: array<int, array{node_id: int, name: string, reason: string}>}
     */
    public static function place(int $memory, int $disk, ?int $locationId = null, ?array $nodeIds = null, array $mountIds = []): array
    {
        $nodes = Node::getAllNodes();
        if ($nodes === []) {
            return ['node' => null, 'ranked' => [], 'excluded' => []];
        }

        $ids = array_map(static fn (array $n): int => (int) $n['id'], $nodes);
        $usage = self::allocatedByNode($ids);
        $freeAllocations = self::freeAllocationsByNode($ids);
        $health = self::healthByNode($ids);
        $maxAge = self::maxMetricsAge();

        $candidates = [];
        foreach ($nodes as $node) {
            $id = (int) $node['id'];
            $mountsOk = true;
            foreach ($mountIds as $mountId) {
                if (!Mount::mountAppliesToNode((int) $mountId, $id)) {
                    $mountsOk = false;
                    break;
                }
            }
            $candidates[$id] = [
                'id' => $id,
                'name' => (string) ($node['name'] ?? ''),
                'location_id' => (int) ($node['location_id'] ?? 0),
                'maintenance' => in_array((string) ($node['maintenance_mode'] ?? 'false'), ['true', '1'], true),
                'memory' => (int) ($node['memory'] ?? 0),
                'memory_overallocate' => (int) ($node['memory_overallocate'] ?? 0),
                'disk' => (int) ($node['disk'] ?? 0),
                'disk_overallocate' => (int) ($node['disk_overallocate'] ?? 0),
                'allocated_memory' => $usage[$id]['memory'] ?? 0,
                'allocated_disk' => $usage[$id]['disk'] ?? 0,
                'server_count' => $usage[$id]['servers'] ?? 0,
                'free_allocations' => $freeAllocations[$id] ?? 0,
                'mounts_ok' => $mountsOk,
                'metrics' => $health[$id] ?? null,
            ];
        }

        $request = ['memory' => $memory, 'disk' => $disk, 'location_id' => $locationId, 'node_ids' => $nodeIds];
        $result = NodePlacement::evaluate(array_values($candidates), $request, $maxAge);

        // Nodes that passed every filter but have no fresh reading get a live look before ranking.
        $byId = [];
        foreach ($nodes as $node) {
            $byId[(int) $node['id']] = $node;
        }
        $probeNodes = [];
        foreach ($result['ranked'] as $row) {
            if ($row['source'] !== NodePlacement::SOURCE_LIVE && isset($byId[$row['node_id']])) {
                $probeNodes[] = $byId[$row['node_id']];
            }
        }
        if ($probeNodes !== []) {
            foreach (self::probe($probeNodes) as $id => $metrics) {
                $candidates[(int) $id]['metrics'] = $metrics;
            }
            $result = NodePlacement::evaluate(array_values($candidates), $request, $maxAge);
        }

        return $result;
    }

    /**
     * Pick a free allocation on the node. The lowest IP and port goes first so the choice is predictable.
     *
     * @return ?array<string, mixed> allocation row, or null when the node has none left
     */
    public static function pickAllocation(int $nodeId): ?array
    {
        $ids = Allocation::pickFreeAllocationIdsForNode($nodeId, 1);
        if ($ids === []) {
            return null;
        }

        return Allocation::getAllocationById((int) $ids[0]);
    }

    /**
     * Serialise "choose a node, then claim its allocation" between concurrent creates so two requests
     * cannot both see the same free slot or the same spare capacity.
     */
    public static function acquireLock(int $waitSeconds = 10): ?PlacementLock
    {
        return PlacementLock::acquire(Database::getPdoConnection(), self::LOCK_NAME, $waitSeconds);
    }

    /**
     * @param int[] $ids
     *
     * @return array<int, array{memory: int, disk: int, servers: int}>
     */
    private static function allocatedByNode(array $ids): array
    {
        $pdo = Database::getPdoConnection();
        $in = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare('SELECT node_id, COUNT(*) AS servers, COALESCE(SUM(memory), 0) AS memory, COALESCE(SUM(disk), 0) AS disk
            FROM featherpanel_servers WHERE node_id IN (' . $in . ') GROUP BY node_id');
        $stmt->execute($ids);
        $out = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $out[(int) $row['node_id']] = ['memory' => (int) $row['memory'], 'disk' => (int) $row['disk'], 'servers' => (int) $row['servers']];
        }

        return $out;
    }

    /**
     * @param int[] $ids
     *
     * @return array<int, int>
     */
    private static function freeAllocationsByNode(array $ids): array
    {
        $pdo = Database::getPdoConnection();
        $in = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare('SELECT node_id, COUNT(*) AS free FROM featherpanel_allocations WHERE server_id IS NULL AND node_id IN (' . $in . ') GROUP BY node_id');
        $stmt->execute($ids);
        $out = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $out[(int) $row['node_id']] = (int) $row['free'];
        }

        return $out;
    }

    /**
     * Last reading per node from the health cron. Age is in seconds.
     *
     * @param int[] $ids
     *
     * @return array<int, array<string, mixed>>
     */
    private static function healthByNode(array $ids): array
    {
        $pdo = Database::getPdoConnection();
        $in = implode(',', array_fill(0, count($ids), '?'));
        try {
            $stmt = $pdo->prepare('SELECT node_id, online, TIMESTAMPDIFF(SECOND, last_checked_at, NOW()) AS age, cpu_percent, memory_used, memory_total, disk_used, disk_total
                FROM featherpanel_node_health WHERE last_checked_at IS NOT NULL AND node_id IN (' . $in . ')');
            $stmt->execute($ids);
            $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\PDOException) {
            return []; // Older panel without the health table: everything is probed live.
        }
        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row['node_id']] = [
                'online' => (int) $row['online'] === 1,
                'age' => (int) $row['age'],
                'cpu_percent' => $row['cpu_percent'] !== null ? (float) $row['cpu_percent'] : null,
                'memory_used' => $row['memory_used'] !== null ? (int) $row['memory_used'] : null,
                'memory_total' => $row['memory_total'] !== null ? (int) $row['memory_total'] : null,
                'disk_used' => $row['disk_used'] !== null ? (int) $row['disk_used'] : null,
                'disk_total' => $row['disk_total'] !== null ? (int) $row['disk_total'] : null,
            ];
        }

        return $out;
    }

    /**
     * Live probe of nodes without a usable reading.
     *
     * @param array<int, array<string, mixed>> $nodes node rows
     *
     * @return array<int, array<string, mixed>> node id => metrics in the shape NodePlacement expects
     */
    private static function probe(array $nodes): array
    {
        try {
            $probes = self::$prober !== null ? (self::$prober)($nodes) : NodeStatusHelper::probeNodesUtilization($nodes);
        } catch (\Throwable) {
            return [];
        }
        $out = [];
        foreach ($nodes as $node) {
            $id = (int) $node['id'];
            $probe = $probes[$id] ?? null;
            if (!is_array($probe)) {
                continue;
            }
            $u = is_array($probe['utilization'] ?? null) ? $probe['utilization'] : [];
            if (($probe['status'] ?? '') !== 'healthy' || $u === []) {
                $out[$id] = ['online' => false, 'age' => 0];
                continue;
            }
            $out[$id] = [
                'online' => true,
                'age' => 0,
                'cpu_percent' => isset($u['cpu_percent']) ? (float) $u['cpu_percent'] : null,
                'memory_used' => isset($u['memory_used']) ? (int) $u['memory_used'] : null,
                'memory_total' => isset($u['memory_total']) ? (int) $u['memory_total'] : null,
                'disk_used' => isset($u['disk_used']) ? (int) $u['disk_used'] : null,
                'disk_total' => isset($u['disk_total']) ? (int) $u['disk_total'] : null,
            ];
        }

        return $out;
    }

    private static function flag(string $key, string $default): bool
    {
        return App::getInstance(true)->getConfig()->getSetting($key, $default) === 'true';
    }
}
