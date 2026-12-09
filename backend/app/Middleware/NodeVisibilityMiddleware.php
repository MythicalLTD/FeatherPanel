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

namespace App\Middleware;

use App\Chat\Server;
use App\Chat\WebSpace;
use App\Chat\VmInstance;
use App\Helpers\ApiResponse;
use App\Services\NodeVisibilityService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Enforces node visibility on every admin endpoint whose path identifies a node.
 * The corresponding index endpoints are filtered in their model queries.
 */
final class NodeVisibilityMiddleware implements MiddlewareInterface
{
    public function handle(Request $request, callable $next): Response
    {
        $path = $request->getPathInfo();

        if (preg_match('#^/api/admin/servers/([^/]+)(?:/|$)#', $path, $matches) === 1 && is_numeric($matches[1])) {
            $server = Server::getServerById((int) $matches[1]);
            if (!$server || !NodeVisibilityService::canViewNode($request->attributes->get('user'), 'wings', (int) ($server['node_id'] ?? 0))) {
                return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
            }

            return $next($request);
        }
        if (preg_match('#^/api/admin/servers/external/([^/]+)(?:/|$)#', $path, $matches) === 1) {
            $server = Server::getServerByExternalId(rawurldecode($matches[1]));
            if (!$server || !NodeVisibilityService::canViewNode($request->attributes->get('user'), 'wings', (int) ($server['node_id'] ?? 0))) {
                return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
            }

            return $next($request);
        }
        if (preg_match('#^/api/admin/webspaces/external/([^/]+)(?:/|$)#', $path, $matches) === 1) {
            $space = WebSpace::getByExternalId(rawurldecode($matches[1]));
            if (!$space || !NodeVisibilityService::canViewNode($request->attributes->get('user'), 'web', (int) ($space['web_node_id'] ?? 0))) {
                return ApiResponse::error('WebSpace not found', 'WEBSPACE_NOT_FOUND', 404);
            }

            return $next($request);
        }
        if (preg_match('#^/api/admin/webspaces/([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})(?:/|$)#i', $path, $matches) === 1) {
            $space = WebSpace::getByUuid($matches[1]);
            if (!$space || !NodeVisibilityService::canViewNode($request->attributes->get('user'), 'web', (int) ($space['web_node_id'] ?? 0))) {
                return ApiResponse::error('WebSpace not found', 'WEBSPACE_NOT_FOUND', 404);
            }

            return $next($request);
        }

        $nodeType = null;
        $id = null;
        $vmInstanceId = null;

        if (
            (preg_match('#^/api/admin/vm-instances/([^/]+)(?:/|$)#', $path, $matches) === 1 && is_numeric($matches[1]))
            || (preg_match('#^/api/admin/vm-capacity/([^/]+)/migrate(?:/|$)#', $path, $matches) === 1 && is_numeric($matches[1]))
        ) {
            $vmInstanceId = (int) $matches[1];
        }

        if ($vmInstanceId !== null) {
            $instance = VmInstance::getById($vmInstanceId);
            if (!$instance || !NodeVisibilityService::canViewNode($request->attributes->get('user'), 'vm', (int) ($instance['vm_node_id'] ?? 0))) {
                return ApiResponse::error('VM instance not found', 'VM_INSTANCE_NOT_FOUND', 404);
            }

            return $next($request);
        }

        foreach (
            [
                'wings' => '#^/api/admin/nodes/([^/]+)(?:/|$)#',
                'vm' => '#^/api/admin/vm-nodes/([^/]+)(?:/|$)#',
                'web' => '#^/api/admin/web-nodes/([^/]+)(?:/|$)#',
            ] as $type => $pattern
        ) {
            if (preg_match($pattern, $path, $matches) === 1 && is_numeric($matches[1])) {
                $nodeType = $type;
                $id = (int) $matches[1];
                break;
            }
        }

        if ($nodeType === null || $id === null) {
            return $next($request);
        }

        if (!NodeVisibilityService::canViewNode($request->attributes->get('user'), $nodeType, $id)) {
            // Use 404 instead of 403 so callers cannot probe hidden node IDs.
            return ApiResponse::error('Node not found', 'NODE_NOT_FOUND', 404);
        }

        return $next($request);
    }
}
