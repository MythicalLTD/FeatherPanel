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
    $app = App::getInstance(true);
    $controller = new NodeVisibilityController();

    foreach ([
        'wings' => Permissions::ADMIN_NODES_RESTRICT,
        'vm' => Permissions::ADMIN_VM_NODES_RESTRICT,
        'web' => Permissions::ADMIN_WEB_NODES_RESTRICT,
    ] as $nodeType => $permission) {
        $basePath = '/api/admin/node-visibility/' . $nodeType . '/{subjectType}/{subjectId}';

        $app->registerAdminRoute(
            $routes,
            'admin-node-visibility-' . $nodeType . '-show',
            $basePath,
            static fn (Request $request, array $args) => $controller->show(
                $request,
                $nodeType,
                (string) ($args['subjectType'] ?? ''),
                (string) ($args['subjectId'] ?? '')
            ),
            $permission,
            ['GET']
        );

        $app->registerAdminRoute(
            $routes,
            'admin-node-visibility-' . $nodeType . '-update',
            $basePath,
            static fn (Request $request, array $args) => $controller->update(
                $request,
                $nodeType,
                (string) ($args['subjectType'] ?? ''),
                (string) ($args['subjectId'] ?? '')
            ),
            $permission,
            ['PUT']
        );
    }
};
