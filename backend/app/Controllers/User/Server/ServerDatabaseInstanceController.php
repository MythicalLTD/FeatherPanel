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

namespace App\Controllers\User\Server;

use App\App;
use App\SubuserPermissions;
use App\Chat\ServerActivity;
use App\Chat\ServerDatabase;
use App\Helpers\ApiResponse;
use App\Chat\DatabaseInstance;
use App\Helpers\SubuserPermissionChecker;
use App\Services\FeatherNest\FeatherNestHost;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use App\Services\FeatherNest\FeatherNestClient;
use App\Services\FeatherNest\FeatherNestException;
use App\Services\FeatherNest\FeatherNestInstances;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Management of server databases that run as dedicated FeatherNest instances:
 * live state, power, password rotation, logs, backups and restore.
 */
class ServerDatabaseInstanceController
{
    use CheckSubuserPermissionsTrait;

    private const POWER_ACTIONS = ['start', 'stop', 'restart', 'kill'];

    /** @var (callable(array<string, mixed>): FeatherNestClient)|null */
    private $clientFactory;

    /**
     * @param (callable(array<string, mixed>): FeatherNestClient)|null $clientFactory override for tests
     */
    public function __construct(?callable $clientFactory = null)
    {
        $this->clientFactory = $clientFactory;
    }

    /**
     * GET .../databases/{databaseId}/instance.
     *
     * @param array<string, mixed> $server
     */
    public function show(Request $request, array $server, int $databaseId): Response
    {
        return $this->withInstance($request, $server, $databaseId, SubuserPermissions::DATABASE_READ, function (array $database, array $host, FeatherNestClient $client) use ($request, $server): Response {
            $live = $client->getInstance((string) $database['nest_instance_id']);

            return ApiResponse::success(FeatherNestInstances::view($database, $host, $this->canViewPassword($request, $server), $live));
        });
    }

    /**
     * POST .../databases/{databaseId}/instance/power {"action": "start|stop|restart|kill"}.
     *
     * @param array<string, mixed> $server
     */
    public function power(Request $request, array $server, int $databaseId): Response
    {
        $body = json_decode($request->getContent(), true);
        $action = is_array($body) && is_string($body['action'] ?? null) ? $body['action'] : '';
        if (!in_array($action, self::POWER_ACTIONS, true)) {
            return ApiResponse::error('Action must be one of ' . implode(', ', self::POWER_ACTIONS), 'INVALID_POWER_ACTION', 400);
        }

        return $this->withInstance($request, $server, $databaseId, SubuserPermissions::DATABASE_UPDATE, function (array $database, array $host, FeatherNestClient $client) use ($request, $server, $action): Response {
            $live = $client->power((string) $database['nest_instance_id'], $action);
            $this->logActivity($request, $server, 'database_instance_power', ['database_id' => (int) $database['id'], 'action' => $action]);

            return ApiResponse::success(FeatherNestInstances::view($database, $host, $this->canViewPassword($request, $server), $live));
        });
    }

    /**
     * POST .../databases/{databaseId}/instance/rotate-password.
     *
     * @param array<string, mixed> $server
     */
    public function rotatePassword(Request $request, array $server, int $databaseId): Response
    {
        return $this->withInstance($request, $server, $databaseId, SubuserPermissions::DATABASE_UPDATE, function (array $database, array $host) use ($request, $server): Response {
            $password = FeatherNestInstances::rotatePassword($database, $host);
            $this->logActivity($request, $server, 'database_password_rotated', ['database_id' => (int) $database['id'], 'database_name' => $database['database']]);
            $canView = $this->canViewPassword($request, $server);
            $database['password'] = $password;

            return ApiResponse::success([
                'password' => $canView ? $password : '[REDACTED]',
                'feathernest' => FeatherNestInstances::view($database, $host, $canView),
            ], 'Password rotated');
        });
    }

