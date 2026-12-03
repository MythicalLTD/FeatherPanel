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
use App\Controllers\Admin\SpellVersionsController;

return function (RouteCollection $routes): void {
    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-spell-versions',
        '/api/admin/spells/{id}/versions',
        function (Request $request, array $args) {
            $id = $args['id'] ?? null;
            if (!is_numeric($id) || (int) $id <= 0) {
                return ApiResponse::error('Missing or invalid ID', 'INVALID_ID', 400);
            }

            return (new SpellVersionsController())->index($request, (int) $id);
        },
        Permissions::ADMIN_SPELLS_VIEW,
        ['GET']
    );
    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-spell-versions-check',
        '/api/admin/spells/{id}/versions/check',
        function (Request $request, array $args) {
            $id = $args['id'] ?? null;
            if (!is_numeric($id) || (int) $id <= 0) {
                return ApiResponse::error('Missing or invalid ID', 'INVALID_ID', 400);
            }

            return (new SpellVersionsController())->check($request, (int) $id);
        },
        Permissions::ADMIN_SPELLS_EDIT,
        ['POST']
    );
    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-spell-versions-update-preview',
        '/api/admin/spells/{id}/versions/update/preview',
        function (Request $request, array $args) {
            $id = $args['id'] ?? null;
            if (!is_numeric($id) || (int) $id <= 0) {
                return ApiResponse::error('Missing or invalid ID', 'INVALID_ID', 400);
            }

            return (new SpellVersionsController())->previewUpdate($request, (int) $id);
        },
        Permissions::ADMIN_SPELLS_EDIT,
        ['GET']
    );
    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-spell-versions-update',
        '/api/admin/spells/{id}/versions/update',
        function (Request $request, array $args) {
            $id = $args['id'] ?? null;
            if (!is_numeric($id) || (int) $id <= 0) {
                return ApiResponse::error('Missing or invalid ID', 'INVALID_ID', 400);
            }

            return (new SpellVersionsController())->applyUpdate($request, (int) $id);
        },
        Permissions::ADMIN_SPELLS_EDIT,
        ['POST']
    );
    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-spell-versions-settings',
        '/api/admin/spells/{id}/versions/settings',
        function (Request $request, array $args) {
            $id = $args['id'] ?? null;
            if (!is_numeric($id) || (int) $id <= 0) {
                return ApiResponse::error('Missing or invalid ID', 'INVALID_ID', 400);
            }

            return (new SpellVersionsController())->settings($request, (int) $id);
        },
        Permissions::ADMIN_SPELLS_EDIT,
        ['PATCH']
    );
    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-spell-versions-show',
        '/api/admin/spells/{id}/versions/{revision}',
        function (Request $request, array $args) {
            $id = $args['id'] ?? null;
            $revision = $args['revision'] ?? null;
            if (!is_numeric($id) || (int) $id <= 0 || !is_numeric($revision) || (int) $revision <= 0) {
                return ApiResponse::error('Missing or invalid ID', 'INVALID_ID', 400);
            }

            return (new SpellVersionsController())->show($request, (int) $id, (int) $revision);
        },
        Permissions::ADMIN_SPELLS_VIEW,
        ['GET']
    );
    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-spell-versions-rollback-preview',
        '/api/admin/spells/{id}/versions/{revision}/rollback/preview',
        function (Request $request, array $args) {
            $id = $args['id'] ?? null;
            $revision = $args['revision'] ?? null;
            if (!is_numeric($id) || (int) $id <= 0 || !is_numeric($revision) || (int) $revision <= 0) {
                return ApiResponse::error('Missing or invalid ID', 'INVALID_ID', 400);
            }

            return (new SpellVersionsController())->previewRollback($request, (int) $id, (int) $revision);
        },
        Permissions::ADMIN_SPELLS_EDIT,
        ['GET']
    );
    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-spell-versions-rollback',
        '/api/admin/spells/{id}/versions/{revision}/rollback',
        function (Request $request, array $args) {
            $id = $args['id'] ?? null;
            $revision = $args['revision'] ?? null;
            if (!is_numeric($id) || (int) $id <= 0 || !is_numeric($revision) || (int) $revision <= 0) {
                return ApiResponse::error('Missing or invalid ID', 'INVALID_ID', 400);
            }

            return (new SpellVersionsController())->rollback($request, (int) $id, (int) $revision);
        },
        Permissions::ADMIN_SPELLS_EDIT,
        ['POST']
    );
    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-spell-versions-status',
        '/api/admin/spell-versions/status',
        function (Request $request) {
            return (new SpellVersionsController())->statusAll($request);
        },
        Permissions::ADMIN_SPELLS_VIEW,
    );
    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-spell-versions-check-all',
        '/api/admin/spell-versions/check',
        function (Request $request) {
            return (new SpellVersionsController())->checkAll($request);
        },
        Permissions::ADMIN_SPELLS_EDIT,
        ['POST']
    );
};
