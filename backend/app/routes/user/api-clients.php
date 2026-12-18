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
use App\Controllers\User\User\ApiClientController;

return function (RouteCollection $routes): void {

    App::getInstance(true)->registerAuthRoute(
        $routes,
        'user-api-clients',
        '/api/user/api-clients',
        function (Request $request) {
            return (new ApiClientController())->getApiClients($request);
        },
        ['GET']
    );

    App::getInstance(true)->registerAuthRoute(
        $routes,
        'user-api-client-create',
        '/api/user/api-clients',
        function (Request $request) {
            return (new ApiClientController())->createApiClient($request);
        },
        ['POST'],
        Rate::perMinute(10), // Default: Admin can override in ratelimit.json
        'user-api-clients'
    );

    App::getInstance(true)->registerAuthRoute(
        $routes,
        'user-api-client-calagopus-create',
        '/api/user/api-clients/calagopus/create',
        function (Request $request) {
            return (new ApiClientController())->calagopusCreate($request);
        },
        ['POST'],
        Rate::perMinute(10),
        'user-api-clients'
    );

    App::getInstance(true)->registerAuthRoute(
        $routes,
        'user-api-client-calagopus-find',
        '/api/user/api-clients/calagopus/find',
        function (Request $request) {
            return (new ApiClientController())->calagopusFindByKeyStart($request);
        },
        ['GET'],
        Rate::perMinute(30),
        'user-api-clients'
    );

    App::getInstance(true)->registerAuthRoute(
        $routes,
        'user-api-client-calagopus-update-permissions',
        '/api/user/api-clients/calagopus/update-permissions',
        function (Request $request) {
            return (new ApiClientController())->calagopusUpdatePermissions($request);
        },
        ['POST'],
        Rate::perMinute(20),
        'user-api-clients'
    );

    App::getInstance(true)->registerAuthRoute(
        $routes,
        'user-api-client-permissions',
        '/api/user/api-clients/permissions',
        function (Request $request) {
            return (new ApiClientController())->getGrantablePermissions($request);
        },
        ['GET'],
        Rate::perMinute(60),
        'user-api-clients'
    );

    App::getInstance(true)->registerAuthRoute(
        $routes,
        'user-api-client-get',
        '/api/user/api-clients/{id}',
        function (Request $request, array $args) {
            $id = (int) ($args['id'] ?? 0);
            if ($id <= 0) {
                return ApiResponse::error('Missing or invalid API client ID', 'INVALID_API_CLIENT_ID', 400);
            }

            return (new ApiClientController())->getApiClient($request, $id);
        },
        ['GET']
    );

    App::getInstance(true)->registerAuthRoute(
        $routes,
        'user-api-client-update',
        '/api/user/api-clients/{id}',
        function (Request $request, array $args) {
            $id = (int) ($args['id'] ?? 0);
            if ($id <= 0) {
                return ApiResponse::error('Missing or invalid API client ID', 'INVALID_API_CLIENT_ID', 400);
            }

            return (new ApiClientController())->updateApiClient($request, $id);
        },
        ['PUT'],
        Rate::perMinute(10), // Default: Admin can override in ratelimit.json
        'user-api-clients'
    );

    App::getInstance(true)->registerAuthRoute(
        $routes,
        'user-api-client-patch',
        '/api/user/api-clients/{id}',
        function (Request $request, array $args) {
            $id = (int) ($args['id'] ?? 0);
            if ($id <= 0) {
                return ApiResponse::error('Missing or invalid API client ID', 'INVALID_API_CLIENT_ID', 400);
            }

            return (new ApiClientController())->updateApiClient($request, $id);
        },
        ['PATCH'],
        Rate::perMinute(10), // Default: Admin can override in ratelimit.json
        'user-api-clients'
    );

    App::getInstance(true)->registerAuthRoute(
        $routes,
        'user-api-client-delete',
        '/api/user/api-clients/{id}',
        function (Request $request, array $args) {
            $id = (int) ($args['id'] ?? 0);
            if ($id <= 0) {
                return ApiResponse::error('Missing or invalid API client ID', 'INVALID_API_CLIENT_ID', 400);
            }

            return (new ApiClientController())->deleteApiClient($request, $id);
        },
        ['DELETE'],
        Rate::perMinute(10), // Default: Admin can override in ratelimit.json
        'user-api-clients'
    );

    App::getInstance(true)->registerAuthRoute(
        $routes,
        'user-api-client-regenerate-keys',
        '/api/user/api-clients/{id}/regenerate',
        function (Request $request, array $args) {
            $id = (int) ($args['id'] ?? 0);
            if ($id <= 0) {
                return ApiResponse::error('Missing or invalid API client ID', 'INVALID_API_CLIENT_ID', 400);
            }

            return (new ApiClientController())->regenerateApiKeys($request, $id);
        },
        ['POST'],
        Rate::perMinute(5), // Default: Admin can override in ratelimit.json
        'user-api-clients'
    );

    App::getInstance(true)->registerAuthRoute(
        $routes,
        'user-api-client-activities',
        '/api/user/api-clients/activities',
        function (Request $request) {
            return (new ApiClientController())->getApiClientActivities($request);
        },
        ['GET'],
        Rate::perMinute(30), // Default: Admin can override in ratelimit.json
        'user-api-clients'
    );

    App::getInstance(true)->registerApiRoute(
        $routes,
        'user-api-client-validate',
        '/api/user/api-clients/validate',
        function (Request $request) {
            return (new ApiClientController())->validateApiClient($request);
        },
        ['POST'],
        // Unauthenticated public-key probe - stricter than the default user-api-clients bucket.
        Rate::perMinute(10),
        'user-api-clients-validate'
    );

    App::getInstance(true)->registerAuthRoute(
        $routes,
        'user-api-client-oauth2-metadata',
        '/api/user/api-clients/oauth2/metadata',
        function (Request $request) {
            return (new ApiClientController())->oauth2Metadata($request);
        },
        ['GET'],
        Rate::perMinute(30),
        'user-api-clients-oauth2'
    );

    App::getInstance(true)->registerAuthRoute(
        $routes,
        'user-api-client-oauth2-authorize',
        '/api/user/api-clients/oauth2/authorize',
        function (Request $request) {
            return (new ApiClientController())->oauth2Authorize($request);
        },
        ['GET'],
        Rate::perMinute(30),
        'user-api-clients-oauth2'
    );

    App::getInstance(true)->registerAuthRoute(
        $routes,
        'user-api-client-oauth2-approve',
        '/api/user/api-clients/oauth2/authorize/approve',
        function (Request $request) {
            return (new ApiClientController())->oauth2Approve($request);
        },
        ['POST'],
        Rate::perMinute(30),
        'user-api-clients-oauth2'
    );

    App::getInstance(true)->registerAuthRoute(
        $routes,
        'user-api-client-oauth2-deny',
        '/api/user/api-clients/oauth2/authorize/deny',
        function (Request $request) {
            return (new ApiClientController())->oauth2Deny($request);
        },
        ['POST'],
        Rate::perMinute(30),
        'user-api-clients-oauth2'
    );

    App::getInstance(true)->registerApiRoute(
        $routes,
        'user-api-client-oauth2-token',
        '/api/user/api-clients/oauth2/token',
        function (Request $request) {
            return (new ApiClientController())->oauth2Token($request);
        },
        ['POST'],
        Rate::perMinute(30),
        'user-api-clients-oauth2'
    );

    App::getInstance(true)->registerApiRoute(
        $routes,
        'user-api-client-oauth2-device',
        '/api/user/api-clients/oauth2/device',
        function (Request $request) {
            return (new ApiClientController())->oauth2DeviceStart($request);
        },
        ['POST'],
        Rate::perMinute(10),
        'user-api-clients-oauth2-device'
    );

    App::getInstance(true)->registerApiRoute(
        $routes,
        'user-api-client-oauth2-device-token',
        '/api/user/api-clients/oauth2/device/token',
        function (Request $request) {
            return (new ApiClientController())->oauth2DeviceToken($request);
        },
        ['POST'],
        Rate::perMinute(20),
        'user-api-clients-oauth2-device'
    );

    App::getInstance(true)->registerAuthRoute(
        $routes,
        'user-api-client-oauth2-device-claim',
        '/api/user/api-clients/oauth2/device/claim',
        function (Request $request) {
            return (new ApiClientController())->oauth2DeviceClaim($request);
        },
        ['GET'],
        Rate::perMinute(30),
        'user-api-clients-oauth2-device'
    );
};
