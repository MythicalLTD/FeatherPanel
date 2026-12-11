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

namespace App\Services\Bandwidth;

use App\Chat\Node;
use App\Services\Wings\Wings;
use App\Helpers\ServerBandwidth;
use App\Helpers\DaemonCapabilities;
use App\Chat\ServerBandwidth as BandwidthStore;

/**
 * Traffic of one game server for the owner and admin pages: the stored days from
 * the panel, topped up with what the node has counted since the last collection,
 * the current quota period and the speed limit state reported by Wings.
 */
class ServerBandwidthReport
{
    public const MAX_DAYS = 90;

    private const WINGS_TIMEOUT = 4;

    /**
     * @param array<string, mixed> $server server row
     *
     * @return array<string, mixed>
     */
    public static function build(array $server, int $days = 30, bool $live = true, ?int $now = null): array
    {
        $now ??= time();
        $days = max(1, min(self::MAX_DAYS, $days));
        $settings = ServerBandwidth::settings();
        $period = (string) $settings['period'];
        $periodStart = ServerBandwidth::periodStart($period, $now);
        $from = gmdate('Y-m-d', $now - ($days - 1) * 86400);
        $readFrom = min($from, $periodStart);

        $merged = [];
        foreach (BandwidthStore::daily((int) $server['id'], $readFrom) as $row) {
            $merged[$row['date']] = ['rx_bytes' => $row['rx_bytes'], 'tx_bytes' => $row['tx_bytes']];
        }

        $node = !empty($server['node_id']) ? Node::getNodeById((int) $server['node_id']) : null;
        $nodeSupported = $node !== null && DaemonCapabilities::fromNode($node)->supports(DaemonCapabilities::FEATURE_BANDWIDTH);
        $status = null;
        $nodeState = $nodeSupported ? 'not_checked' : 'unsupported';
        if ($live && $nodeSupported && !empty($server['uuid'])) {
            $span = (int) round(((int) strtotime(gmdate('Y-m-d', $now) . ' 00:00:00 UTC') - (int) strtotime($readFrom . ' 00:00:00 UTC')) / 86400) + 1;
            $answer = self::fetch($node, (string) $server['uuid'], max(1, min(100, $span)));
            $nodeState = $answer === null ? 'unavailable' : 'ok';
            if ($answer !== null) {
                // Wings has today's traffic up to now; the panel copy can be up to one collection behind.
                foreach ($answer['days'] as $day) {
                    $current = $merged[$day['date']] ?? ['rx_bytes' => 0, 'tx_bytes' => 0];
                    $merged[$day['date']] = [
                        'rx_bytes' => max($current['rx_bytes'], $day['rx_bytes']),
                        'tx_bytes' => max($current['tx_bytes'], $day['tx_bytes']),
                    ];
                }
                $status = $answer['status'];
            }
        }
        ksort($merged);

        $series = [];
        $total = ['rx_bytes' => 0, 'tx_bytes' => 0];
        $periodUsage = ['rx_bytes' => 0, 'tx_bytes' => 0];
        foreach ($merged as $date => $c) {
            if ($date >= $periodStart) {
                $periodUsage['rx_bytes'] += $c['rx_bytes'];
                $periodUsage['tx_bytes'] += $c['tx_bytes'];
            }
            if ($date >= $from) {
                $series[] = ['date' => (string) $date, 'rx_bytes' => $c['rx_bytes'], 'tx_bytes' => $c['tx_bytes']];
                $total['rx_bytes'] += $c['rx_bytes'];
                $total['tx_bytes'] += $c['tx_bytes'];
            }
        }

        $bonusBytes = ServerBandwidth::quotaGb($server, $settings) > 0 ? ServerBandwidth::bonusGb($server, $settings, $now) * ServerBandwidth::GB : 0;
        $quotaBytes = ServerBandwidth::effectiveQuotaGb($server, $settings, $now) * ServerBandwidth::GB;
        $rates = ServerBandwidth::rateLimitsMbit($server, $settings);
        $counted = ServerBandwidth::counted((string) $settings['count'], $periodUsage['rx_bytes'], $periodUsage['tx_bytes']);

        return [
            'enabled' => $settings['enabled'],
            'timezone' => 'UTC',
            'from' => $from,
            'to' => gmdate('Y-m-d', $now),
            'days' => $series,
            'total' => $total,
            'period' => [
                'type' => $period,
                'start' => $periodStart,
                'rx_bytes' => $periodUsage['rx_bytes'],
                'tx_bytes' => $periodUsage['tx_bytes'],
                'count' => $settings['count'],
                'counted_bytes' => $counted,
                'quota_bytes' => $quotaBytes,
                'bonus_bytes' => $bonusBytes,
                'percent' => $quotaBytes > 0 ? round($counted * 100 / $quotaBytes, 1) : null,
                'exceeded' => $quotaBytes > 0 && $counted >= $quotaBytes,
                'action' => $settings['action'],
                'warn_percent' => $settings['warn_percent'],
            ],
            'rate_limit' => [
                'mbit' => ServerBandwidth::rateLimitMbit($server, $settings),
                'in_mbit' => $rates['in'],
                'out_mbit' => $rates['out'],
                'throttle_mbit' => $settings['throttle_mbit'],
                'active_mbit' => isset($status['rate_limit']['active_mbit']) ? (int) $status['rate_limit']['active_mbit'] : null,
                'active_in_mbit' => isset($status['rate_limit']['active']['in_mbit']) ? (int) $status['rate_limit']['active']['in_mbit'] : null,
                'active_out_mbit' => isset($status['rate_limit']['active']['out_mbit']) ? (int) $status['rate_limit']['active']['out_mbit'] : null,
                'throttled' => (bool) ($status['rate_limit']['throttled'] ?? false),
                'supported_on_node' => isset($status['rate_limit']['supported']) ? (bool) $status['rate_limit']['supported'] : null,
            ],
            'node' => [
                'state' => $nodeState,
            ],
        ];
    }

    /**
     * Ask the node for the server's traffic. Null when the node is unreachable or
     * runs a Wings version without bandwidth support (404).
     *
     * @param array<string, mixed> $node
     *
     * @return array{days: array<int, array{date: string, rx_bytes: int, tx_bytes: int}>, status: array<string, mixed>}|null
     */
    private static function fetch(array $node, string $uuid, int $days): ?array
    {
        try {
            $response = Wings::fromNode($node, self::WINGS_TIMEOUT)
                ->getConnection()
                ->get('/api/servers/' . rawurlencode($uuid) . '/bandwidth?days=' . $days, [], 1);
        } catch (\Throwable $e) {
            return null;
        }
        if (!is_array($response['days'] ?? null)) {
            return null;
        }
        $out = [];
        foreach ($response['days'] as $day) {
            if (!is_array($day) || !is_string($day['date'] ?? null) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $day['date']) !== 1) {
                continue;
            }
            $out[] = ['date' => $day['date'], 'rx_bytes' => max(0, (int) ($day['rx_bytes'] ?? 0)), 'tx_bytes' => max(0, (int) ($day['tx_bytes'] ?? 0))];
        }

        return ['days' => $out, 'status' => is_array($response['status'] ?? null) ? $response['status'] : []];
    }
}
