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
use App\Controllers\Admin\ServerBandwidthController;

return function (RouteCollection $routes): void {
    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-bandwidth-overview',
        '/api/admin/bandwidth',
        function (Request $request) {
            return (new ServerBandwidthController())->overview($request);
        },
        Permissions::ADMIN_SERVERS_VIEW,
    );
    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-servers-bandwidth',
        '/api/admin/servers/{id}/bandwidth',
        function (Request $request, array $args) {
            $id = $args['id'] ?? null;
            if (!$id || !is_numeric($id)) {
                return ApiResponse::error('Missing or invalid server ID', 'INVALID_SERVER_ID', 400);
            }

            return (new ServerBandwidthController())->server($request, (int) $id);
        },
        Permissions::ADMIN_SERVERS_VIEW,
    );
};