    /**
     * GET .../databases/{databaseId}/instance/logs?tail=200.
     *
     * @param array<string, mixed> $server
     */
    public function logs(Request $request, array $server, int $databaseId): Response
    {
        $tail = (int) $request->query->get('tail', 200);

        return $this->withInstance($request, $server, $databaseId, SubuserPermissions::DATABASE_READ, function (array $database, array $host, FeatherNestClient $client) use ($tail): Response {
            $raw = $client->logs((string) $database['nest_instance_id'], $tail);

            return ApiResponse::success(['lines' => $raw === '' ? [] : explode("\n", rtrim($raw, "\n"))]);
        });
    }

    /**
     * GET .../databases/{databaseId}/instance/backups.
     *
     * @param array<string, mixed> $server
     */
    public function backups(Request $request, array $server, int $databaseId): Response
    {
        return $this->withInstance($request, $server, $databaseId, SubuserPermissions::DATABASE_READ, function (array $database, array $host, FeatherNestClient $client): Response {
            return ApiResponse::success(['data' => $client->backups((string) $database['nest_instance_id'])]);
        });
    }

    /**
     * POST .../databases/{databaseId}/instance/backups.
     *
     * @param array<string, mixed> $server
     */
    public function createBackup(Request $request, array $server, int $databaseId): Response
    {
        return $this->withInstance($request, $server, $databaseId, SubuserPermissions::DATABASE_UPDATE, function (array $database, array $host, FeatherNestClient $client) use ($request, $server): Response {
            $backup = $client->createBackup((string) $database['nest_instance_id']);
            $this->logActivity($request, $server, 'database_backup_created', ['database_id' => (int) $database['id'], 'backup_id' => $backup['id'] ?? null]);

            return ApiResponse::success($backup, 'Backup created', 201);
        });
    }

    /**
     * DELETE .../databases/{databaseId}/instance/backups/{backupId}.
     *
     * @param array<string, mixed> $server
     */
    public function deleteBackup(Request $request, array $server, int $databaseId, string $backupId): Response
    {
        if (!self::validBackupId($backupId)) {
            return ApiResponse::error('Invalid backup ID', 'INVALID_BACKUP_ID', 400);
        }

        return $this->withInstance($request, $server, $databaseId, SubuserPermissions::DATABASE_UPDATE, function (array $database, array $host, FeatherNestClient $client) use ($request, $server, $backupId): Response {
            $client->deleteBackup((string) $database['nest_instance_id'], $backupId);
            $this->logActivity($request, $server, 'database_backup_deleted', ['database_id' => (int) $database['id'], 'backup_id' => $backupId]);

            return ApiResponse::success([], 'Backup deleted');
        });
    }

    /**
     * POST .../databases/{databaseId}/instance/backups/{backupId}/restore.
     *
     * @param array<string, mixed> $server
     */
    public function restore(Request $request, array $server, int $databaseId, string $backupId): Response
    {
        if (!self::validBackupId($backupId)) {
            return ApiResponse::error('Invalid backup ID', 'INVALID_BACKUP_ID', 400);
        }

        return $this->withInstance($request, $server, $databaseId, SubuserPermissions::DATABASE_UPDATE, function (array $database, array $host, FeatherNestClient $client) use ($request, $server, $backupId): Response {
            $live = $client->restore((string) $database['nest_instance_id'], $backupId);
            $this->logActivity($request, $server, 'database_backup_restored', ['database_id' => (int) $database['id'], 'backup_id' => $backupId]);

            return ApiResponse::success(FeatherNestInstances::view($database, $host, $this->canViewPassword($request, $server), $live), 'Backup restored');
        });
    }

