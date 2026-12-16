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
use App\Helpers\ApiResponse;
use App\Services\Wings\Wings;
use OpenApi\Attributes as OA;
use App\Helpers\DaemonCapabilities;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/** Read-only Network Manager status for one FeatherWings node.. */
class NodeNetworkManagerController
{
    #[OA\Get(
        path: '/api/admin/nodes/{id}/network-manager',
        summary: 'Network Manager status',
        description: 'Read-only host network inventory, protected listeners, allocation conflicts, FeatherProxy status and topology drift for a node.',
        tags: ['Admin - Nodes'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [
            new OA\Response(response: 200, description: 'Network Manager status returned'),
            new OA\Response(response: 404, description: 'Node not found'),
            new OA\Response(response: 501, description: 'Not supported by this daemon'),
            new OA\Response(response: 502, description: 'The node could not be reached'),
        ]
    )]
    public function status(Request $request, int $id): Response
    {
        $node = Node::getNodeById($id);
        if (!$node) {
            return ApiResponse::error('Node not found', 'NODE_NOT_FOUND', 404);
        }
        if (!DaemonCapabilities::fromNode($node)->supports(DaemonCapabilities::FEATURE_NETWORK_MANAGER)) {
            return DaemonCapabilities::unsupportedResponse($node, DaemonCapabilities::FEATURE_NETWORK_MANAGER);
        }
        try {
            $status = Wings::fromNode($node, 30)->getConnection()->get('/api/network/manager/status', [], 1);
        } catch (\Throwable $e) {
            App::getInstance(true)->getLogger()->warning('Network Manager status failed for node ' . $id . ': ' . $e->getMessage());

            return ApiResponse::error('Could not reach the node Network Manager', 'NETWORK_MANAGER_NODE_UNREACHABLE', 502);
        }

        return ApiResponse::success(['status' => $status], 'Network Manager status', 200);
    }
}
