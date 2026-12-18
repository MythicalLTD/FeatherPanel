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
use App\Controllers\User\Server\Files\ServerFilesController;

return function (RouteCollection $routes): void {

    App::getInstance(true)->registerServerRoute(
        $routes,
        'session-server-files',
        '/api/user/servers/{uuidShort}/files',
        function (Request $request, array $args) {
            $uuidShort = $args['uuidShort'] ?? null;
            if (!$uuidShort) {
                return ApiResponse::error('Missing or invalid UUID short', 'INVALID_UUID_SHORT', 400);
            }

            return (new ServerFilesController())->getFiles($request, $uuidShort);
        },
        'uuidShort', // Pass the server UUID for middleware
        ['GET'],
        Rate::perMinute(60), // Default: Admin can override in ratelimit.json
        'user-server-files'
    );

    App::getInstance(true)->registerServerRoute(
        $routes,
        'session-server-archive-list',
        '/api/user/servers/{uuidShort}/archive-list',
        function (Request $request, array $args) {
            $uuidShort = $args['uuidShort'] ?? null;
            if (!$uuidShort) {
                return ApiResponse::error('Missing or invalid UUID short', 'INVALID_UUID_SHORT', 400);
            }

            return (new ServerFilesController())->listArchiveDirectory($request, $uuidShort);
        },
        'uuidShort',
        ['GET'],
        Rate::perMinute(60),
        'user-server-files'
    );

    App::getInstance(true)->registerServerRoute(
        $routes,
        'session-server-search-files',
        '/api/user/servers/{uuidShort}/search-files',
        function (Request $request, array $args) {
            $uuidShort = $args['uuidShort'] ?? null;
            if (!$uuidShort) {
                return ApiResponse::error('Missing or invalid UUID short', 'INVALID_UUID_SHORT', 400);
            }

            return (new ServerFilesController())->searchFiles($request, $uuidShort);
        },
        'uuidShort',
        ['GET'],
        Rate::perMinute(30),
        'user-server-files'
    );

    App::getInstance(true)->registerServerRoute(
        $routes,
        'session-server-file',
        '/api/user/servers/{uuidShort}/file',
        function (Request $request, array $args) {
            $uuidShort = $args['uuidShort'] ?? null;

            if (!$uuidShort) {
                return ApiResponse::error('Missing or invalid UUID short', 'INVALID_UUID_SHORT', 400);
            }

            return (new ServerFilesController())->getFile($request, $uuidShort);
        },
        'uuidShort', // Pass the server UUID for middleware
        ['GET'],
        Rate::perMinute(60), // Default: Admin can override in ratelimit.json
        'user-server-files'
    );

    App::getInstance(true)->registerServerRoute(
        $routes,
        'session-server-file-hash',
        '/api/user/servers/{uuidShort}/file-hash',
        function (Request $request, array $args) {
            $uuidShort = $args['uuidShort'] ?? null;

            if (!$uuidShort) {
                return ApiResponse::error('Missing or invalid UUID short', 'INVALID_UUID_SHORT', 400);
            }

            return (new ServerFilesController())->getFileHashes($request, $uuidShort);
        },
        'uuidShort',
        ['GET'],
        Rate::perMinute(30),
        'user-server-files'
    );

    App::getInstance(true)->registerServerRoute(
        $routes,
        'session-server-write-file',
        '/api/user/servers/{uuidShort}/write-file',
        function (Request $request, array $args) {
            $uuidShort = $args['uuidShort'] ?? null;

            return (new ServerFilesController())->writeFile($request, $uuidShort);
        },
        'uuidShort', // Pass the server UUID for middleware
        ['POST']
    );

    App::getInstance(true)->registerServerRoute(
        $routes,
        'session-server-rename',
        '/api/user/servers/{uuidShort}/rename',
        function (Request $request, array $args) {
            $uuidShort = $args['uuidShort'] ?? null;

            return (new ServerFilesController())->renameFileOrFolder($request, $uuidShort);
        },
        'uuidShort', // Pass the server UUID for middleware
        ['PUT']
    );

    App::getInstance(true)->registerServerRoute(
        $routes,
        'session-server-delete-files',
        '/api/user/servers/{uuidShort}/delete-files',
        function (Request $request, array $args) {
            $uuidShort = $args['uuidShort'] ?? null;

            return (new ServerFilesController())->deleteFiles($request, $uuidShort);
        },
        'uuidShort', // Pass the server UUID for middleware
        ['DELETE'],
        Rate::perMinute(10), // Default: Admin can override in ratelimit.json
        'user-server-files'
    );

    App::getInstance(true)->registerServerRoute(
        $routes,
        'session-server-trash-list',
        '/api/user/servers/{uuidShort}/trash',
        function (Request $request, array $args) {
            $uuidShort = $args['uuidShort'] ?? null;

            return (new ServerFilesController())->listTrash($request, $uuidShort);
        },
        'uuidShort',
        ['GET'],
        Rate::perMinute(60),
        'user-server-files'
    );

    App::getInstance(true)->registerServerRoute(
        $routes,
        'session-server-trash-restore',
        '/api/user/servers/{uuidShort}/trash/restore',
        function (Request $request, array $args) {
            $uuidShort = $args['uuidShort'] ?? null;

            return (new ServerFilesController())->restoreTrash($request, $uuidShort);
        },
        'uuidShort',
        ['POST'],
        Rate::perMinute(20),
        'user-server-files'
    );

    App::getInstance(true)->registerServerRoute(
        $routes,
        'session-server-trash-delete',
        '/api/user/servers/{uuidShort}/trash/delete',
        function (Request $request, array $args) {
            $uuidShort = $args['uuidShort'] ?? null;

            return (new ServerFilesController())->deleteTrashEntries($request, $uuidShort);
        },
        'uuidShort',
        ['POST'],
        Rate::perMinute(10),
        'user-server-files'
    );

    App::getInstance(true)->registerServerRoute(
        $routes,
        'session-server-trash-empty',
        '/api/user/servers/{uuidShort}/trash/empty',
        function (Request $request, array $args) {
            $uuidShort = $args['uuidShort'] ?? null;

            return (new ServerFilesController())->emptyTrash($request, $uuidShort);
        },
        'uuidShort',
        ['POST'],
        Rate::perMinute(5),
        'user-server-files'
    );

    App::getInstance(true)->registerServerRoute(
        $routes,
        'session-server-wipe-all-files',
        '/api/user/servers/{uuidShort}/wipe-all-files',
        function (Request $request, array $args) {
            $uuidShort = $args['uuidShort'] ?? null;

            return (new ServerFilesController())->wipeAllFiles($request, $uuidShort);
        },
        'uuidShort', // Pass the server UUID for middleware
        ['POST'],
        Rate::perMinute(2), // Lower rate limit for destructive action
        'user-server-files'
    );

    App::getInstance(true)->registerServerRoute(
        $routes,
        'session-server-copy-files',
        '/api/user/servers/{uuidShort}/copy-files',
        function (Request $request, array $args) {
            $uuidShort = $args['uuidShort'] ?? null;

            return (new ServerFilesController())->copyFiles($request, $uuidShort);
        },
        'uuidShort', // Pass the server UUID for middleware
        ['POST']
    );

    App::getInstance(true)->registerServerRoute(
        $routes,
        'session-server-create-directory',
        '/api/user/servers/{uuidShort}/create-directory',
        function (Request $request, array $args) {
            $uuidShort = $args['uuidShort'] ?? null;

            return (new ServerFilesController())->createDirectory($request, $uuidShort);
        },
        'uuidShort', // Pass the server UUID for middleware
        ['POST'],
        Rate::perMinute(10), // Default: Admin can override in ratelimit.json
        'user-server-files'
    );

    App::getInstance(true)->registerServerRoute(
        $routes,
        'session-server-compress-files',
        '/api/user/servers/{uuidShort}/compress-files',
        function (Request $request, array $args) {
            $uuidShort = $args['uuidShort'] ?? null;

            return (new ServerFilesController())->compressFiles($request, $uuidShort);
        },
        'uuidShort', // Pass the server UUID for middleware
        ['POST'],
        Rate::perMinute(5), // Default: Admin can override in ratelimit.json
        'user-server-files'
    );

    App::getInstance(true)->registerServerRoute(
        $routes,
        'session-server-decompress-archive',
        '/api/user/servers/{uuidShort}/decompress-archive',
        function (Request $request, array $args) {
            $uuidShort = $args['uuidShort'] ?? null;

            return (new ServerFilesController())->decompressArchive($request, $uuidShort);
        },
        'uuidShort', // Pass the server UUID for middleware
        ['POST'],
        Rate::perMinute(20), // Default: Admin can override in ratelimit.json
        'user-server-files'
    );

    App::getInstance(true)->registerServerRoute(
        $routes,
        'session-server-extract-archive-selection',
        '/api/user/servers/{uuidShort}/extract-archive-selection',
        function (Request $request, array $args) {
            $uuidShort = $args['uuidShort'] ?? null;

            return (new ServerFilesController())->extractArchiveSelection($request, $uuidShort);
        },
        'uuidShort',
        ['POST'],
        Rate::perMinute(20),
        'user-server-files'
    );

    App::getInstance(true)->registerServerRoute(
        $routes,
        'session-server-change-permissions',
        '/api/user/servers/{uuidShort}/change-permissions',
        function (Request $request, array $args) {
            $uuidShort = $args['uuidShort'] ?? null;

            return (new ServerFilesController())->changeFilePermissions($request, $uuidShort);
        },
        'uuidShort', // Pass the server UUID for middleware
        ['POST'],
        Rate::perMinute(5), // Default: Admin can override in ratelimit.json
        'user-server-files'
    );

    App::getInstance(true)->registerServerRoute(
        $routes,
        'session-server-pull-file',
        '/api/user/servers/{uuidShort}/pull-file',
        function (Request $request, array $args) {
            $uuidShort = $args['uuidShort'] ?? null;

            return (new ServerFilesController())->pullFile($request, $uuidShort);
        },
        'uuidShort', // Pass the server UUID for middleware
        ['POST']
    );

    App::getInstance(true)->registerServerRoute(
        $routes,
        'session-server-downloads-list',
        '/api/user/servers/{uuidShort}/downloads-list',
        function (Request $request, array $args) {
            $uuidShort = $args['uuidShort'] ?? null;

            return (new ServerFilesController())->getDownloadsList($request, $uuidShort);
        },
        'uuidShort', // Pass the server UUID for middleware
        ['GET'],
        Rate::perMinute(30), // Default: Admin can override in ratelimit.json
        'user-server-files'
    );

    App::getInstance(true)->registerServerRoute(
        $routes,
        'session-server-delete-pull-process',
        '/api/user/servers/{uuidShort}/delete-pull-process/{pullId}',
        function (Request $request, array $args) {
            $uuidShort = $args['uuidShort'] ?? null;
            $pullId = $args['pullId'] ?? null;

            if (!$pullId) {
                return ApiResponse::error('Missing pull process ID', 'MISSING_PULL_ID', 400);
            }

            return (new ServerFilesController())->deletePullProcess($request, $uuidShort, $pullId);
        },
        'uuidShort', // Pass the server UUID for middleware
        ['DELETE'],
        Rate::perMinute(10), // Default: Admin can override in ratelimit.json
        'user-server-files'
    );

    App::getInstance(true)->registerServerRoute(
        $routes,
        'session-server-share-file',
        '/api/user/servers/{uuidShort}/share-file',
        function (Request $request, array $args) {
            $uuidShort = $args['uuidShort'] ?? null;

            return (new ServerFilesController())->shareFile($request, $uuidShort);
        },
        'uuidShort',
        ['POST'],
        Rate::perMinute(10),
        'user-server-files'
    );

    App::getInstance(true)->registerServerRoute(
        $routes,
        'session-server-share-jobs',
        '/api/user/servers/{uuidShort}/share-jobs',
        function (Request $request, array $args) {
            $uuidShort = $args['uuidShort'] ?? null;

            return (new ServerFilesController())->getShareJobs($request, $uuidShort);
        },
        'uuidShort',
        ['GET'],
        Rate::perMinute(30),
        'user-server-files'
    );

    App::getInstance(true)->registerServerRoute(
        $routes,
        'session-server-delete-share-job',
        '/api/user/servers/{uuidShort}/share-jobs/{shareId}',
        function (Request $request, array $args) {
            $uuidShort = $args['uuidShort'] ?? null;
            $shareId = $args['shareId'] ?? null;

            if (!$shareId) {
                return ApiResponse::error('Missing share job ID', 'MISSING_SHARE_ID', 400);
            }

            return (new ServerFilesController())->deleteShareJob($request, $uuidShort, $shareId);
        },
        'uuidShort',
        ['DELETE'],
        Rate::perMinute(10),
        'user-server-files'
    );

    App::getInstance(true)->registerServerRoute(
        $routes,
        'session-server-upload-file-url',
        '/api/user/servers/{uuidShort}/upload-file',
        function (Request $request, array $args) {
            $uuidShort = $args['uuidShort'] ?? null;

            return (new ServerFilesController())->getUploadUrl($request, $uuidShort);
        },
        'uuidShort', // Pass the server UUID for middleware
        ['GET'],
        Rate::perMinute(300), // One signed URL per file; folders need headroom
        'user-server-files'
    );

    App::getInstance(true)->registerServerRoute(
        $routes,
        'session-server-upload-file',
        '/api/user/servers/{uuidShort}/upload-file',
        function (Request $request, array $args) {
            $uuidShort = $args['uuidShort'] ?? null;

            return (new ServerFilesController())->uploadFile($request, $uuidShort);
        },
        'uuidShort', // Pass the server UUID for middleware
        ['POST'],
        Rate::perMinute(30), // Legacy proxied upload (prefer GET signed URL)
        'user-server-files'
    );

    App::getInstance(true)->registerServerRoute(
        $routes,
        'session-server-download-file',
        '/api/user/servers/{uuidShort}/download-file',
        function (Request $request, array $args) {
            $uuidShort = $args['uuidShort'] ?? null;

            return (new ServerFilesController())->downloadFile($request, $uuidShort);
        },
        'uuidShort', // Pass the server UUID for middleware
        ['GET'],
        Rate::perMinute(20), // Default: Admin can override in ratelimit.json
        'user-server-files'
    );

    App::getInstance(true)->registerServerRoute(
        $routes,
        'session-server-download-directory',
        '/api/user/servers/{uuidShort}/download-directory',
        function (Request $request, array $args) {
            $uuidShort = $args['uuidShort'] ?? null;

            return (new ServerFilesController())->downloadDirectory($request, $uuidShort);
        },
        'uuidShort',
        ['GET'],
        Rate::perMinute(10),
        'user-server-files'
    );

    App::getInstance(true)->registerServerRoute(
        $routes,
        'session-server-file-fingerprints',
        '/api/user/servers/{uuidShort}/file-fingerprints',
        function (Request $request, array $args) {
            $uuidShort = $args['uuidShort'] ?? null;

            return (new ServerFilesController())->getFileFingerprints($request, $uuidShort);
        },
        'uuidShort',
        ['GET'],
        Rate::perMinute(20),
        'user-server-files'
    );

    App::getInstance(true)->registerServerRoute(
        $routes,
        'session-server-trash-entry',
        '/api/user/servers/{uuidShort}/trash/{entryId}',
        function (Request $request, array $args) {
            $uuidShort = $args['uuidShort'] ?? null;
            if (!$uuidShort) {
                return ApiResponse::error('Missing or invalid UUID short', 'INVALID_UUID_SHORT', 400);
            }
            $entryId = (string) ($args['entryId'] ?? '');

            return (new ServerFilesController())->getTrashEntry($request, $uuidShort, $entryId);
        },
        'uuidShort',
        ['GET'],
        Rate::perMinute(60),
        'user-server-files'
    );

    App::getInstance(true)->registerServerRoute(
        $routes,
        'session-server-trash-entry-restore',
        '/api/user/servers/{uuidShort}/trash/{entryId}/restore',
        function (Request $request, array $args) {
            $uuidShort = $args['uuidShort'] ?? null;
            if (!$uuidShort) {
                return ApiResponse::error('Missing or invalid UUID short', 'INVALID_UUID_SHORT', 400);
            }
            $entryId = (string) ($args['entryId'] ?? '');

            return (new ServerFilesController())->restoreTrashEntryFiles($request, $uuidShort, $entryId);
        },
        'uuidShort',
        ['POST'],
        Rate::perMinute(20),
        'user-server-files'
    );

    App::getInstance(true)->registerServerRoute(
        $routes,
        'session-server-trash-entry-return',
        '/api/user/servers/{uuidShort}/trash/{entryId}/return',
        function (Request $request, array $args) {
            $uuidShort = $args['uuidShort'] ?? null;
            if (!$uuidShort) {
                return ApiResponse::error('Missing or invalid UUID short', 'INVALID_UUID_SHORT', 400);
            }
            $entryId = (string) ($args['entryId'] ?? '');

            return (new ServerFilesController())->returnTrashRestorations($request, $uuidShort, $entryId);
        },
        'uuidShort',
        ['POST'],
        Rate::perMinute(20),
        'user-server-files'
    );

    App::getInstance(true)->registerServerRoute(
        $routes,
        'session-server-file-revisions',
        '/api/user/servers/{uuidShort}/file-revisions',
        function (Request $request, array $args) {
            $uuidShort = $args['uuidShort'] ?? null;
            if (!$uuidShort) {
                return ApiResponse::error('Missing or invalid UUID short', 'INVALID_UUID_SHORT', 400);
            }

            return (new ServerFilesController())->listFileRevisions($request, $uuidShort);
        },
        'uuidShort',
        ['GET'],
        Rate::perMinute(60),
        'user-server-files'
    );

    App::getInstance(true)->registerServerRoute(
        $routes,
        'session-server-file-revision',
        '/api/user/servers/{uuidShort}/file-revisions/{revisionId}',
        function (Request $request, array $args) {
            $uuidShort = $args['uuidShort'] ?? null;
            if (!$uuidShort) {
                return ApiResponse::error('Missing or invalid UUID short', 'INVALID_UUID_SHORT', 400);
            }
            $revisionId = (string) ($args['revisionId'] ?? '');

            return (new ServerFilesController())->getFileRevision($request, $uuidShort, $revisionId);
        },
        'uuidShort',
        ['GET'],
        Rate::perMinute(60),
        'user-server-files'
    );

    App::getInstance(true)->registerServerRoute(
        $routes,
        'session-server-file-revision-restore',
        '/api/user/servers/{uuidShort}/file-revisions/{revisionId}/restore',
        function (Request $request, array $args) {
            $uuidShort = $args['uuidShort'] ?? null;
            if (!$uuidShort) {
                return ApiResponse::error('Missing or invalid UUID short', 'INVALID_UUID_SHORT', 400);
            }
            $revisionId = (string) ($args['revisionId'] ?? '');

            return (new ServerFilesController())->restoreFileRevision($request, $uuidShort, $revisionId);
        },
        'uuidShort',
        ['POST'],
        Rate::perMinute(20),
        'user-server-files'
    );

    App::getInstance(true)->registerServerRoute(
        $routes,
        'session-server-file-operation-cancel',
        '/api/user/servers/{uuidShort}/file-operations/{operationId}',
        function (Request $request, array $args) {
            $uuidShort = $args['uuidShort'] ?? null;
            if (!$uuidShort) {
                return ApiResponse::error('Missing or invalid UUID short', 'INVALID_UUID_SHORT', 400);
            }
            $operationId = (string) ($args['operationId'] ?? '');

            return (new ServerFilesController())->cancelFileOperation($request, $uuidShort, $operationId);
        },
        'uuidShort',
        ['DELETE'],
        Rate::perMinute(30),
        'user-server-files'
    );
};