    /**
     * GET .../databases/{databaseId}/instance/backups/{backupId}/download.
     *
     * @param array<string, mixed> $server
     */
    public function downloadBackup(Request $request, array $server, int $databaseId, string $backupId): Response
    {
        if (!self::validBackupId($backupId)) {
            return ApiResponse::error('Invalid backup ID', 'INVALID_BACKUP_ID', 400);
        }

        return $this->withInstance($request, $server, $databaseId, SubuserPermissions::DATABASE_UPDATE, function (array $database, array $host, FeatherNestClient $client) use ($request, $server, $backupId): Response {
            $stream = $client->downloadBackup((string) $database['nest_instance_id'], $backupId);
            $ext = match ((string) $database['nest_engine']) {
                'redis' => 'rdb.gz',
                'mongodb' => 'archive.gz',
                default => 'sql.gz',
            };
            $filename = preg_replace('/[^A-Za-z0-9_.-]/', '_', $database['database'] . '-' . $backupId) . '.' . $ext;
            $this->logActivity($request, $server, 'database_backup_downloaded', ['database_id' => (int) $database['id'], 'backup_id' => $backupId]);

            return new StreamedResponse(function () use ($stream): void {
                while (!$stream->eof()) {
                    echo $stream->read(1048576);
                    flush();
                }
                $stream->close();
            }, 200, [
                'Content-Type' => 'application/gzip',
                'Content-Disposition' => 'attachment; filename="' . $filename . '"',
                'X-Accel-Buffering' => 'no',
                'Cache-Control' => 'no-store',
            ]);
        });
    }

    /**
     * Load the server database, check permission, make sure it is a FeatherNest
     * instance, and map node errors to API responses.
     *
     * @param array<string, mixed> $server
     * @param callable(array<string, mixed>, array<string, mixed>, FeatherNestClient): Response $fn
     */
    private function withInstance(Request $request, array $server, int $databaseId, string $permission, callable $fn): Response
    {
        $denied = $this->checkPermission($request, $server, $permission);
        if ($denied !== null) {
            return $denied;
        }
        $database = ServerDatabase::getServerDatabaseWithDetails($databaseId);
        if (!$database || (int) $database['server_id'] !== (int) $server['id']) {
            return ApiResponse::error('Database not found', 'DATABASE_NOT_FOUND', 404);
        }
        if (!FeatherNestInstances::isNestRow($database)) {
            return ApiResponse::error('This database is not a dedicated instance', 'NOT_A_FEATHERNEST_INSTANCE', 400);
        }
        $host = DatabaseInstance::getDatabaseById((int) $database['database_host_id']);
        if (!FeatherNestHost::isFeatherNest($host)) {
            return ApiResponse::error('Database host not found', 'DATABASE_HOST_NOT_FOUND', 404);
        }

        try {
            $client = $this->clientFactory !== null ? ($this->clientFactory)($host) : FeatherNestClient::forHost($host, 60);

            return $fn($database, $host, $client);
        } catch (FeatherNestException $e) {
            return ApiResponse::error($e->getMessage(), 'FEATHERNEST_ERROR', $e->httpStatus());
        } catch (\Throwable $e) {
            App::getInstance(true)->getLogger()->error('FeatherNest instance action failed: ' . $e->getMessage());

            return ApiResponse::error('The database node returned an unexpected error', 'FEATHERNEST_ERROR', 500);
        }
    }

    /**
     * @param array<string, mixed> $server
     */
    private function canViewPassword(Request $request, array $server): bool
    {
        $user = $request->attributes->get('user');

        return SubuserPermissionChecker::hasPermission((int) ($user['id'] ?? 0), (int) ($server['id'] ?? 0), SubuserPermissions::DATABASE_VIEW_PASSWORD);
    }

    private static function validBackupId(string $backupId): bool
    {
        return preg_match('/^[A-Za-z0-9][A-Za-z0-9._~+=-]{0,63}$/', $backupId) === 1;
    }

    /**
     * @param array<string, mixed> $server
     * @param array<string, mixed> $metadata
     */
    private function logActivity(Request $request, array $server, string $event, array $metadata): void
    {
        $user = $request->attributes->get('user');
        ServerActivity::createActivity([
            'server_id' => $server['id'],
            'node_id' => $server['node_id'],
            'user_id' => $user['id'] ?? null,
            'ip' => $user['last_ip'] ?? null,
            'event' => $event,
            'metadata' => json_encode($metadata),
        ]);
    }
}
