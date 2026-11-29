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
use App\Controllers\Admin\MailComponentsController;

return function (RouteCollection $routes): void {
    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-mail-components',
        '/api/admin/mail-components',
        function (Request $request) {
            return (new MailComponentsController())->index($request);
        },
        Permissions::ADMIN_TEMPLATE_EMAIL_VIEW,
        ['GET']
    );

    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-mail-components-preview',
        '/api/admin/mail-components/preview',
        function (Request $request) {
            return (new MailComponentsController())->preview($request);
        },
        Permissions::ADMIN_TEMPLATE_EMAIL_VIEW,
        ['POST']
    );

    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-mail-components-create',
        '/api/admin/mail-components',
        function (Request $request) {
            return (new MailComponentsController())->create($request);
        },
        Permissions::ADMIN_TEMPLATE_EMAIL_CREATE,
        ['POST']
    );

    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-mail-components-show',
        '/api/admin/mail-components/{id}',
        function (Request $request, array $args) {
            $id = $args['id'] ?? null;
            if (!$id || !is_numeric($id)) {
                return ApiResponse::error('Invalid component ID', 'INVALID_COMPONENT_ID', 400);
            }

            return (new MailComponentsController())->show($request, (int) $id);
        },
        Permissions::ADMIN_TEMPLATE_EMAIL_VIEW,
        ['GET']
    );

    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-mail-components-update',
        '/api/admin/mail-components/{id}',
        function (Request $request, array $args) {
            $id = $args['id'] ?? null;
            if (!$id || !is_numeric($id)) {
                return ApiResponse::error('Invalid component ID', 'INVALID_COMPONENT_ID', 400);
            }

            return (new MailComponentsController())->update($request, (int) $id);
        },
        Permissions::ADMIN_TEMPLATE_EMAIL_EDIT,
        ['PATCH']
    );

    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-mail-components-delete',
        '/api/admin/mail-components/{id}',
        function (Request $request, array $args) {
            $id = $args['id'] ?? null;
            if (!$id || !is_numeric($id)) {
                return ApiResponse::error('Invalid component ID', 'INVALID_COMPONENT_ID', 400);
            }

            return (new MailComponentsController())->delete($request, (int) $id);
        },
        Permissions::ADMIN_TEMPLATE_EMAIL_DELETE,
        ['DELETE']
    );

    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-mail-components-duplicate',
        '/api/admin/mail-components/{id}/duplicate',
        function (Request $request, array $args) {
            $id = $args['id'] ?? null;
            if (!$id || !is_numeric($id)) {
                return ApiResponse::error('Invalid component ID', 'INVALID_COMPONENT_ID', 400);
            }

            return (new MailComponentsController())->duplicate($request, (int) $id);
        },
        Permissions::ADMIN_TEMPLATE_EMAIL_CREATE,
        ['POST']
    );

    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-mail-components-reset',
        '/api/admin/mail-components/{id}/reset',
        function (Request $request, array $args) {
            $id = $args['id'] ?? null;
            if (!$id || !is_numeric($id)) {
                return ApiResponse::error('Invalid component ID', 'INVALID_COMPONENT_ID', 400);
            }

            return (new MailComponentsController())->reset($request, (int) $id);
        },
        Permissions::ADMIN_TEMPLATE_EMAIL_EDIT,
        ['POST']
    );
};
