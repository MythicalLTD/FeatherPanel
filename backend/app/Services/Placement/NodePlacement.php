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

/**
 * Pure placement logic for "auto" node selection: no database or network access, so the filters and
 * the ranking can be unit tested.
 *
 * Input candidates are prepared by {@see NodePlacementService}. Memory and disk values are in MB
 * (the unit used by nodes and servers). Live metrics are in bytes (what the daemon reports).
 *
 * Candidate keys: id, name, location_id, maintenance (bool), memory, memory_overallocate, disk,
 * disk_overallocate, allocated_memory, allocated_disk, server_count, free_allocations, mounts_ok (bool),
 * metrics (null or [online, age, cpu_percent, memory_used, memory_total, disk_used, disk_total]).
 */
final class NodePlacement
{
    public const REASON_MAINTENANCE = 'maintenance';
    public const REASON_LOCATION = 'location';
    public const REASON_NOT_IN_POOL = 'not_in_pool';
    public const REASON_MOUNTS = 'mounts';
    public const REASON_NO_ALLOCATION = 'no_free_allocation';
    public const REASON_MEMORY = 'memory_limit';
    public const REASON_DISK = 'disk_limit';
    public const REASON_OFFLINE = 'offline';

    public const SOURCE_LIVE = 'live';
    public const SOURCE_ALLOCATION = 'allocation';

    /** How much the live reading counts against the allocated share (new servers have no usage yet). */
    private const LIVE_WEIGHT = 0.6;
    private const ALLOCATED_WEIGHT = 0.4;

    /**
     * @param array<int, array<string, mixed>> $candidates
     * @param array{memory?: int, disk?: int, location_id?: ?int, node_ids?: ?array<int>} $request
     * @param int $maxMetricsAge seconds after which live metrics count as stale
     *
     * @return array{node: ?array<string, mixed>, ranked: array<int, array<string, mixed>>, excluded: array<int, array{node_id: int, name: string, reason: string}>}
     */
    public static function evaluate(array $candidates, array $request, int $maxMetricsAge = 300): array
    {
        $memory = max(0, (int) ($request['memory'] ?? 0));
        $disk = max(0, (int) ($request['disk'] ?? 0));
        $locationId = isset($request['location_id']) ? (int) $request['location_id'] : 0;
        $pool = empty($request['node_ids']) ? null : array_map('intval', $request['node_ids']);

        $ranked = [];
        $excluded = [];
        foreach ($candidates as $node) {
            $reason = self::exclusionReason($node, $memory, $disk, $locationId, $pool, $maxMetricsAge);
            if ($reason !== null) {
                $excluded[] = ['node_id' => (int) $node['id'], 'name' => (string) ($node['name'] ?? ''), 'reason' => $reason];
                continue;
            }
            $scored = self::score($node, $memory, $disk, $maxMetricsAge);
            $ranked[] = [
                'node_id' => (int) $node['id'],
                'name' => (string) ($node['name'] ?? ''),
                'location_id' => (int) ($node['location_id'] ?? 0),
                'score' => $scored['score'],
                'source' => $scored['source'],
                'load' => $scored['load'],
                'allocated' => $scored['allocated'],
                'server_count' => (int) ($node['server_count'] ?? 0),
                'free_allocations' => (int) ($node['free_allocations'] ?? 0),
            ];
        }

        usort($ranked, static function (array $a, array $b): int {
            // Lowest load first; equal loads go to the node with fewer servers, then the lowest id.
            return [round($a['score'], 6), $a['server_count'], $a['node_id']] <=> [round($b['score'], 6), $b['server_count'], $b['node_id']];
        });

        return ['node' => $ranked[0] ?? null, 'ranked' => $ranked, 'excluded' => $excluded];
    }

    /**
     * Whether adding $requested MB to $allocated stays within $total plus the overallocation percentage.
     * An overallocation of -1 means unlimited; a node without a limit, or a server without a limit, is never refused.
     */
    public static function fits(int $total, int $overallocate, int $allocated, int $requested): bool
    {
        if ($overallocate < 0 || $total <= 0 || $requested <= 0) {
            return true;
        }

        // Integer maths: 10000 * 1.13 is 11299.999... as a float, which would refuse an exact fill.
        return ($allocated + $requested) * 100 <= $total * (100 + $overallocate);
    }

