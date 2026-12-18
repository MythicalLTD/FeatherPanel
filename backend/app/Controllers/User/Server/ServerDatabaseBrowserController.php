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
use App\Chat\Server;
use App\SubuserPermissions;
use App\Chat\ServerActivity;
use App\Chat\ServerDatabase;
use App\Helpers\ApiResponse;
use App\Helpers\FeatureFlags;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use App\Services\Database\DatabaseTableBrowser;
use App\Services\Database\DatabaseBrowserException;

/**
 * Table and row browser for a server's databases.
 *
 * Browsing needs database.read, changing rows needs database.update. The connection uses the
 * server database's own credentials and never returns them.
 */
class ServerDatabaseBrowserController
{
    use CheckSubuserPermissionsTrait;

    /** @var (callable(array<string, mixed>): DatabaseTableBrowser)|null */
    private $connector;

    /**
     * @param (callable(array<string, mixed>): DatabaseTableBrowser)|null $connector override for tests
     */
    public function __construct(?callable $connector = null)
    {
        $this->connector = $connector;
    }

    #[OA\Get(
        path: '/api/user/servers/{uuidShort}/databases/{databaseId}/browser/tables',
        summary: 'List tables of a server database',
        tags: ['User - Server Databases'],
        parameters: [
            new OA\Parameter(name: 'uuidShort', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'databaseId', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [new OA\Response(response: 200, description: 'Tables with row estimate and size')]
    )]
    public function tables(Request $request, array $server, int $databaseId): Response
    {
        return $this->run($request, $server, $databaseId, SubuserPermissions::DATABASE_READ, function (DatabaseTableBrowser $browser, array $database): Response {
            return ApiResponse::success([
                'database' => ['id' => (int) $database['id'], 'name' => (string) $database['database']],
                'tables' => $browser->tables(),
            ], 'Tables fetched successfully', 200);
        });
    }

