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
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\RouteCollection;
use App\Controllers\Admin\PrivateNetworksController;

return function (RouteCollection $routes): void {
    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-private-networks',
        '/api/admin/private-networks',
        function (Request $request, array $args) {
            return (new PrivateNetworksController())->index($request);
        },
        Permissions::ADMIN_NODES_VIEW,
        ['GET']
    );

    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-private-networks-create',
        '/api/admin/private-networks',
        function (Request $request, array $args) {
            return (new PrivateNetworksController())->create($request);
        },
        Permissions::ADMIN_NODES_EDIT,
        ['PUT']
    );

    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-private-networks-show',
        '/api/admin/private-networks/{id}',
        function (Request $request, array $args) {
            if (!is_numeric($args['id'] ?? null) || (int) $args['id'] < 1) {
                return ApiResponse::error('Missing or invalid ID', 'INVALID_ID', 400);
            }

            return (new PrivateNetworksController())->show($request, (int) $args['id']);
        },
        Permissions::ADMIN_NODES_VIEW,
        ['GET']
    );

    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-private-networks-update',
        '/api/admin/private-networks/{id}',
        function (Request $request, array $args) {
            if (!is_numeric($args['id'] ?? null) || (int) $args['id'] < 1) {
                return ApiResponse::error('Missing or invalid ID', 'INVALID_ID', 400);
            }

            return (new PrivateNetworksController())->update($request, (int) $args['id']);
        },
        Permissions::ADMIN_NODES_EDIT,
        ['PATCH']
    );

    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-private-networks-delete',
        '/api/admin/private-networks/{id}',
        function (Request $request, array $args) {
            if (!is_numeric($args['id'] ?? null) || (int) $args['id'] < 1) {
                return ApiResponse::error('Missing or invalid ID', 'INVALID_ID', 400);
            }

            return (new PrivateNetworksController())->delete($request, (int) $args['id']);
        },
        Permissions::ADMIN_NODES_EDIT,
        ['DELETE']
    );

    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-private-networks-attach',
        '/api/admin/private-networks/{id}/servers',
        function (Request $request, array $args) {
            if (!is_numeric($args['id'] ?? null) || (int) $args['id'] < 1) {
                return ApiResponse::error('Missing or invalid ID', 'INVALID_ID', 400);
            }

            return (new PrivateNetworksController())->attachServer($request, (int) $args['id']);
        },
        Permissions::ADMIN_NODES_EDIT,
        ['POST']
    );

    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-private-networks-detach',
        '/api/admin/private-networks/{id}/servers/{serverId}',
        function (Request $request, array $args) {
            if (!is_numeric($args['id'] ?? null) || (int) $args['id'] < 1) {
                return ApiResponse::error('Missing or invalid ID', 'INVALID_ID', 400);
            }
            if (!is_numeric($args['serverId'] ?? null) || (int) $args['serverId'] < 1) {
                return ApiResponse::error('Missing or invalid ID', 'INVALID_ID', 400);
            }

            return (new PrivateNetworksController())->detachServer($request, (int) $args['id'], (int) $args['serverId']);
        },
        Permissions::ADMIN_NODES_EDIT,
        ['DELETE']
    );

    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-featherproxy-nodes',
        '/api/admin/featherproxy/nodes',
        function (Request $request, array $args) {
            return (new PrivateNetworksController())->nodes($request);
        },
        Permissions::ADMIN_NODES_VIEW,
        ['GET']
    );

    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-featherproxy-nodes-update',
        '/api/admin/featherproxy/nodes/{id}',
        function (Request $request, array $args) {
            if (!is_numeric($args['id'] ?? null) || (int) $args['id'] < 1) {
                return ApiResponse::error('Missing or invalid ID', 'INVALID_ID', 400);
            }

            return (new PrivateNetworksController())->updateNode($request, (int) $args['id']);
        },
        Permissions::ADMIN_NODES_EDIT,
        ['PATCH']
    );

    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-featherproxy-nodes-refresh',
        '/api/admin/featherproxy/nodes/{id}/refresh',
        function (Request $request, array $args) {
            if (!is_numeric($args['id'] ?? null) || (int) $args['id'] < 1) {
                return ApiResponse::error('Missing or invalid ID', 'INVALID_ID', 400);
            }

            return (new PrivateNetworksController())->refreshNode($request, (int) $args['id']);
        },
        Permissions::ADMIN_NODES_EDIT,
        ['POST']
    );

    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-featherproxy-nodes-config',
        '/api/admin/featherproxy/nodes/{id}/config',
        function (Request $request, array $args) {
            if (!is_numeric($args['id'] ?? null) || (int) $args['id'] < 1) {
                return ApiResponse::error('Missing or invalid ID', 'INVALID_ID', 400);
            }

            return (new PrivateNetworksController())->nodeConfig($request, (int) $args['id']);
        },
        Permissions::ADMIN_NODES_EDIT,
        ['GET']
    );

    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-featherproxy-push',
        '/api/admin/featherproxy/push',
        function (Request $request, array $args) {
            return (new PrivateNetworksController())->push($request);
        },
        Permissions::ADMIN_NODES_EDIT,
        ['POST']
    );

    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-featherproxy-topology',
        '/api/admin/featherproxy/topology',
        function (Request $request, array $args) {
            return (new PrivateNetworksController())->topology($request);
        },
        Permissions::ADMIN_NODES_VIEW,
        ['GET']
    );

    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-featherproxy-proxies',
        '/api/admin/featherproxy/proxies',
        function (Request $request, array $args) {
            return (new PrivateNetworksController())->proxies($request);
        },
        Permissions::ADMIN_NODES_VIEW,
        ['GET']
    );

    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-featherproxy-proxies-create',
        '/api/admin/featherproxy/proxies',
        function (Request $request, array $args) {
            return (new PrivateNetworksController())->createProxy($request);
        },
        Permissions::ADMIN_NODES_EDIT,
        ['PUT']
    );

    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-featherproxy-proxies-delete',
        '/api/admin/featherproxy/proxies/{id}',
        function (Request $request, array $args) {
            if (!is_numeric($args['id'] ?? null) || (int) $args['id'] < 1) {
                return ApiResponse::error('Missing or invalid ID', 'INVALID_ID', 400);
            }

            return (new PrivateNetworksController())->deleteProxy($request, (int) $args['id']);
        },
        Permissions::ADMIN_NODES_EDIT,
        ['DELETE']
    );
};
