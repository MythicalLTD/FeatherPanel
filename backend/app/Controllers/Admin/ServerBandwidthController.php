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

namespace App\Controllers\Admin;

use App\Chat\Node;
use App\Chat\Server;
use App\Helpers\ApiResponse;
use OpenApi\Attributes as OA;
use App\Helpers\ServerBandwidth;
use App\Services\NodeVisibilityService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use App\Chat\ServerBandwidth as BandwidthStore;
use App\Services\Bandwidth\ServerBandwidthReport;

/**
 * Game server network traffic for admins: one server, or the whole panel per day,
 * per node and the busiest servers. Days are UTC.
 */
class ServerBandwidthController
{
    public const MAX_OVERVIEW_DAYS = 366;

    #[OA\Get(
        path: '/api/admin/servers/{id}/bandwidth',
        summary: 'Bandwidth of one server',
        description: 'Network traffic per UTC day, the current quota period, the speed limit and the per-server overrides.',
        tags: ['Admin - Servers'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'days', in: 'query', required: false, schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 90, default: 30)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Bandwidth retrieved'),
            new OA\Response(response: 404, description: 'Server not found'),
        ]
    )]
    public function server(Request $request, int $id): Response
    {
        $server = Server::getServerById($id);
        if (!$server || !NodeVisibilityService::canViewNode($request->attributes->get('user'), 'wings', (int) ($server['node_id'] ?? 0))) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }
        $report = ServerBandwidthReport::build($server, (int) $request->query->get('days', '30'));
        $report['overrides'] = [
            'bandwidth_limit_gb' => isset($server['bandwidth_limit_gb']) ? (int) $server['bandwidth_limit_gb'] : null,
            'bandwidth_rate_limit_mbit' => isset($server['bandwidth_rate_limit_mbit']) ? (int) $server['bandwidth_rate_limit_mbit'] : null,
            'bandwidth_rate_limit_in_mbit' => isset($server['bandwidth_rate_limit_in_mbit']) ? (int) $server['bandwidth_rate_limit_in_mbit'] : null,
            'bandwidth_rate_limit_out_mbit' => isset($server['bandwidth_rate_limit_out_mbit']) ? (int) $server['bandwidth_rate_limit_out_mbit'] : null,
            'bandwidth_bonus_gb' => ServerBandwidth::bonusGb($server) ?: null,
        ];
        $settings = ServerBandwidth::settings();
        $report['defaults'] = [
            'quota_gb' => $settings['quota_gb'],
            'rate_limit_mbit' => $settings['rate_limit_mbit'],
        ];

        return ApiResponse::success($report, 'Bandwidth retrieved', 200);
    }

    #[OA\Get(
        path: '/api/admin/bandwidth',
        summary: 'Game server bandwidth overview',
        description: 'Traffic of all game servers per UTC day, per node and the busiest servers, as collected from the nodes every 15 minutes. Rows of deleted servers are kept in the totals.',
        tags: ['Admin - Servers'],
        parameters: [
            new OA\Parameter(name: 'days', in: 'query', required: false, schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 366, default: 30)),
            new OA\Parameter(name: 'node_id', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Bandwidth retrieved'),
            new OA\Response(response: 404, description: 'Node not found'),
        ]
    )]
    public function overview(Request $request): Response
    {
        $days = max(1, min(self::MAX_OVERVIEW_DAYS, (int) $request->query->get('days', '30')));
        // Admins limited to some nodes only see the traffic of those nodes.
        $allowedNodeIds = NodeVisibilityService::getEffectiveAllowedNodeIds($request->attributes->get('user'), 'wings');
        $nodeId = null;
        $rawNode = $request->query->get('node_id');
        if ($rawNode !== null && $rawNode !== '') {
            if (
                !is_numeric($rawNode) || (int) $rawNode <= 0 || Node::getNodeById((int) $rawNode) === null
                || ($allowedNodeIds !== null && !in_array((int) $rawNode, $allowedNodeIds, true))
            ) {
                return ApiResponse::error('Node not found', 'NODE_NOT_FOUND', 404);
            }
            $nodeId = (int) $rawNode;
        }

        $now = time();
        $from = gmdate('Y-m-d', $now - ($days - 1) * 86400);
        $today = gmdate('Y-m-d', $now);
        $monthStart = gmdate('Y-m-01', $now);

        $daily = BandwidthStore::overallDaily(min($from, $monthStart), $nodeId, $allowedNodeIds);
        $series = [];
        $total = ['rx_bytes' => 0, 'tx_bytes' => 0];
        $todayTotal = ['rx_bytes' => 0, 'tx_bytes' => 0];
        $monthTotal = ['rx_bytes' => 0, 'tx_bytes' => 0];
        foreach ($daily as $row) {
            if ($row['date'] >= $from) {
                $series[] = $row;
                $total['rx_bytes'] += $row['rx_bytes'];
                $total['tx_bytes'] += $row['tx_bytes'];
            }
            if ($row['date'] >= $monthStart) {
                $monthTotal['rx_bytes'] += $row['rx_bytes'];
                $monthTotal['tx_bytes'] += $row['tx_bytes'];
            }
            if ($row['date'] === $today) {
                $todayTotal = ['rx_bytes' => $row['rx_bytes'], 'tx_bytes' => $row['tx_bytes']];
            }
        }

        $nodes = BandwidthStore::perNode($from, $allowedNodeIds);
        if ($nodeId !== null) {
            $nodes = array_values(array_filter($nodes, static fn (array $n): bool => $n['node_id'] === $nodeId));
        }

        return ApiResponse::success([
            'timezone' => 'UTC',
            'from' => $from,
            'to' => $today,
            'node_id' => $nodeId,
            'days' => $series,
            'total' => $total,
            'today' => $todayTotal,
            'this_month' => $monthTotal,
            'nodes' => $nodes,
            'top_servers' => BandwidthStore::topServers($from, 10, $nodeId, $allowedNodeIds),
            'settings' => ServerBandwidth::settings(),
        ], 'Bandwidth retrieved', 200);
    }
}
