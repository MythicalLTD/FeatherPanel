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
        // The router matches the decoded path, so classify the same form.
        $path = rawurldecode($request->getPathInfo());

        if (
            str_starts_with($path, '/api/admin/servers/')
            && !str_starts_with($path, '/api/admin/servers/external/')
            && is_numeric($request->attributes->get('id') ?? $request->attributes->get('serverId'))
        ) {
            $server = Server::getServerById((int) ($request->attributes->get('id') ?? $request->attributes->get('serverId')));
            if (!$server || !NodeVisibilityService::canViewNode($request->attributes->get('user'), 'wings', (int) ($server['node_id'] ?? 0))) {
                return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
            }

            return $next($request);
        }
        if (str_starts_with($path, '/api/admin/servers/external/') && is_string($request->attributes->get('externalId'))) {
            $server = Server::getServerByExternalId((string) $request->attributes->get('externalId'));
            if (!$server || !NodeVisibilityService::canViewNode($request->attributes->get('user'), 'wings', (int) ($server['node_id'] ?? 0))) {
                return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
            }

            return $next($request);
        }
        if (str_starts_with($path, '/api/admin/webspaces/external/') && is_string($request->attributes->get('externalId'))) {
            $space = WebSpace::getByExternalId((string) $request->attributes->get('externalId'));
            if (!$space || !NodeVisibilityService::canViewNode($request->attributes->get('user'), 'web', (int) ($space['web_node_id'] ?? 0))) {
                return ApiResponse::error('WebSpace not found', 'WEBSPACE_NOT_FOUND', 404);
            }

            return $next($request);
        }
        if (str_starts_with($path, '/api/admin/webspaces/') && is_string($request->attributes->get('uuid'))) {
            $space = WebSpace::getByUuid((string) $request->attributes->get('uuid'));
            if (!$space || !NodeVisibilityService::canViewNode($request->attributes->get('user'), 'web', (int) ($space['web_node_id'] ?? 0))) {
                return ApiResponse::error('WebSpace not found', 'WEBSPACE_NOT_FOUND', 404);
            }

            return $next($request);
        }

        $nodeType = null;
        $id = null;
        $vmInstanceId = null;

        if (
            (str_starts_with($path, '/api/admin/vm-instances/') && is_numeric($request->attributes->get('id')))
            || (preg_match('#^/api/admin/vm-capacity/[^/]+/migrate(?:/|$)#', $path) === 1 && is_numeric($request->attributes->get('id')))
        ) {
            $vmInstanceId = (int) $request->attributes->get('id');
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
            if (preg_match($pattern, $path) === 1 && is_numeric($request->attributes->get('id'))) {
                $nodeType = $type;
                $id = (int) $request->attributes->get('id');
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
