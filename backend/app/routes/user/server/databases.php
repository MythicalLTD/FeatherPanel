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
use App\Controllers\User\Server\ServerDatabaseController;
use App\Controllers\User\Server\ServerDatabaseBrowserController;
use App\Controllers\User\Server\ServerDatabaseInstanceController;

return function (RouteCollection $routes): void {
    // Get all databases for a server
    App::getInstance(true)->registerServerRoute(
        $routes,
        'session-server-databases',
        '/api/user/servers/{uuidShort}/databases',
        function (Request $request, array $args) {
            $uuidShort = $args['uuidShort'] ?? null;
            if (!$uuidShort) {
                return ApiResponse::error('Missing or invalid UUID short', 'INVALID_UUID_SHORT', 400);
            }

            $server = \App\Chat\Server::getServerByUuidShort($uuidShort);
            if (!$server) {
                return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
            }

            return (new ServerDatabaseController())->getServerDatabases($request, $server['uuid']);
        },
        'uuidShort',
        ['GET'],
        Rate::perMinute(30), // Default: Admin can override in ratelimit.json
        'user-server-databases'
    );

    // Create a new database for a server
    App::getInstance(true)->registerServerRoute(
        $routes,
        'session-server-databases-create',
        '/api/user/servers/{uuidShort}/databases',
        function (Request $request, array $args) {
            $uuidShort = $args['uuidShort'] ?? null;
            if (!$uuidShort) {
                return ApiResponse::error('Missing or invalid UUID short', 'INVALID_UUID_SHORT', 400);
            }

            $server = \App\Chat\Server::getServerByUuidShort($uuidShort);
            if (!$server) {
                return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
            }

            return (new ServerDatabaseController())->createServerDatabase($request, $server['uuid']);
        },
        'uuidShort',
        ['POST'],
        Rate::perMinute(5), // Default: Admin can override in ratelimit.json
        'user-server-databases'
    );

    // Bulk delete databases for a server (must be registered before {databaseId} routes)
    App::getInstance(true)->registerServerRoute(
        $routes,
        'session-server-databases-bulk-delete',
        '/api/user/servers/{uuidShort}/databases/bulk-delete',
        function (Request $request, array $args) {
            $uuidShort = $args['uuidShort'] ?? null;
            if (!$uuidShort) {
                return ApiResponse::error('Missing or invalid UUID short', 'INVALID_UUID_SHORT', 400);
            }

            $server = \App\Chat\Server::getServerByUuidShort($uuidShort);
            if (!$server) {
                return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
            }

            return (new ServerDatabaseController())->bulkDeleteServerDatabases($request, $server['uuid']);
        },
        'uuidShort',
        ['DELETE'],
        Rate::perMinute(5),
        'user-server-databases'
    );

    // Get available database hosts for a server (MUST be before {databaseId} routes)
    App::getInstance(true)->registerServerRoute(
        $routes,
        'session-server-databases-hosts',
        '/api/user/servers/{uuidShort}/databases/hosts',
        function (Request $request, array $args) {
            $uuidShort = $args['uuidShort'] ?? null;
            if (!$uuidShort) {
                return ApiResponse::error('Missing or invalid UUID short', 'INVALID_UUID_SHORT', 400);
            }

            $server = \App\Chat\Server::getServerByUuidShort($uuidShort);
            if (!$server) {
                return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
            }

            return (new ServerDatabaseController())->getAvailableDatabaseHosts($request, $server['uuid']);
        },
        'uuidShort',
        ['GET'],
        Rate::perMinute(30), // Default: Admin can override in ratelimit.json
        'user-server-databases'
    );

    // Get a specific database for a server
    App::getInstance(true)->registerServerRoute(
        $routes,
        'session-server-databases-show',
        '/api/user/servers/{uuidShort}/databases/{databaseId}',
        function (Request $request, array $args) {
            $uuidShort = $args['uuidShort'] ?? null;
            if (!$uuidShort) {
                return ApiResponse::error('Missing or invalid UUID short', 'INVALID_UUID_SHORT', 400);
            }

            $server = \App\Chat\Server::getServerByUuidShort($uuidShort);
            if (!$server) {
                return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
            }

            $databaseId = $args['databaseId'] ?? null;
            if (!$databaseId || !is_numeric($databaseId)) {
                return ApiResponse::error('Missing or invalid database ID', 'INVALID_DATABASE_ID', 400);
            }

            return (new ServerDatabaseController())->getServerDatabase($request, $server['uuid'], (int) $databaseId);
        },
        'uuidShort',
        ['GET'],
        Rate::perMinute(30), // Default: Admin can override in ratelimit.json
        'user-server-databases'
    );

    // Update a database for a server
    App::getInstance(true)->registerServerRoute(
        $routes,
        'session-server-databases-update',
        '/api/user/servers/{uuidShort}/databases/{databaseId}',
        function (Request $request, array $args) {
            $uuidShort = $args['uuidShort'] ?? null;
            if (!$uuidShort) {
                return ApiResponse::error('Missing or invalid UUID short', 'INVALID_UUID_SHORT', 400);
            }

            $server = \App\Chat\Server::getServerByUuidShort($uuidShort);
            if (!$server) {
                return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
            }

            $databaseId = $args['databaseId'] ?? null;
            if (!$databaseId || !is_numeric($databaseId)) {
                return ApiResponse::error('Missing or invalid database ID', 'INVALID_DATABASE_ID', 400);
            }

            return (new ServerDatabaseController())->updateServerDatabase($request, $server['uuid'], (int) $databaseId);
        },
        'uuidShort',
        ['PATCH'],
        Rate::perMinute(10), // Default: Admin can override in ratelimit.json
        'user-server-databases'
    );

    // Delete a database for a server
    App::getInstance(true)->registerServerRoute(
        $routes,
        'session-server-databases-delete',
        '/api/user/servers/{uuidShort}/databases/{databaseId}',
        function (Request $request, array $args) {
            $uuidShort = $args['uuidShort'] ?? null;
            if (!$uuidShort) {
                return ApiResponse::error('Missing or invalid UUID short', 'INVALID_UUID_SHORT', 400);
            }

            $server = \App\Chat\Server::getServerByUuidShort($uuidShort);
            if (!$server) {
                return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
            }

            $databaseId = $args['databaseId'] ?? null;
            if (!$databaseId || !is_numeric($databaseId)) {
                return ApiResponse::error('Missing or invalid database ID', 'INVALID_DATABASE_ID', 400);
            }

            return (new ServerDatabaseController())->deleteServerDatabase($request, $server['uuid'], (int) $databaseId);
        },
        'uuidShort',
        ['DELETE']
    );

    // Test connection to a database host
    App::getInstance(true)->registerServerRoute(
        $routes,
        'session-server-databases-test-host',
        '/api/user/servers/{uuidShort}/databases/hosts/{databaseHostId}/test',
        function (Request $request, array $args) {
            $uuidShort = $args['uuidShort'] ?? null;
            if (!$uuidShort) {
                return ApiResponse::error('Missing or invalid UUID short', 'INVALID_UUID_SHORT', 400);
            }

            $server = \App\Chat\Server::getServerByUuidShort($uuidShort);
            if (!$server) {
                return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
            }

            $databaseHostId = $args['databaseHostId'] ?? null;
            if (!$databaseHostId || !is_numeric($databaseHostId)) {
                return ApiResponse::error('Missing or invalid database host ID', 'INVALID_DATABASE_HOST_ID', 400);
            }

            return (new ServerDatabaseController())->testDatabaseHostConnection($request, $server['uuid'], (int) $databaseHostId);
        },
        'uuidShort',
        ['POST'],
        Rate::perMinute(5), // Default: Admin can override in ratelimit.json
        'user-server-databases'
    );

    // Export a database as SQL dump
    App::getInstance(true)->registerServerRoute(
        $routes,
        'session-server-databases-export',
        '/api/user/servers/{uuidShort}/databases/{databaseId}/export',
        function (Request $request, array $args) {
            $uuidShort = $args['uuidShort'] ?? null;
            $databaseId = $args['databaseId'] ?? null;
            if (!$uuidShort || !$databaseId || !is_numeric($databaseId)) {
                return ApiResponse::error('Missing or invalid parameters', 'INVALID_PARAMETERS', 400);
            }

            $server = \App\Chat\Server::getServerByUuidShort($uuidShort);
            if (!$server) {
                return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
            }

            return (new ServerDatabaseController())->exportDatabase($request, $server['uuid'], (int) $databaseId);
        },
        'uuidShort',
        ['GET'],
        Rate::perMinute(5), // Default: Admin can override in ratelimit.json
        'user-server-databases'
    );

    // Import SQL into a database
    App::getInstance(true)->registerServerRoute(
        $routes,
        'session-server-databases-import',
        '/api/user/servers/{uuidShort}/databases/{databaseId}/import',
        function (Request $request, array $args) {
            $uuidShort = $args['uuidShort'] ?? null;
            $databaseId = $args['databaseId'] ?? null;
            if (!$uuidShort || !$databaseId || !is_numeric($databaseId)) {
                return ApiResponse::error('Missing or invalid parameters', 'INVALID_PARAMETERS', 400);
            }

            $server = \App\Chat\Server::getServerByUuidShort($uuidShort);
            if (!$server) {
                return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
            }

            return (new ServerDatabaseController())->importDatabase($request, $server['uuid'], (int) $databaseId);
        },
        'uuidShort',
        ['POST'],
        Rate::perMinute(5), // Default: Admin can override in ratelimit.json
        'user-server-databases'
    );

    // Run a SQL query against a database
    App::getInstance(true)->registerServerRoute(
        $routes,
        'session-server-databases-query',
        '/api/user/servers/{uuidShort}/databases/{databaseId}/query',
        function (Request $request, array $args) {
            $uuidShort = $args['uuidShort'] ?? null;
            $databaseId = $args['databaseId'] ?? null;
            if (!$uuidShort || !$databaseId || !is_numeric($databaseId)) {
                return ApiResponse::error('Missing or invalid parameters', 'INVALID_PARAMETERS', 400);
            }

            $server = \App\Chat\Server::getServerByUuidShort($uuidShort);
            if (!$server) {
                return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
            }

            return (new ServerDatabaseController())->runQuery($request, $server['uuid'], (int) $databaseId);
        },
        'uuidShort',
        ['POST'],
        Rate::perMinute(30), // Default: Admin can override in ratelimit.json
        'user-server-databases'
    );

    // Check if phpMyAdmin is installed
    App::getInstance(true)->registerServerRoute(
        $routes,
        'session-server-databases-phpmyadmin-check',
        '/api/user/servers/{uuidShort}/databases/phpmyadmin/check',
        function (Request $request, array $args) {
            $uuidShort = $args['uuidShort'] ?? null;
            if (!$uuidShort) {
                return ApiResponse::error('Missing or invalid UUID short', 'INVALID_UUID_SHORT', 400);
            }

            $server = \App\Chat\Server::getServerByUuidShort($uuidShort);
            if (!$server) {
                return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
            }

            return (new ServerDatabaseController())->checkPhpMyAdminInstalled($request, $server['uuid']);
        },
        'uuidShort',
        ['GET'],
        Rate::perMinute(30), // Default: Admin can override in ratelimit.json
        'user-server-databases'
    );

    // Generate phpMyAdmin signon token
    App::getInstance(true)->registerServerRoute(
        $routes,
        'session-server-databases-phpmyadmin-token',
        '/api/user/servers/{uuidShort}/databases/{databaseId}/phpmyadmin/token',
        function (Request $request, array $args) {
            $uuidShort = $args['uuidShort'] ?? null;
            $databaseId = $args['databaseId'] ?? null;
            if (!$uuidShort || !$databaseId) {
                return ApiResponse::error('Missing or invalid parameters', 'INVALID_PARAMETERS', 400);
            }

            $server = \App\Chat\Server::getServerByUuidShort($uuidShort);
            if (!$server) {
                return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
            }

            return (new ServerDatabaseController())->generatePhpMyAdminToken($request, $server['uuid'], (int) $databaseId);
        },
        'uuidShort',
        ['POST'],
        Rate::perMinute(10), // Default: Admin can override in ratelimit.json
        'user-server-databases'
    );
    // Table / row browser

    App::getInstance(true)->registerServerRoute(
        $routes,
        'session-server-databases-browser-tables',
        '/api/user/servers/{uuidShort}/databases/{databaseId}/browser/tables',
        function (Request $request, array $args) {
            $server = ServerDatabaseBrowserController::serverFromArgs($args);
            if ($server === null) {
                return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
            }
            $databaseId = $args['databaseId'] ?? null;
            if (!is_numeric($databaseId) || (int) $databaseId <= 0) {
                return ApiResponse::error('Missing or invalid database ID', 'INVALID_DATABASE_ID', 400);
            }

            return (new ServerDatabaseBrowserController())->tables($request, $server, (int) $databaseId);
        },
        'uuidShort',
        ['GET'],
        Rate::perMinute(120), // Default: Admin can override in ratelimit.json
        'user-server-databases-browser'
    );

    App::getInstance(true)->registerServerRoute(
        $routes,
        'session-server-databases-browser-table',
        '/api/user/servers/{uuidShort}/databases/{databaseId}/browser/tables/{table}',
        function (Request $request, array $args) {
            $server = ServerDatabaseBrowserController::serverFromArgs($args);
            if ($server === null) {
                return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
            }
            $databaseId = $args['databaseId'] ?? null;
            if (!is_numeric($databaseId) || (int) $databaseId <= 0) {
                return ApiResponse::error('Missing or invalid database ID', 'INVALID_DATABASE_ID', 400);
            }

            return (new ServerDatabaseBrowserController())->table($request, $server, (int) $databaseId, (string) ($args['table'] ?? ''));
        },
        'uuidShort',
        ['GET'],
        Rate::perMinute(120), // Default: Admin can override in ratelimit.json
        'user-server-databases-browser'
    );

    App::getInstance(true)->registerServerRoute(
        $routes,
        'session-server-databases-browser-insert',
        '/api/user/servers/{uuidShort}/databases/{databaseId}/browser/tables/{table}/rows',
        function (Request $request, array $args) {
            $server = ServerDatabaseBrowserController::serverFromArgs($args);
            if ($server === null) {
                return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
            }
            $databaseId = $args['databaseId'] ?? null;
            if (!is_numeric($databaseId) || (int) $databaseId <= 0) {
                return ApiResponse::error('Missing or invalid database ID', 'INVALID_DATABASE_ID', 400);
            }

            return (new ServerDatabaseBrowserController())->insertRow($request, $server, (int) $databaseId, (string) ($args['table'] ?? ''));
        },
        'uuidShort',
        ['POST'],
        Rate::perMinute(60), // Default: Admin can override in ratelimit.json
        'user-server-databases-browser'
    );

    App::getInstance(true)->registerServerRoute(
        $routes,
        'session-server-databases-browser-update',
        '/api/user/servers/{uuidShort}/databases/{databaseId}/browser/tables/{table}/rows',
        function (Request $request, array $args) {
            $server = ServerDatabaseBrowserController::serverFromArgs($args);
            if ($server === null) {
                return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
            }
            $databaseId = $args['databaseId'] ?? null;
            if (!is_numeric($databaseId) || (int) $databaseId <= 0) {
                return ApiResponse::error('Missing or invalid database ID', 'INVALID_DATABASE_ID', 400);
            }

            return (new ServerDatabaseBrowserController())->updateRow($request, $server, (int) $databaseId, (string) ($args['table'] ?? ''));
        },
        'uuidShort',
        ['PATCH'],
        Rate::perMinute(60), // Default: Admin can override in ratelimit.json
        'user-server-databases-browser'
    );

    App::getInstance(true)->registerServerRoute(
        $routes,
        'session-server-databases-browser-delete',
        '/api/user/servers/{uuidShort}/databases/{databaseId}/browser/tables/{table}/rows',
        function (Request $request, array $args) {
            $server = ServerDatabaseBrowserController::serverFromArgs($args);
            if ($server === null) {
                return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
            }
            $databaseId = $args['databaseId'] ?? null;
            if (!is_numeric($databaseId) || (int) $databaseId <= 0) {
                return ApiResponse::error('Missing or invalid database ID', 'INVALID_DATABASE_ID', 400);
            }

            return (new ServerDatabaseBrowserController())->deleteRow($request, $server, (int) $databaseId, (string) ($args['table'] ?? ''));
        },
        'uuidShort',
        ['DELETE'],
        Rate::perMinute(60), // Default: Admin can override in ratelimit.json
        'user-server-databases-browser'
    );

    // Dedicated FeatherNest instances: state, power, password, logs, backups, restore.
    $instanceRoutes = [
        ['session-server-databases-instance', '', ['GET'], 60, 'show', false],
        ['session-server-databases-instance-power', '/power', ['POST'], 20, 'power', false],
        ['session-server-databases-instance-rotate-password', '/rotate-password', ['POST'], 5, 'rotatePassword', false],
        ['session-server-databases-instance-logs', '/logs', ['GET'], 60, 'logs', false],
        ['session-server-databases-instance-backups', '/backups', ['GET'], 60, 'backups', false],
        ['session-server-databases-instance-backups-create', '/backups', ['POST'], 5, 'createBackup', false],
        ['session-server-databases-instance-backups-delete', '/backups/{backupId}', ['DELETE'], 20, 'deleteBackup', true],
        ['session-server-databases-instance-backups-restore', '/backups/{backupId}/restore', ['POST'], 5, 'restore', true],
        ['session-server-databases-instance-backups-download', '/backups/{backupId}/download', ['GET'], 10, 'downloadBackup', true],
    ];
    foreach ($instanceRoutes as [$name, $suffix, $methods, $perMinute, $action, $withBackup]) {
        App::getInstance(true)->registerServerRoute(
            $routes,
            $name,
            '/api/user/servers/{uuidShort}/databases/{databaseId}/instance' . $suffix,
            function (Request $request, array $args) use ($action, $withBackup) {
                $server = ServerDatabaseBrowserController::serverFromArgs($args);
                if ($server === null) {
                    return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
                }
                $databaseId = $args['databaseId'] ?? null;
                if (!is_numeric($databaseId) || (int) $databaseId <= 0) {
                    return ApiResponse::error('Missing or invalid database ID', 'INVALID_DATABASE_ID', 400);
                }
                $controller = new ServerDatabaseInstanceController();
                if ($withBackup) {
                    return $controller->{$action}($request, $server, (int) $databaseId, (string) ($args['backupId'] ?? ''));
                }

                return $controller->{$action}($request, $server, (int) $databaseId);
            },
            'uuidShort',
            $methods,
            Rate::perMinute($perMinute), // Default: Admin can override in ratelimit.json
            'user-server-databases-instance'
        );
    }
};
