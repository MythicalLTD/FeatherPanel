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
use App\SubuserPermissions;
use App\Helpers\ApiResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\RouteCollection;
use App\Controllers\User\Server\PluginServerSettingsController;

return function (RouteCollection $routes): void {

    App::getInstance(true)->registerServerRoute(
        $routes,
        'session-server-plugin-settings-get',
        '/api/user/servers/{uuidShort}/plugins/{identifier}/settings',
        function (Request $request, array $args) {
            $uuidShort = $args['uuidShort'] ?? null;
            $identifier = $args['identifier'] ?? null;
            if (!$uuidShort || !$identifier) {
                return ApiResponse::error('Missing or invalid parameters', 'INVALID_PARAMETERS', 400);
            }

            return (new PluginServerSettingsController())->show($request, $args);
        },
        'uuidShort',
        ['GET'],
        Rate::perMinute(60),
        'user-server-plugin-settings',
        SubuserPermissions::STARTUP_READ,
    );

    App::getInstance(true)->registerServerRoute(
        $routes,
        'session-server-plugin-settings-update',
        '/api/user/servers/{uuidShort}/plugins/{identifier}/settings',
        function (Request $request, array $args) {
            $uuidShort = $args['uuidShort'] ?? null;
            $identifier = $args['identifier'] ?? null;
            if (!$uuidShort || !$identifier) {
                return ApiResponse::error('Missing or invalid parameters', 'INVALID_PARAMETERS', 400);
            }

            return (new PluginServerSettingsController())->update($request, $args);
        },
        'uuidShort',
        ['PUT'],
        Rate::perMinute(30),
        'user-server-plugin-settings',
        SubuserPermissions::STARTUP_UPDATE,
    );
};
