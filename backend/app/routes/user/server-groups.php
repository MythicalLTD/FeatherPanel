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
use RateLimit\Rate;
use App\Helpers\ApiResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\RouteCollection;
use App\Controllers\User\Dashboard\ServerGroupsController;

return function (RouteCollection $routes): void {
    App::getInstance(true)->registerAuthRoute(
        $routes,
        'user-server-groups',
        '/api/user/server-groups',
        function (Request $request) {
            return (new ServerGroupsController())->index($request);
        },
        ['GET'],
        Rate::perMinute(120), // Default: Admin can override in ratelimit.json
        'user-server-groups'
    );

    App::getInstance(true)->registerAuthRoute(
        $routes,
        'user-server-groups-create',
        '/api/user/server-groups',
        function (Request $request) {
            return (new ServerGroupsController())->store($request);
        },
        ['POST'],
        Rate::perMinute(30), // Default: Admin can override in ratelimit.json
        'user-server-groups-write'
    );

    App::getInstance(true)->registerAuthRoute(
        $routes,
        'user-server-groups-order',
        '/api/user/server-groups/order',
        function (Request $request) {
            return (new ServerGroupsController())->reorder($request);
        },
        ['PUT'],
        Rate::perMinute(60), // Default: Admin can override in ratelimit.json
        'user-server-groups-write'
    );

    App::getInstance(true)->registerAuthRoute(
        $routes,
        'user-server-groups-update',
        '/api/user/server-groups/{id}',
        function (Request $request, array $args) {
            $id = (int) ($args['id'] ?? 0);
            if ($id <= 0) {
                return ApiResponse::error('Missing or invalid group ID', 'INVALID_ID', 400);
            }

            return (new ServerGroupsController())->update($request, $id);
        },
        ['PATCH'],
        Rate::perMinute(60), // Default: Admin can override in ratelimit.json
        'user-server-groups-write'
    );

    App::getInstance(true)->registerAuthRoute(
        $routes,
        'user-server-groups-delete',
        '/api/user/server-groups/{id}',
        function (Request $request, array $args) {
            $id = (int) ($args['id'] ?? 0);
            if ($id <= 0) {
                return ApiResponse::error('Missing or invalid group ID', 'INVALID_ID', 400);
            }

            return (new ServerGroupsController())->destroy($request, $id);
        },
        ['DELETE'],
        Rate::perMinute(30), // Default: Admin can override in ratelimit.json
        'user-server-groups-write'
    );

    App::getInstance(true)->registerAuthRoute(
        $routes,
        'user-server-groups-servers-set',
        '/api/user/server-groups/{id}/servers',
        function (Request $request, array $args) {
            $id = (int) ($args['id'] ?? 0);
            if ($id <= 0) {
                return ApiResponse::error('Missing or invalid group ID', 'INVALID_ID', 400);
            }

            return (new ServerGroupsController())->setServers($request, $id);
        },
        ['PUT'],
        Rate::perMinute(60), // Default: Admin can override in ratelimit.json
        'user-server-groups-write'
    );

    App::getInstance(true)->registerAuthRoute(
        $routes,
        'user-server-groups-servers-attach',
        '/api/user/server-groups/{id}/servers',
        function (Request $request, array $args) {
            $id = (int) ($args['id'] ?? 0);
            if ($id <= 0) {
                return ApiResponse::error('Missing or invalid group ID', 'INVALID_ID', 400);
            }

            return (new ServerGroupsController())->attach($request, $id);
        },
        ['POST'],
        Rate::perMinute(120), // Default: Admin can override in ratelimit.json
        'user-server-groups-write'
    );

    App::getInstance(true)->registerAuthRoute(
        $routes,
        'user-server-groups-servers-detach',
        '/api/user/server-groups/{id}/servers/{server}',
        function (Request $request, array $args) {
            $id = (int) ($args['id'] ?? 0);
            if ($id <= 0) {
                return ApiResponse::error('Missing or invalid group ID', 'INVALID_ID', 400);
            }

            return (new ServerGroupsController())->detach($request, $id, (string) ($args['server'] ?? ''));
        },
        ['DELETE'],
        Rate::perMinute(120), // Default: Admin can override in ratelimit.json
        'user-server-groups-write'
    );
};
