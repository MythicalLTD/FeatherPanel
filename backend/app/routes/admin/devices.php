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

use App\App;
use App\Permissions;
use App\Helpers\ApiResponse;
use App\Controllers\Admin\DevicesController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\RouteCollection;

return function (RouteCollection $routes): void {
    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-devices',
        '/api/admin/devices',
        function (Request $request) {
            return (new DevicesController())->index($request);
        },
        Permissions::ADMIN_NODES_VIEW,
        ['GET']
    );

    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-devices-create',
        '/api/admin/devices',
        function (Request $request) {
            return (new DevicesController())->create($request);
        },
        Permissions::ADMIN_NODES_EDIT,
        ['PUT']
    );

    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-devices-show',
        '/api/admin/devices/{id}',
        function (Request $request, array $args) {
            $id = $args['id'] ?? null;
            if (!is_numeric($id) || (int) $id < 1) {
                return ApiResponse::error('Missing or invalid ID', 'INVALID_ID', 400);
            }

            return (new DevicesController())->show($request, (int) $id);
        },
        Permissions::ADMIN_NODES_VIEW,
        ['GET']
    );

    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-devices-update',
        '/api/admin/devices/{id}',
        function (Request $request, array $args) {
            $id = $args['id'] ?? null;
            if (!is_numeric($id) || (int) $id < 1) {
                return ApiResponse::error('Missing or invalid ID', 'INVALID_ID', 400);
            }

            return (new DevicesController())->update($request, (int) $id);
        },
        Permissions::ADMIN_NODES_EDIT,
        ['PATCH']
    );

    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-devices-delete',
        '/api/admin/devices/{id}',
        function (Request $request, array $args) {
            $id = $args['id'] ?? null;
            if (!is_numeric($id) || (int) $id < 1) {
                return ApiResponse::error('Missing or invalid ID', 'INVALID_ID', 400);
            }

            return (new DevicesController())->delete($request, (int) $id);
        },
        Permissions::ADMIN_NODES_EDIT,
        ['DELETE']
    );

    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-devices-nodes',
        '/api/admin/devices/{id}/nodes',
        function (Request $request, array $args) {
            $id = $args['id'] ?? null;
            if (!is_numeric($id) || (int) $id < 1) {
                return ApiResponse::error('Missing or invalid ID', 'INVALID_ID', 400);
            }

            return (new DevicesController())->setNodes($request, (int) $id);
        },
        Permissions::ADMIN_NODES_EDIT,
        ['PUT']
    );

    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-devices-servers-attach',
        '/api/admin/devices/{id}/servers',
        function (Request $request, array $args) {
            $id = $args['id'] ?? null;
            if (!is_numeric($id) || (int) $id < 1) {
                return ApiResponse::error('Missing or invalid ID', 'INVALID_ID', 400);
            }

            return (new DevicesController())->attachServer($request, (int) $id);
        },
        Permissions::ADMIN_NODES_EDIT,
        ['POST']
    );

    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-devices-servers-detach',
        '/api/admin/devices/{id}/servers/{serverId}',
        function (Request $request, array $args) {
            $id = $args['id'] ?? null;
            if (!is_numeric($id) || (int) $id < 1) {
                return ApiResponse::error('Missing or invalid ID', 'INVALID_ID', 400);
            }
            $serverId = $args['serverId'] ?? null;
            if (!is_numeric($serverId) || (int) $serverId < 1) {
                return ApiResponse::error('Missing or invalid ID', 'INVALID_ID', 400);
            }

            return (new DevicesController())->detachServer($request, (int) $id, (int) $serverId);
        },
        Permissions::ADMIN_NODES_EDIT,
        ['DELETE']
    );
};
