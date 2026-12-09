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
use App\Controllers\Admin\NodeVisibilityController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\RouteCollection;

return function (RouteCollection $routes): void {
    $controller = new NodeVisibilityController();

    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-node-visibility-wings-show',
        '/api/admin/node-visibility/wings/{subjectType}/{subjectId}',
        static fn (Request $request, array $args) => $controller->show($request, 'wings', (string) ($args['subjectType'] ?? ''), (string) ($args['subjectId'] ?? '')),
        Permissions::ADMIN_NODES_RESTRICT,
        ['GET']
    );
    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-node-visibility-wings-update',
        '/api/admin/node-visibility/wings/{subjectType}/{subjectId}',
        static fn (Request $request, array $args) => $controller->update($request, 'wings', (string) ($args['subjectType'] ?? ''), (string) ($args['subjectId'] ?? '')),
        Permissions::ADMIN_NODES_RESTRICT,
        ['PUT']
    );

    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-node-visibility-vm-show',
        '/api/admin/node-visibility/vm/{subjectType}/{subjectId}',
        static fn (Request $request, array $args) => $controller->show($request, 'vm', (string) ($args['subjectType'] ?? ''), (string) ($args['subjectId'] ?? '')),
        Permissions::ADMIN_VM_NODES_RESTRICT,
        ['GET']
    );
    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-node-visibility-vm-update',
        '/api/admin/node-visibility/vm/{subjectType}/{subjectId}',
        static fn (Request $request, array $args) => $controller->update($request, 'vm', (string) ($args['subjectType'] ?? ''), (string) ($args['subjectId'] ?? '')),
        Permissions::ADMIN_VM_NODES_RESTRICT,
        ['PUT']
    );

    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-node-visibility-web-show',
        '/api/admin/node-visibility/web/{subjectType}/{subjectId}',
        static fn (Request $request, array $args) => $controller->show($request, 'web', (string) ($args['subjectType'] ?? ''), (string) ($args['subjectId'] ?? '')),
        Permissions::ADMIN_WEB_NODES_RESTRICT,
        ['GET']
    );
    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-node-visibility-web-update',
        '/api/admin/node-visibility/web/{subjectType}/{subjectId}',
        static fn (Request $request, array $args) => $controller->update($request, 'web', (string) ($args['subjectType'] ?? ''), (string) ($args['subjectId'] ?? '')),
        Permissions::ADMIN_WEB_NODES_RESTRICT,
        ['PUT']
    );
};
