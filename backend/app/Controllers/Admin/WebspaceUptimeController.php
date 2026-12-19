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

use App\Chat\Database;
use App\Helpers\ApiResponse;
use OpenApi\Attributes as OA;
use App\Services\NodeVisibilityService;
use App\Services\NodeAlerts\NodeAlertPolicy;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use App\Services\NodeAlerts\WebspaceUptimeService;

/**
 * Website uptime list: current state, last check and recent uptime of every WebSpace.
 */
class WebspaceUptimeController
{
    #[OA\Get(path: '/api/admin/webspaces/uptime', summary: 'Website uptime', tags: ['Admin - WebSpaces'])]
    public function index(Request $request): Response
    {
        $page = max(1, (int) $request->query->get('page', 1));
        $limit = max(1, min(100, (int) $request->query->get('limit', 25)));
        $pdo = Database::getPdoConnection();
        $scope = '1 = 1';
        $allowed = NodeVisibilityService::getEffectiveAllowedNodeIds($request->attributes->get('user'), 'web');
        if ($allowed !== null) {
            $scope = $allowed === [] ? '1 = 0' : 'w.web_node_id IN (' . implode(',', array_map('intval', $allowed)) . ')';
        }
        $state = "COALESCE(u.state, 'unknown')";
        $from = ' FROM featherpanel_webspaces w
            JOIN featherpanel_web_nodes n ON n.id = w.web_node_id
            LEFT JOIN featherpanel_webspace_uptime u ON u.webspace_id = w.id
            LEFT JOIN featherpanel_web_node_health h ON h.web_node_id = w.web_node_id
            WHERE ' . $scope;

        $summary = array_fill_keys(WebspaceUptimeService::STATES, 0);
        foreach ($pdo->query('SELECT ' . $state . ' AS state, COUNT(*) AS total' . $from . ' GROUP BY 1')->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $summary[$row['state']] = (int) $row['total'];
        }
        $nodes = $pdo->query('SELECT DISTINCT n.name, h.online, h.uptime_supported' . $from . ' AND (h.online = 0 OR h.uptime_supported = 0) ORDER BY n.name')->fetchAll(\PDO::FETCH_ASSOC);

        $where = '';
        $params = [];
        $filter = (string) $request->query->get('state', '');
        if (in_array($filter, WebspaceUptimeService::STATES, true)) {
            $where .= ' AND ' . $state . ' = :state';
            $params['state'] = $filter;
        }
        $search = trim((string) $request->query->get('search', ''));
        if ($search !== '') {
            $where .= ' AND (w.name LIKE :search1 OR w.domains LIKE :search2)';
            $params['search1'] = $params['search2'] = '%' . addcslashes(mb_substr($search, 0, 100), '%_\\') . '%';
        }
        $count = $pdo->prepare('SELECT COUNT(*)' . $from . $where);
        $count->execute($params);
        $total = (int) $count->fetchColumn();
        $stmt = $pdo->prepare(
            'SELECT w.id, w.uuid, w.name, w.domains, n.name AS web_node_name, h.online AS node_online, ' . $state . ' AS state,
                u.http_code, u.response_time_ms, u.error, u.down_since, u.last_checked_at' . $from . $where
            . ' ORDER BY FIELD(' . $state . ", 'down', 'unknown', 'up', 'paused'), w.name, w.id LIMIT " . $limit . ' OFFSET ' . (($page - 1) * $limit)
        );
        $stmt->execute($params);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        $uptime = $this->uptime($pdo, array_map(static fn (array $row): int => (int) $row['id'], $rows));

        return ApiResponse::success([
            'items' => array_map(static function (array $row) use ($uptime): array {
                $domains = json_decode((string) ($row['domains'] ?? ''), true);

                return [
                    'uuid' => $row['uuid'],
                    'name' => $row['name'],
                    'domain' => is_array($domains) && is_string($domains[0] ?? null) ? $domains[0] : null,
                    'web_node_name' => $row['web_node_name'],
                    'node_online' => $row['node_online'] === null ? null : (int) $row['node_online'] === 1,
                    'state' => $row['state'],
                    'http_code' => $row['http_code'] !== null ? (int) $row['http_code'] : null,
                    'response_time_ms' => $row['response_time_ms'] !== null ? (int) $row['response_time_ms'] : null,
                    'error' => $row['error'] ?: null,
                    'down_since' => $row['down_since'],
                    'last_checked_at' => $row['last_checked_at'],
                    'uptime_7d' => $uptime[(int) $row['id']][0] ?? null,
                    'uptime_30d' => $uptime[(int) $row['id']][1] ?? null,
                ];
            }, $rows),
            'summary' => $summary,
            'offline_nodes' => array_values(array_column(array_filter($nodes, static fn (array $n): bool => (int) $n['online'] === 0), 'name')),
            'outdated_nodes' => array_values(array_column(array_filter($nodes, static fn (array $n): bool => (int) $n['online'] === 1), 'name')),
            'alerts_enabled' => NodeAlertPolicy::get()['enabled'] && NodeAlertPolicy::get()['webspace_down_enabled'],
            'pagination' => [
                'current_page' => $page,
                'per_page' => $limit,
                'total_records' => $total,
                'total_pages' => (int) ceil($total / $limit),
                'has_next' => $page * $limit < $total,
                'has_prev' => $page > 1,
            ],
        ], 'Website uptime loaded');
    }

    /**
     * @param list<int> $ids
     *
     * @return array<int, array{0: float|null, 1: float|null}> site => [7 days, 30 days]
     */
    private function uptime(\PDO $pdo, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $recent = 'day > CURRENT_DATE - INTERVAL 7 DAY';
        $rows = $pdo->query(
            'SELECT webspace_id, SUM(IF(' . $recent . ', up_checks, 0)) AS up7, SUM(IF(' . $recent . ', down_checks, 0)) AS down7,
                SUM(up_checks) AS up30, SUM(down_checks) AS down30
             FROM featherpanel_webspace_uptime_daily
             WHERE day > CURRENT_DATE - INTERVAL 30 DAY AND webspace_id IN (' . implode(',', $ids) . ') GROUP BY webspace_id'
        )->fetchAll(\PDO::FETCH_ASSOC);
        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row['webspace_id']] = [
                WebspaceUptimeService::percent((int) $row['up7'], (int) $row['down7']),
                WebspaceUptimeService::percent((int) $row['up30'], (int) $row['down30']),
            ];
        }

        return $out;
    }
}