    /**
     * @param array<string, mixed> $node
     * @param array<int>|null $pool
     */
    private static function exclusionReason(array $node, int $memory, int $disk, int $locationId, ?array $pool, int $maxMetricsAge): ?string
    {
        if (!empty($node['maintenance'])) {
            return self::REASON_MAINTENANCE;
        }
        if ($pool !== null && !in_array((int) $node['id'], $pool, true)) {
            return self::REASON_NOT_IN_POOL;
        }
        if ($locationId > 0 && (int) ($node['location_id'] ?? 0) !== $locationId) {
            return self::REASON_LOCATION;
        }
        if (array_key_exists('mounts_ok', $node) && $node['mounts_ok'] === false) {
            return self::REASON_MOUNTS;
        }
        if ((int) ($node['free_allocations'] ?? 0) <= 0) {
            return self::REASON_NO_ALLOCATION;
        }
        if (!self::fits((int) ($node['memory'] ?? 0), (int) ($node['memory_overallocate'] ?? 0), (int) ($node['allocated_memory'] ?? 0), $memory)) {
            return self::REASON_MEMORY;
        }
        if (!self::fits((int) ($node['disk'] ?? 0), (int) ($node['disk_overallocate'] ?? 0), (int) ($node['allocated_disk'] ?? 0), $disk)) {
            return self::REASON_DISK;
        }
        $metrics = $node['metrics'] ?? null;
        // Only a recent "offline" counts; an old one says nothing about the node today and gets a live look.
        if (is_array($metrics) && ($metrics['online'] ?? true) === false && is_numeric($metrics['age'] ?? null) && (int) $metrics['age'] >= 0 && (int) $metrics['age'] <= $maxMetricsAge) {
            return self::REASON_OFFLINE;
        }

        return null;
    }

    /**
     * Load score from 0 (idle) upwards; lower is better.
     *
     * Live: CPU, RAM and disk readings of the daemon host, blended with the share of the node that is
     * already promised to servers (including this one), because a server that was just created has not
     * used anything yet. Without usable live readings only the promised share is used.
     *
     * @param array<string, mixed> $node
     *
     * @return array{score: float, source: string, load: ?array<string, float>, allocated: array<string, float>}
     */
    private static function score(array $node, int $memory, int $disk, int $maxMetricsAge): array
    {
        $memTotal = (int) ($node['memory'] ?? 0);
        $diskTotal = (int) ($node['disk'] ?? 0);
        $allocated = [];
        if ($memTotal > 0) {
            $allocated['memory'] = ((int) ($node['allocated_memory'] ?? 0) + $memory) / $memTotal;
        }
        if ($diskTotal > 0) {
            $allocated['disk'] = ((int) ($node['allocated_disk'] ?? 0) + $disk) / $diskTotal;
        }
        $allocatedScore = self::weighted([
            [$allocated['memory'] ?? null, 0.6],
            [$allocated['disk'] ?? null, 0.4],
        ]);

        $live = self::liveLoad($node['metrics'] ?? null, $maxMetricsAge);
        $liveScore = $live === null ? null : self::weighted([
            [$live['cpu'] ?? null, 0.4],
            [$live['memory'] ?? null, 0.35],
            [$live['disk'] ?? null, 0.25],
        ]);

        if ($liveScore !== null) {
            $score = $allocatedScore === null
                ? $liveScore
                : self::LIVE_WEIGHT * $liveScore + self::ALLOCATED_WEIGHT * $allocatedScore;

            return ['score' => $score, 'source' => self::SOURCE_LIVE, 'load' => $live, 'allocated' => self::roundAll($allocated)];
        }

        // No readings: a node with no known limits is neutral, so it neither wins nor loses by default.
        return ['score' => $allocatedScore ?? 0.5, 'source' => self::SOURCE_ALLOCATION, 'load' => null, 'allocated' => self::roundAll($allocated)];
    }

    /**
     * @return ?array<string, float> cpu, memory and disk as 0..1 fractions, or null when stale or unusable
     */
    private static function liveLoad(mixed $metrics, int $maxMetricsAge): ?array
    {
        if (!is_array($metrics) || ($metrics['online'] ?? true) === false) {
            return null;
        }
        $age = $metrics['age'] ?? null;
        if (!is_numeric($age) || (int) $age < 0 || (int) $age > $maxMetricsAge) {
            return null;
        }
        $load = [];
        if (isset($metrics['cpu_percent']) && is_numeric($metrics['cpu_percent'])) {
            $load['cpu'] = self::clamp((float) $metrics['cpu_percent'] / 100);
        }
        if ((float) ($metrics['memory_total'] ?? 0) > 0 && isset($metrics['memory_used'])) {
            $load['memory'] = self::clamp((float) $metrics['memory_used'] / (float) $metrics['memory_total']);
        }
        if ((float) ($metrics['disk_total'] ?? 0) > 0 && isset($metrics['disk_used'])) {
            $load['disk'] = self::clamp((float) $metrics['disk_used'] / (float) $metrics['disk_total']);
        }

        // Daemons that report only some figures still count; one that reports nothing does not.
        return $load === [] ? null : $load;
    }

    /**
     * Weighted mean of the parts that are present (weights are re-normalised); null when none are.
     *
     * @param array<int, array{0: ?float, 1: float}> $parts
     */
    private static function weighted(array $parts): ?float
    {
        $sum = 0.0;
        $weights = 0.0;
        foreach ($parts as [$value, $weight]) {
            if ($value === null) {
                continue;
            }
            $sum += $value * $weight;
            $weights += $weight;
        }

        return $weights > 0 ? $sum / $weights : null;
    }

    private static function clamp(float $value): float
    {
        return max(0.0, min(1.0, $value));
    }

    /**
     * @param array<string, float> $values
     *
     * @return array<string, float>
     */
    private static function roundAll(array $values): array
    {
        return array_map(static fn (float $v): float => round($v, 4), $values);
    }
}
