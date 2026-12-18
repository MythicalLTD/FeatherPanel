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
use App\Controllers\User\Server\ServerDevicesController;

return function (RouteCollection $routes): void {
    App::getInstance(true)->registerServerRoute(
        $routes,
        'user-server-devices',
        '/api/user/servers/{uuidShort}/devices',
        function (Request $request, array $args) {
            return (new ServerDevicesController())->index($request, (string) ($args['uuidShort'] ?? ''));
        },
        'uuidShort',
        ['GET'],
        Rate::perMinute(60),
        'user-server-devices'
    );

    App::getInstance(true)->registerServerRoute(
        $routes,
        'user-server-devices-attach',
        '/api/user/servers/{uuidShort}/devices/{deviceId}/attach',
        function (Request $request, array $args) {
            $id = $args['deviceId'] ?? null;
            if (!is_numeric($id) || (int) $id < 1) {
                return ApiResponse::error('Missing or invalid ID', 'INVALID_ID', 400);
            }

            return (new ServerDevicesController())->attach($request, (string) ($args['uuidShort'] ?? ''), (int) $id);
        },
        'uuidShort',
        ['POST'],
        Rate::perMinute(20),
        'user-server-devices-change'
    );

    App::getInstance(true)->registerServerRoute(
        $routes,
        'user-server-devices-detach',
        '/api/user/servers/{uuidShort}/devices/{deviceId}/detach',
        function (Request $request, array $args) {
            $id = $args['deviceId'] ?? null;
            if (!is_numeric($id) || (int) $id < 1) {
                return ApiResponse::error('Missing or invalid ID', 'INVALID_ID', 400);
            }

            return (new ServerDevicesController())->detach($request, (string) ($args['uuidShort'] ?? ''), (int) $id);
        },
        'uuidShort',
        ['DELETE'],
        Rate::perMinute(20),
        'user-server-devices-change'
    );
};
