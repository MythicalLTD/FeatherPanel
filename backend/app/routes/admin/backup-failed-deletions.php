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
use App\Controllers\Admin\BackupDeletionFailuresController;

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
        'admin-backups-failed-deletions',
        '/api/admin/backups/failed-deletions',
        function (Request $request) {
            return (new BackupDeletionFailuresController())->index($request);
        },
        Permissions::ADMIN_BACKUPS_VIEW,
    );

    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-backups-failed-deletions-retry-all',
        '/api/admin/backups/failed-deletions/retry-all',
        function (Request $request) {
            return (new BackupDeletionFailuresController())->retryAll($request);
        },
        Permissions::ADMIN_BACKUPS_DELETE,
        ['POST']
    );

    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-backups-failed-deletions-retry',
        '/api/admin/backups/failed-deletions/{uuid}/retry',
        function (Request $request, array $args) use ($withUuid) {
            return $withUuid($args, fn (string $uuid) => (new BackupDeletionFailuresController())->retry($request, $uuid));
        },
        Permissions::ADMIN_BACKUPS_DELETE,
        ['POST']
    );

    App::getInstance(true)->registerAdminRoute(
        $routes,
        'admin-backups-failed-deletions-dismiss',
        '/api/admin/backups/failed-deletions/{uuid}/dismiss',
        function (Request $request, array $args) use ($withUuid) {
            return $withUuid($args, fn (string $uuid) => (new BackupDeletionFailuresController())->dismiss($request, $uuid));
        },
        Permissions::ADMIN_BACKUPS_DELETE,
        ['POST']
    );
};
