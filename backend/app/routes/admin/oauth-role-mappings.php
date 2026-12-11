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
use App\Controllers\Admin\OAuthRoleMappingsController;

return function (RouteCollection $routes): void {
    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-oauth-role-mappings',
        '/api/admin/oauth-role-mappings',
        function (Request $request) {
            return (new OAuthRoleMappingsController())->index($request);
        },
        Permissions::ADMIN_SETTINGS_VIEW,
    );

    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-oauth-role-mappings-create',
        '/api/admin/oauth-role-mappings',
        function (Request $request) {
            return (new OAuthRoleMappingsController())->create($request);
        },
        Permissions::ADMIN_SETTINGS_EDIT,
        ['POST']
    );

    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-oauth-role-mappings-update',
        '/api/admin/oauth-role-mappings/{id}',
        function (Request $request, array $args) {
            $id = (int) ($args['id'] ?? 0);
            if ($id <= 0) {
                return ApiResponse::error('Missing or invalid mapping ID', 'INVALID_ID', 400);
            }

            return (new OAuthRoleMappingsController())->update($request, $id);
        },
        Permissions::ADMIN_SETTINGS_EDIT,
        ['PATCH']
    );

    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-oauth-role-mappings-delete',
        '/api/admin/oauth-role-mappings/{id}',
        function (Request $request, array $args) {
            $id = (int) ($args['id'] ?? 0);
            if ($id <= 0) {
                return ApiResponse::error('Missing or invalid mapping ID', 'INVALID_ID', 400);
            }

            return (new OAuthRoleMappingsController())->delete($request, $id);
        },
        Permissions::ADMIN_SETTINGS_EDIT,
        ['DELETE']
    );
};
