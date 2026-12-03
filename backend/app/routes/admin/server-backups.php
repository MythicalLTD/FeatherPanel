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
use App\Controllers\Admin\ServerBackupsController;

return function (RouteCollection $routes): void {
    $withUuid = static function (array $args, callable $fn) {
        $uuid = strtolower((string) ($args['uuid'] ?? ''));
        if (!preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/', $uuid)) {
            return ApiResponse::error('Missing or invalid backup UUID', 'INVALID_BACKUP_UUID', 400);
        }

        return $fn($uuid);
    };

    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-server-backups',
        '/api/admin/server-backups',
        function (Request $request) {
            return (new ServerBackupsController())->index($request);
        },
        Permissions::ADMIN_BACKUPS_VIEW,
    );

    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-server-keep-backups',
        '/api/admin/servers/{id}/keep-backups',
        function (Request $request, array $args) {
            $id = (int) ($args['id'] ?? 0);
            if ($id <= 0) {
                return ApiResponse::error('Missing or invalid server ID', 'INVALID_SERVER_ID', 400);
            }

            return (new ServerBackupsController())->keepInfo($request, $id);
        },
        Permissions::ADMIN_SERVERS_VIEW,
    );

    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-server-backups-download',
        '/api/admin/server-backups/{uuid}/download',
        function (Request $request, array $args) use ($withUuid) {
            return $withUuid($args, fn (string $uuid) => (new ServerBackupsController())->download($request, $uuid));
        },
        Permissions::ADMIN_BACKUPS_DOWNLOAD,
    );

    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-server-backups-show',
        '/api/admin/server-backups/{uuid}',
        function (Request $request, array $args) use ($withUuid) {
            return $withUuid($args, fn (string $uuid) => (new ServerBackupsController())->show($request, $uuid));
        },
        Permissions::ADMIN_BACKUPS_VIEW,
    );

    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-server-backups-delete',
        '/api/admin/server-backups/{uuid}',
        function (Request $request, array $args) use ($withUuid) {
            return $withUuid($args, fn (string $uuid) => (new ServerBackupsController())->delete($request, $uuid));
        },
        Permissions::ADMIN_BACKUPS_DELETE,
        ['DELETE']
    );
};
