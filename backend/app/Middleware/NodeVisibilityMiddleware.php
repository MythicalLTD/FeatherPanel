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
        $nodeType = null;
        $id = null;

        foreach ([
            'wings' => '#^/api/admin/nodes/([0-9]+)(?:/|$)#',
            'vm' => '#^/api/admin/vm-nodes/([0-9]+)(?:/|$)#',
            'web' => '#^/api/admin/web-nodes/([0-9]+)(?:/|$)#',
        ] as $type => $pattern) {
            if (preg_match($pattern, $path, $matches) === 1) {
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