    #[OA\Get(
        path: '/api/user/servers/{uuidShort}/databases/{databaseId}/browser/tables/{table}',
        summary: 'Columns, primary key and rows of a table',
        tags: ['User - Server Databases'],
        parameters: [
            new OA\Parameter(name: 'uuidShort', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'databaseId', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'table', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'page', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'per_page', in: 'query', required: false, schema: new OA\Schema(type: 'integer', maximum: 100)),
            new OA\Parameter(name: 'search', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'sort_col', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'sort_dir', in: 'query', required: false, schema: new OA\Schema(type: 'string', enum: ['asc', 'desc'])),
        ],
        responses: [new OA\Response(response: 200, description: 'Table data'), new OA\Response(response: 404, description: 'Table not found')]
    )]
    public function table(Request $request, array $server, int $databaseId, string $table): Response
    {
        return $this->run($request, $server, $databaseId, SubuserPermissions::DATABASE_READ, function (DatabaseTableBrowser $browser) use ($request, $table): Response {
            $info = $browser->findTable($table);
            if ($info === null) {
                return ApiResponse::error('Table not found', 'TABLE_NOT_FOUND', 404);
            }
            $columns = $browser->columns($info['name']);
            $sortCol = $request->query->get('sort_col');
            $result = $browser->rows(
                $info,
                $columns,
                (int) $request->query->get('page', 1),
                (int) $request->query->get('per_page', DatabaseTableBrowser::DEFAULT_PER_PAGE),
                (string) $request->query->get('search', ''),
                is_string($sortCol) && $sortCol !== '' ? $sortCol : null,
                (string) $request->query->get('sort_dir', 'asc'),
            );

            return ApiResponse::success([
                'table' => $info,
                'columns' => $columns,
                'primary_key' => $browser->primaryKey($info['name']),
            ] + $result, 'Table fetched successfully', 200);
        });
    }

    #[OA\Post(path: '/api/user/servers/{uuidShort}/databases/{databaseId}/browser/tables/{table}/rows', summary: 'Insert a row', tags: ['User - Server Databases'], responses: [new OA\Response(response: 201, description: 'Inserted')])]
    public function insertRow(Request $request, array $server, int $databaseId, string $table): Response
    {
        return $this->mutate($request, $server, $databaseId, $table, 'database_row_inserted', function (DatabaseTableBrowser $browser, array $info, array $body): array {
            $values = $body['values'] ?? [];
            if (!is_array($values)) {
                throw new DatabaseBrowserException('values must be an object', 'INVALID_VALUES', 422);
            }

            return $browser->insert($info, $browser->columns($info['name']), $values);
        }, 201);
    }

    #[OA\Patch(path: '/api/user/servers/{uuidShort}/databases/{databaseId}/browser/tables/{table}/rows', summary: 'Update a row by primary key', tags: ['User - Server Databases'], responses: [new OA\Response(response: 200, description: 'Updated')])]
    public function updateRow(Request $request, array $server, int $databaseId, string $table): Response
    {
        return $this->mutate($request, $server, $databaseId, $table, 'database_row_updated', function (DatabaseTableBrowser $browser, array $info, array $body): array {
            $key = $body['key'] ?? null;
            $values = $body['values'] ?? null;
            if (!is_array($key) || !is_array($values)) {
                throw new DatabaseBrowserException('key and values must be objects', 'INVALID_VALUES', 422);
            }

            return $browser->update($info, $browser->columns($info['name']), $key, $values);
        });
    }

    #[OA\Delete(path: '/api/user/servers/{uuidShort}/databases/{databaseId}/browser/tables/{table}/rows', summary: 'Delete a row by primary key', tags: ['User - Server Databases'], responses: [new OA\Response(response: 200, description: 'Deleted')])]
    public function deleteRow(Request $request, array $server, int $databaseId, string $table): Response
    {
        return $this->mutate($request, $server, $databaseId, $table, 'database_row_deleted', function (DatabaseTableBrowser $browser, array $info, array $body): array {
            $key = $body['key'] ?? null;
            if (!is_array($key)) {
                throw new DatabaseBrowserException('key must be an object', 'INVALID_ROW_KEY', 422);
            }

            return $browser->delete($info, $key);
        });
    }

    /**
     * Resolve a server route's uuidShort.
     *
     * @return array<string, mixed>|null
     */
    public static function serverFromArgs(array $args): ?array
    {
        $uuidShort = $args['uuidShort'] ?? null;
        if (!is_string($uuidShort) || $uuidShort === '') {
            return null;
        }

        return Server::getServerByUuidShort($uuidShort) ?: null;
    }

    /**
     * @param callable(DatabaseTableBrowser, array<string, mixed>, array<mixed>): array<string, mixed> $action
     */
    private function mutate(Request $request, array $server, int $databaseId, string $table, string $event, callable $action, int $status = 200): Response
    {
        return $this->run($request, $server, $databaseId, SubuserPermissions::DATABASE_UPDATE, function (DatabaseTableBrowser $browser, array $database) use ($request, $server, $table, $event, $action, $status): Response {
            $body = json_decode($request->getContent(), true);
            if (!is_array($body)) {
                return ApiResponse::error('Invalid JSON body', 'INVALID_JSON', 400);
            }
            $info = $browser->findTable($table);
            if ($info === null) {
                return ApiResponse::error('Table not found', 'TABLE_NOT_FOUND', 404);
            }
            $result = $action($browser, $info, $body);
            $user = $request->attributes->get('user');
            ServerActivity::createActivity([
                'server_id' => $server['id'],
                'node_id' => $server['node_id'],
                'user_id' => $user['id'] ?? null,
                'ip' => $user['last_ip'] ?? null,
                'event' => $event,
                'metadata' => json_encode(['database_id' => (int) $database['id'], 'database_name' => $database['database'], 'table' => $info['name']]),
            ]);

            return ApiResponse::success($result, 'Row saved successfully', $status);
        });
    }

    /**
     * Permission check, database lookup, connection and error mapping shared by every endpoint.
     *
     * @param callable(DatabaseTableBrowser, array<string, mixed>): Response $fn
     */
    private function run(Request $request, array $server, int $databaseId, string $permission, callable $fn): Response
    {
        $disabled = FeatureFlags::check(FeatureFlags::DATABASE_BROWSER);
        if ($disabled !== null) {
            return $disabled;
        }

        $denied = $this->checkPermission($request, $server, $permission);
        if ($denied !== null) {
            return $denied;
        }
        // Browsing reads and writes the data itself, which needs the credentials otherwise:
        // database.read alone (part of the read-only preset) only lists the databases.
        $denied = $this->checkPermission($request, $server, SubuserPermissions::DATABASE_VIEW_PASSWORD);
        if ($denied !== null) {
            return $denied;
        }
        $database = ServerDatabase::getServerDatabaseWithDetails($databaseId);
        if (!$database || (int) $database['server_id'] !== (int) $server['id']) {
            return ApiResponse::error('Database not found', 'DATABASE_NOT_FOUND', 404);
        }
        if (!in_array((string) $database['database_type'], ['mysql', 'mariadb'], true)) {
            return ApiResponse::error('The table browser supports MySQL and MariaDB databases', 'UNSUPPORTED_DATABASE_TYPE', 400);
        }

        try {
            $browser = $this->connector !== null ? ($this->connector)($database) : DatabaseTableBrowser::connect($database);
        } catch (\PDOException $e) {
            App::getInstance(true)->getLogger()->warning('Table browser could not connect to database ' . $databaseId . ': ' . $e->getMessage());

            return ApiResponse::error('Could not connect to the database', 'DATABASE_CONNECTION_FAILED', 502);
        }

        try {
            return $fn($browser, $database);
        } catch (DatabaseBrowserException $e) {
            return ApiResponse::error($e->getMessage(), $e->errorCode(), $e->status());
        } catch (\PDOException $e) {
            return ApiResponse::error('Database error: ' . self::cleanError($e), 'QUERY_ERROR', 422);
        }
    }

    /**
     * The driver message without the SQLSTATE prefix.
     */
    private static function cleanError(\PDOException $e): string
    {
        $info = $e->errorInfo;
        if (is_array($info) && isset($info[2]) && is_string($info[2]) && $info[2] !== '') {
            return mb_substr($info[2], 0, 500);
        }

        return mb_substr((string) preg_replace('/^SQLSTATE\[[^\]]+\]:\s*/', '', $e->getMessage()), 0, 500);
    }
}
