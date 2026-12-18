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

use App\App;
use App\Chat\Node;
use App\Chat\Activity;
use App\Helpers\ApiResponse;
use OpenApi\Attributes as OA;
use App\Helpers\DaemonCapabilities;
use App\CloudFlare\CloudFlareRealIP;
use Symfony\Component\HttpFoundation\Request;
use App\Services\Wings\AllocationFirewallSync;
use Symfony\Component\HttpFoundation\Response;
use App\Services\Wings\Exceptions\WingsRequestException;

/**
 * Status and manual reconcile of the firewall rules FeatherWings derives from
 * server allocations.
 */
class NodeAllocationFirewallController
{
    #[OA\Get(
        path: '/api/admin/nodes/{id}/allocation-firewall',
        summary: 'Allocation firewall status',
        description: 'Live status of the firewall rules the node derives from server allocations: backend, firewall managers found on the host and, for IPv4 and IPv6, whether the rules match the allocations. Reading the status never changes the rules.',
        tags: ['Admin - Nodes'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', description: 'Node ID', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Status returned'),
            new OA\Response(response: 404, description: 'Node not found'),
            new OA\Response(response: 501, description: 'Not supported by this daemon'),
            new OA\Response(response: 502, description: 'The node could not be reached or does not know the endpoint'),
        ]
    )]
    public function status(Request $request, int $id): Response
    {
        $node = Node::getNodeById($id);
        if (!$node) {
            return ApiResponse::error('Node not found', 'NODE_NOT_FOUND', 404);
        }
        if (!DaemonCapabilities::fromNode($node)->supports(DaemonCapabilities::FEATURE_ALLOC_FIREWALL)) {
            return DaemonCapabilities::unsupportedResponse($node, DaemonCapabilities::FEATURE_ALLOC_FIREWALL);
        }

        try {
            $status = AllocationFirewallSync::status($node);
        } catch (\Throwable $e) {
            return $this->wingsError($e, $id, 'status');
        }

        return ApiResponse::success([
            'panel' => $this->panelSettings($node),
            'status' => $status,
        ], 'Allocation firewall status', 200);
    }

    #[OA\Post(
        path: '/api/admin/nodes/{id}/allocation-firewall/reconcile',
        summary: 'Reconcile allocation firewall',
        description: 'Ask the node to bring its firewall rules in line with the server allocations now. With dry_run=true nothing changes and the planned changes are returned.',
        tags: ['Admin - Nodes'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', description: 'Node ID', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'dry_run', in: 'query', description: 'Only report the planned changes', required: false, schema: new OA\Schema(type: 'boolean')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Reconcile finished (or planned)'),
            new OA\Response(response: 404, description: 'Node not found'),
            new OA\Response(response: 501, description: 'Not supported by this daemon'),
            new OA\Response(response: 502, description: 'The node could not be reached or the reconcile failed'),
        ]
    )]
    public function reconcile(Request $request, int $id): Response
    {
        $admin = $request->attributes->get('user');
        $node = Node::getNodeById($id);
        if (!$node) {
            return ApiResponse::error('Node not found', 'NODE_NOT_FOUND', 404);
        }
        if (!DaemonCapabilities::fromNode($node)->supports(DaemonCapabilities::FEATURE_ALLOC_FIREWALL)) {
            return DaemonCapabilities::unsupportedResponse($node, DaemonCapabilities::FEATURE_ALLOC_FIREWALL);
        }

        $dryRun = filter_var($request->query->get('dry_run', false), FILTER_VALIDATE_BOOLEAN);

        // A real sync first pushes the saved toggle and backend, so a node that
        // was offline when the node was saved catches up without another save.
        $settingsSync = null;
        if (!$dryRun) {
            $settingsSync = AllocationFirewallSync::pushSettings($node);
            if (!$settingsSync['applied'] && ($settingsSync['code'] ?? '') === 'ALLOCATION_FIREWALL_NODE_UNREACHABLE') {
                return ApiResponse::error('Could not reach the node', 'ALLOCATION_FIREWALL_NODE_UNREACHABLE', 502);
            }
        }

        try {
            $plan = AllocationFirewallSync::reconcile($node, $dryRun);
        } catch (\Throwable $e) {
            return $this->wingsError($e, $id, $dryRun ? 'dry run' : 'reconcile');
        }

        if (!$dryRun) {
            Activity::createActivity([
                'user_uuid' => $admin['uuid'] ?? null,
                'name' => 'node_allocation_firewall_reconcile',
                'context' => 'Reconciled allocation firewall rules on node: ' . $node['name'],
                'ip_address' => CloudFlareRealIP::getRealIP(),
            ]);
        }

        $data = [
            'panel' => $this->panelSettings($node),
            'plan' => $plan,
        ];
        if ($settingsSync !== null) {
            $data['settings_sync'] = $settingsSync;
        }

        return ApiResponse::success($data, $dryRun ? 'Planned allocation firewall changes' : 'Allocation firewall reconciled', 200);
    }

    /**
     * @param array<string, mixed> $node
     *
     * @return array{enabled: bool, backend: string}
     */
    private function panelSettings(array $node): array
    {
        return [
            'enabled' => !empty($node['allocation_firewall_enabled']),
            'backend' => Node::allocationFirewallBackend($node),
        ];
    }

    private function wingsError(\Throwable $e, int $id, string $what): Response
    {
        if ($e instanceof WingsRequestException && $e->getCode() === 404) {
            return ApiResponse::error('This Wings version does not support the allocation firewall; update Wings on the node', 'ALLOCATION_FIREWALL_UNSUPPORTED_VERSION', 502);
        }
        if ($e instanceof WingsRequestException && is_array($e->getResponseBody())) {
            // A failed reconcile still returns the plan with its error.
            $body = $e->getResponseBody();
            if (isset($body['families'])) {
                return ApiResponse::error(
                    'The node could not apply the allocation firewall rules: ' . (string) ($body['error'] ?? 'unknown error'),
                    'ALLOCATION_FIREWALL_RECONCILE_FAILED',
                    502,
                    ['plan' => $body]
                );
            }
        }
        App::getInstance(true)->getLogger()->error('Allocation firewall ' . $what . ' failed for node ' . $id . ': ' . $e->getMessage());

        return ApiResponse::error('Could not reach the node', 'ALLOCATION_FIREWALL_NODE_UNREACHABLE', 502);
    }
}
