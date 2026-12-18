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
use App\Controllers\Admin\SpellGitRepositoriesController;

return function (RouteCollection $routes): void {
    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-spell-git-repositories',
        '/api/admin/spell-git-repositories',
        function (Request $request) {
            return (new SpellGitRepositoriesController())->index($request);
        },
        Permissions::ADMIN_SPELLS_VIEW,
        ['GET']
    );
    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-spell-git-repositories-create',
        '/api/admin/spell-git-repositories',
        function (Request $request) {
            return (new SpellGitRepositoriesController())->create($request);
        },
        Permissions::ADMIN_SPELLS_CREATE,
        ['PUT']
    );
    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-spell-git-repositories-show',
        '/api/admin/spell-git-repositories/{id}',
        function (Request $request, array $args) {
            $id = $args['id'] ?? null;
            if (!is_numeric($id) || (int) $id <= 0) {
                return ApiResponse::error('Missing or invalid ID', 'INVALID_ID', 400);
            }

            return (new SpellGitRepositoriesController())->show($request, (int) $id);
        },
        Permissions::ADMIN_SPELLS_VIEW,
        ['GET']
    );
    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-spell-git-repositories-update',
        '/api/admin/spell-git-repositories/{id}',
        function (Request $request, array $args) {
            $id = $args['id'] ?? null;
            if (!is_numeric($id) || (int) $id <= 0) {
                return ApiResponse::error('Missing or invalid ID', 'INVALID_ID', 400);
            }

            return (new SpellGitRepositoriesController())->update($request, (int) $id);
        },
        Permissions::ADMIN_SPELLS_EDIT,
        ['PATCH']
    );
    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-spell-git-repositories-delete',
        '/api/admin/spell-git-repositories/{id}',
        function (Request $request, array $args) {
            $id = $args['id'] ?? null;
            if (!is_numeric($id) || (int) $id <= 0) {
                return ApiResponse::error('Missing or invalid ID', 'INVALID_ID', 400);
            }

            return (new SpellGitRepositoriesController())->delete($request, (int) $id);
        },
        Permissions::ADMIN_SPELLS_DELETE,
        ['DELETE']
    );
    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-spell-git-repositories-sync',
        '/api/admin/spell-git-repositories/{id}/sync',
        function (Request $request, array $args) {
            $id = $args['id'] ?? null;
            if (!is_numeric($id) || (int) $id <= 0) {
                return ApiResponse::error('Missing or invalid ID', 'INVALID_ID', 400);
            }

            return (new SpellGitRepositoriesController())->sync($request, (int) $id);
        },
        Permissions::ADMIN_SPELLS_EDIT,
        ['POST']
    );
    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-spell-git-repositories-eggs',
        '/api/admin/spell-git-repositories/{id}/eggs',
        function (Request $request, array $args) {
            $id = $args['id'] ?? null;
            if (!is_numeric($id) || (int) $id <= 0) {
                return ApiResponse::error('Missing or invalid ID', 'INVALID_ID', 400);
            }

            return (new SpellGitRepositoriesController())->eggs($request, (int) $id);
        },
        Permissions::ADMIN_SPELLS_VIEW,
        ['GET']
    );
    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-spell-git-repositories-import',
        '/api/admin/spell-git-repositories/{id}/import',
        function (Request $request, array $args) {
            $id = $args['id'] ?? null;
            if (!is_numeric($id) || (int) $id <= 0) {
                return ApiResponse::error('Missing or invalid ID', 'INVALID_ID', 400);
            }

            return (new SpellGitRepositoriesController())->import($request, (int) $id);
        },
        Permissions::ADMIN_SPELLS_CREATE,
        ['POST']
    );
};
