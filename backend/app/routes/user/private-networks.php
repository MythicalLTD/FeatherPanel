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
use App\Controllers\User\Networks\PrivateNetworkController;

return function (RouteCollection $routes): void {
    App::getInstance(true)->registerAuthRoute(
        $routes,
        'user-private-networks',
        '/api/user/private-networks',
        function (Request $request) {
            return (new PrivateNetworkController())->index($request);
        },
        ['GET'],
        Rate::perMinute(60),
        'user-private-networks'
    );

    App::getInstance(true)->registerAuthRoute(
        $routes,
        'user-private-networks-create',
        '/api/user/private-networks',
        function (Request $request) {
            return (new PrivateNetworkController())->create($request);
        },
        ['PUT'],
        Rate::perMinute(10),
        'user-private-networks-change'
    );

    App::getInstance(true)->registerAuthRoute(
        $routes,
        'user-private-networks-show',
        '/api/user/private-networks/{uuid}',
        function (Request $request, array $args) {
            return (new PrivateNetworkController())->show($request, (string) ($args['uuid'] ?? ''));
        },
        ['GET'],
        Rate::perMinute(60),
        'user-private-networks'
    );

    App::getInstance(true)->registerAuthRoute(
        $routes,
        'user-private-networks-update',
        '/api/user/private-networks/{uuid}',
        function (Request $request, array $args) {
            return (new PrivateNetworkController())->update($request, (string) ($args['uuid'] ?? ''));
        },
        ['PATCH'],
        Rate::perMinute(20),
        'user-private-networks-change'
    );

    App::getInstance(true)->registerAuthRoute(
        $routes,
        'user-private-networks-delete',
        '/api/user/private-networks/{uuid}',
        function (Request $request, array $args) {
            return (new PrivateNetworkController())->delete($request, (string) ($args['uuid'] ?? ''));
        },
        ['DELETE'],
        Rate::perMinute(20),
        'user-private-networks-change'
    );
};
