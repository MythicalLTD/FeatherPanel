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
use App\Controllers\Admin\SpellConfigurationsController;

return function (RouteCollection $routes): void {
    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-spell-configurations-options',
        '/api/admin/spell-configurations/scope-options',
        function (Request $request) {
            return (new SpellConfigurationsController())->options($request);
        },
        Permissions::ADMIN_SPELLS_VIEW,
        ['GET']
    );
    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-spell-configurations-preview',
        '/api/admin/spell-configurations/preview',
        function (Request $request) {
            return (new SpellConfigurationsController())->preview($request);
        },
        Permissions::ADMIN_SPELLS_VIEW,
        ['POST']
    );
    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-spell-configurations',
        '/api/admin/spell-configurations',
        function (Request $request) {
            return (new SpellConfigurationsController())->index($request);
        },
        Permissions::ADMIN_SPELLS_VIEW,
        ['GET']
    );
    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-spell-configurations-create',
        '/api/admin/spell-configurations',
        function (Request $request) {
            return (new SpellConfigurationsController())->create($request);
        },
        Permissions::ADMIN_SPELLS_EDIT,
        ['PUT']
    );
    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-spell-configurations-show',
        '/api/admin/spell-configurations/{id}',
        function (Request $request, array $args) {
            $id = $args['id'] ?? null;
            if (!is_numeric($id) || (int) $id <= 0) {
                return ApiResponse::error('Missing or invalid ID', 'INVALID_ID', 400);
            }

            return (new SpellConfigurationsController())->show($request, (int) $id);
        },
        Permissions::ADMIN_SPELLS_VIEW,
        ['GET']
    );
    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-spell-configurations-update',
        '/api/admin/spell-configurations/{id}',
        function (Request $request, array $args) {
            $id = $args['id'] ?? null;
            if (!is_numeric($id) || (int) $id <= 0) {
                return ApiResponse::error('Missing or invalid ID', 'INVALID_ID', 400);
            }

            return (new SpellConfigurationsController())->update($request, (int) $id);
        },
        Permissions::ADMIN_SPELLS_EDIT,
        ['PATCH']
    );
    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-spell-configurations-delete',
        '/api/admin/spell-configurations/{id}',
        function (Request $request, array $args) {
            $id = $args['id'] ?? null;
            if (!is_numeric($id) || (int) $id <= 0) {
                return ApiResponse::error('Missing or invalid ID', 'INVALID_ID', 400);
            }

            return (new SpellConfigurationsController())->delete($request, (int) $id);
        },
        Permissions::ADMIN_SPELLS_EDIT,
        ['DELETE']
    );
};
