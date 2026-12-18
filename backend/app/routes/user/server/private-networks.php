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
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\RouteCollection;
use App\Controllers\User\Server\ServerPrivateNetworksController;

return function (RouteCollection $routes): void {
    App::getInstance(true)->registerServerRoute(
        $routes,
        'user-server-private-networks',
        '/api/user/servers/{uuidShort}/private-networks',
        function (Request $request, array $args) {
            return (new ServerPrivateNetworksController())->index($request, (string) ($args['uuidShort'] ?? ''));
        },
        'uuidShort',
        ['GET'],
        Rate::perMinute(60),
        'user-server-private-networks'
    );

    App::getInstance(true)->registerServerRoute(
        $routes,
        'user-server-private-networks-attach',
        '/api/user/servers/{uuidShort}/private-networks/{networkUuid}',
        function (Request $request, array $args) {
            return (new ServerPrivateNetworksController())->attach($request, (string) ($args['uuidShort'] ?? ''), (string) ($args['networkUuid'] ?? ''));
        },
        'uuidShort',
        ['POST'],
        Rate::perMinute(20),
        'user-server-private-networks-change'
    );

    App::getInstance(true)->registerServerRoute(
        $routes,
        'user-server-private-networks-detach',
        '/api/user/servers/{uuidShort}/private-networks/{networkUuid}',
        function (Request $request, array $args) {
            return (new ServerPrivateNetworksController())->detach($request, (string) ($args['uuidShort'] ?? ''), (string) ($args['networkUuid'] ?? ''));
        },
        'uuidShort',
        ['DELETE'],
        Rate::perMinute(20),
        'user-server-private-networks-change'
    );
};
