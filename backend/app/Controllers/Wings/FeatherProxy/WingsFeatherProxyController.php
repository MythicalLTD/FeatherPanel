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

namespace App\Controllers\Wings\FeatherProxy;

use App\Chat\NodeMeshKey;
use App\Helpers\ApiResponse;
use OpenApi\Attributes as OA;
use App\Services\FeatherProxy\Ipam;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use App\Services\FeatherProxy\FeatherProxyService;

/**
 * GET /api/remote/featherproxy/topology: a node's FeatherProxy agent pulls the topology, so a
 * node that missed a push catches up by itself. The agent authenticates with the node's Wings
 * token and sends its WireGuard public key, which is how a new node joins the mesh.
 */
class WingsFeatherProxyController
{
    #[OA\Get(path: '/api/remote/featherproxy/topology', summary: 'Topology for a FeatherProxy agent', tags: ['Wings - FeatherProxy'], responses: [new OA\Response(response: 200, description: 'Topology'), new OA\Response(response: 304, description: 'Not modified')])]
    public function topology(Request $request): Response
    {
        $node = $request->attributes->get('wings_node');
        if (!is_array($node)) {
            return ApiResponse::error('Invalid Wings authentication', 'INVALID_WINGS_AUTH', 403);
        }
        $nodeId = (int) $node['id'];
        $asked = trim((string) $request->query->get('node', ''));
        if ($asked !== '' && $asked !== (string) $node['uuid']) {
            return ApiResponse::error('node_id in the agent configuration must be ' . $node['uuid'], 'FEATHERPROXY_NODE_MISMATCH', 400);
        }
        $key = NodeMeshKey::getByNodeId($nodeId);
        if ($key === null || !$key['enabled']) {
            return ApiResponse::error('FeatherProxy is not enabled for this node', 'FEATHERPROXY_DISABLED', 404);
        }

        $update = ['last_seen_at' => gmdate('Y-m-d H:i:s')];
        $publicKey = trim((string) $request->headers->get('X-FeatherProxy-Public-Key', ''));
        $keyChanged = $publicKey !== '' && Ipam::isWireGuardKey($publicKey) && $publicKey !== $key['public_key'];
        if ($keyChanged) {
            $update['public_key'] = $publicKey;
        }
        $applied = $request->query->get('revision');
        if (is_numeric($applied)) {
            $update['applied_revision'] = (int) $applied;
        }
        NodeMeshKey::upsert($nodeId, $update);
        if ($keyChanged) {
            // Every other node needs the new peer: push to them now.
            FeatherProxyService::pushQuietly();
        }

        $revision = FeatherProxyService::revision();
        if ($revision === 0) {
            $revision = FeatherProxyService::bump();
        }
        if (is_numeric($applied) && (int) $applied === $revision) {
            return new Response('', 304);
        }

        return ApiResponse::success(FeatherProxyService::topology($revision), 'Topology', 200);
    }
}
