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
use RateLimit\Rate;
use App\Helpers\ApiResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\RouteCollection;
use App\Controllers\User\Backup\KeptBackupsController;

return function (RouteCollection $routes): void {
    $withUuid = static function (array $args, callable $fn) {
        $uuid = strtolower((string) ($args['uuid'] ?? ''));
        if (!preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/', $uuid)) {
            return ApiResponse::error('Missing or invalid backup UUID', 'INVALID_BACKUP_UUID', 400);
        }

        return $fn($uuid);
    };

    App::getInstance(true)->registerAuthRoute(
        $routes,
        'user-kept-backups',
        '/api/user/kept-backups',
        function (Request $request) {
            return (new KeptBackupsController())->index($request);
        },
        ['GET'],
        Rate::perMinute(60),
        'user-kept-backups'
    );

    App::getInstance(true)->registerAuthRoute(
        $routes,
        'user-server-keep-backups',
        '/api/user/servers/{uuidShort}/keep-backups',
        function (Request $request, array $args) {
            return (new KeptBackupsController())->keepInfo($request, (string) ($args['uuidShort'] ?? ''));
        },
        ['GET'],
        Rate::perMinute(30),
        'user-server-keep-backups'
    );

    App::getInstance(true)->registerAuthRoute(
        $routes,
        'user-kept-backups-targets',
        '/api/user/kept-backups/{uuid}/targets',
        function (Request $request, array $args) use ($withUuid) {
            return $withUuid($args, fn (string $uuid) => (new KeptBackupsController())->targets($request, $uuid));
        },
        ['GET'],
        Rate::perMinute(30),
        'user-kept-backups-targets'
    );

    App::getInstance(true)->registerAuthRoute(
        $routes,
        'user-kept-backups-download',
        '/api/user/kept-backups/{uuid}/download',
        function (Request $request, array $args) use ($withUuid) {
            return $withUuid($args, fn (string $uuid) => (new KeptBackupsController())->download($request, $uuid));
        },
        ['GET'],
        Rate::perMinute(20),
        'user-kept-backups-download'
    );

    App::getInstance(true)->registerAuthRoute(
        $routes,
        'user-kept-backups-restore',
        '/api/user/kept-backups/{uuid}/restore',
        function (Request $request, array $args) use ($withUuid) {
            return $withUuid($args, fn (string $uuid) => (new KeptBackupsController())->restore($request, $uuid));
        },
        ['POST'],
        Rate::perMinute(10),
        'user-kept-backups-restore'
    );

    App::getInstance(true)->registerAuthRoute(
        $routes,
        'user-kept-backups-delete',
        '/api/user/kept-backups/{uuid}',
        function (Request $request, array $args) use ($withUuid) {
            return $withUuid($args, fn (string $uuid) => (new KeptBackupsController())->delete($request, $uuid));
        },
        ['DELETE'],
        Rate::perMinute(20),
        'user-kept-backups-delete'
    );
};
