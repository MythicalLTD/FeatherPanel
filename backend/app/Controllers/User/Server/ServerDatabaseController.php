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
use App\Chat\Node;
use App\Chat\Server;
use App\SubuserPermissions;
use App\Chat\ServerActivity;
use App\Chat\ServerDatabase;
use App\Helpers\ApiResponse;
use OpenApi\Attributes as OA;
use App\Chat\DatabaseInstance;
use App\Helpers\ServerGateway;
use App\Helpers\RemoteDatabaseProvisioner;
use App\Helpers\Validation\RequestValidator;
use App\Services\FeatherNest\FeatherNestHost;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use App\Services\FeatherNest\FeatherNestClient;
use App\Plugins\Events\Events\ServerDatabaseEvent;
use App\Services\FeatherNest\FeatherNestException;
use App\Services\FeatherNest\FeatherNestInstances;

#[OA\Schema(
    schema: 'ServerDatabase',
    type: 'object',
    properties: [
        new OA\Property(property: 'id', type: 'integer', description: 'Database ID'),
        new OA\Property(property: 'server_id', type: 'integer', description: 'Server ID'),
        new OA\Property(property: 'database_host_id', type: 'integer', description: 'Database host ID'),
        new OA\Property(property: 'database', type: 'string', description: 'Database name'),
        new OA\Property(property: 'username', type: 'string', description: 'Database username'),
        new OA\Property(property: 'password', type: 'string', description: 'Database password'),
        new OA\Property(property: 'remote', type: 'string', description: 'Remote access pattern'),
        new OA\Property(property: 'max_connections', type: 'integer', description: 'Maximum connections'),
        new OA\Property(property: 'database_host_name', type: 'string', description: 'Database host name'),
        new OA\Property(property: 'database_host', type: 'string', description: 'Database host address'),
        new OA\Property(property: 'database_port', type: 'integer', description: 'Database host port'),
        new OA\Property(property: 'database_type', type: 'string', description: 'Database type'),
        new OA\Property(property: 'created_at', type: 'string', format: 'date-time', description: 'Creation timestamp'),
        new OA\Property(property: 'updated_at', type: 'string', format: 'date-time', description: 'Last update timestamp'),
    ]
)]
#[OA\Schema(
    schema: 'DatabasePagination',
    type: 'object',
    properties: [
        new OA\Property(property: 'current_page', type: 'integer', description: 'Current page number'),
        new OA\Property(property: 'per_page', type: 'integer', description: 'Records per page'),
        new OA\Property(property: 'total', type: 'integer', description: 'Total number of records'),
        new OA\Property(property: 'last_page', type: 'integer', description: 'Last page number'),
        new OA\Property(property: 'from', type: 'integer', description: 'Starting record number'),
        new OA\Property(property: 'to', type: 'integer', description: 'Ending record number'),
    ]
)]
#[OA\Schema(
    schema: 'DatabaseCreateRequest',
    type: 'object',
    required: ['database_host_id', 'database_name'],
    properties: [
        new OA\Property(property: 'database_host_id', type: 'integer', description: 'Database host ID'),
        new OA\Property(property: 'database_name', type: 'string', description: 'Database name (without server prefix)'),
        new OA\Property(property: 'remote', type: 'string', nullable: true, description: 'Remote access pattern', default: '%'),
        new OA\Property(property: 'max_connections', type: 'integer', nullable: true, description: 'Maximum connections', default: 0),
    ]
)]
#[OA\Schema(
    schema: 'DatabaseCreateResponse',
    type: 'object',
    properties: [
        new OA\Property(property: 'id', type: 'integer', description: 'Created database ID'),
        new OA\Property(property: 'database_name', type: 'string', description: 'Generated database name'),
        new OA\Property(property: 'username', type: 'string', description: 'Generated username'),
        new OA\Property(property: 'password', type: 'string', description: 'Generated password'),
        new OA\Property(property: 'message', type: 'string', description: 'Success message'),
    ]
)]
#[OA\Schema(
    schema: 'DatabaseUpdateRequest',
    type: 'object',
    properties: [
        new OA\Property(property: 'remote', type: 'string', nullable: true, description: 'Remote access pattern'),
        new OA\Property(property: 'max_connections', type: 'integer', nullable: true, description: 'Maximum connections'),
    ]
)]
#[OA\Schema(
    schema: 'DatabaseHost',
    type: 'object',
    properties: [
        new OA\Property(property: 'id', type: 'integer', description: 'Database host ID'),
        new OA\Property(property: 'name', type: 'string', description: 'Database host name'),
        new OA\Property(property: 'database_host', type: 'string', description: 'Database host address'),
        new OA\Property(property: 'database_port', type: 'integer', description: 'Database host port'),
        new OA\Property(property: 'database_type', type: 'string', description: 'Database type'),
        new OA\Property(property: 'database_username', type: 'string', description: 'Database host username'),
        new OA\Property(property: 'node_name', type: 'string', nullable: true, description: 'Associated node name'),
        new OA\Property(property: 'healthy', type: 'boolean', description: 'Health status'),
    ]
)]
#[OA\Schema(
    schema: 'ConnectionTestResponse',
    type: 'object',
    properties: [
        new OA\Property(property: 'database_host_id', type: 'integer', description: 'Database host ID'),
        new OA\Property(property: 'healthy', type: 'boolean', description: 'Connection health status'),
        new OA\Property(property: 'message', type: 'string', description: 'Connection test message'),
        new OA\Property(property: 'response_time', type: 'number', nullable: true, description: 'Response time in milliseconds'),
    ]
)]
class ServerDatabaseController
{
    use CheckSubuserPermissionsTrait;

    /**
     * Get all databases for a server.
     *
     * @param Request $request The HTTP request
     * @param string $serverUuid The server UUID
     *
     * @return Response The HTTP response
     */
    #[OA\Get(
        path: '/api/user/servers/{uuidShort}/databases',
        summary: 'Get server databases',
        description: 'Retrieve all databases for a specific server that the user owns or has subuser access to, with pagination and search functionality.',
        tags: ['User - Server Databases'],
        parameters: [
            new OA\Parameter(
                name: 'uuidShort',
                in: 'path',
                description: 'Server short UUID',
                required: true,
                schema: new OA\Schema(type: 'string')
            ),
            new OA\Parameter(
                name: 'page',
                in: 'query',
                description: 'Page number for pagination',
                required: false,
                schema: new OA\Schema(type: 'integer', minimum: 1, default: 1)
            ),
            new OA\Parameter(
                name: 'per_page',
                in: 'query',
                description: 'Number of records per page',
                required: false,
                schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 20)
            ),
            new OA\Parameter(
                name: 'search',
                in: 'query',
                description: 'Search term to filter databases by name, username, or host',
                required: false,
                schema: new OA\Schema(type: 'string')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Server databases retrieved successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/ServerDatabase')),
                        new OA\Property(property: 'pagination', ref: '#/components/schemas/DatabasePagination'),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Missing or invalid UUID short'),
            new OA\Response(response: 401, description: 'Unauthorized - User not authenticated'),
            new OA\Response(response: 403, description: 'Forbidden - Access denied to server'),
            new OA\Response(response: 404, description: 'Not found - Server not found'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to retrieve databases'),
        ]
    )]
    public function getServerDatabases(Request $request, string $serverUuid): Response
    {
        // Get server info
        $server = Server::getServerByUuid($serverUuid);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }

        // Check database.read permission
        $permissionCheck = $this->checkPermission($request, $server, SubuserPermissions::DATABASE_READ);
        if ($permissionCheck !== null) {
            return $permissionCheck;
        }

        $query = RequestValidator::query($request, [
            'page' => 'sometimes|nullable|integer',
            'per_page' => 'sometimes|nullable|integer',
            'search' => 'sometimes|nullable|string|max:255|single_line',
        ]);
        if ($query instanceof Response) {
            return $query;
        }

        // Get page and per_page from query parameters
        $page = max(1, (int) ($query['page'] ?? 1));
        $perPage = max(1, min(100, (int) ($query['per_page'] ?? 20)));
        $search = (string) ($query['search'] ?? '');

        // Get server databases from database with pagination and details
        $serverDatabases = ServerDatabase::getServerDatabasesWithDetailsByServerId($server['id']);

        // Apply search filter if provided
        if (!empty($search)) {
            $serverDatabases = array_filter($serverDatabases, function ($database) use ($search) {
                return stripos($database['database'], $search) !== false
                    || stripos($database['username'], $search) !== false
                    || stripos($database['database_host_name'], $search) !== false;
            });
        }

        // Apply pagination
        $total = count($serverDatabases);
        $offset = ($page - 1) * $perPage;
        $serverDatabases = array_slice($serverDatabases, $offset, $perPage);
        $hostCache = [];
        foreach ($serverDatabases as &$database) {
            $hostId = (int) ($database['database_host_id'] ?? 0);
            $hostCache[$hostId] ??= DatabaseInstance::getDatabaseById($hostId);
            $this->applyConnectionHost($database, $hostCache[$hostId], false);
        }
        unset($database);

        return ApiResponse::success([
            'data' => $serverDatabases,
            'pagination' => [
                'current_page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => ceil($total / $perPage),
                'from' => ($page - 1) * $perPage + 1,
                'to' => min($page * $perPage, $total),
            ],
        ]);
    }

    /**
     * Get a specific server database.
     *
     * @param Request $request The HTTP request
     * @param string $serverUuid The server UUID
     * @param int $databaseId The database ID
     *
     * @return Response The HTTP response
     */
    #[OA\Get(
        path: '/api/user/servers/{uuidShort}/databases/{databaseId}',
        summary: 'Get specific database',
        description: 'Retrieve details of a specific database for a server that the user owns or has subuser access to.',
        tags: ['User - Server Databases'],
        parameters: [
            new OA\Parameter(
                name: 'uuidShort',
                in: 'path',
                description: 'Server short UUID',
                required: true,
                schema: new OA\Schema(type: 'string')
            ),
            new OA\Parameter(
                name: 'databaseId',
                in: 'path',
                description: 'Database ID',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Database details retrieved successfully',
                content: new OA\JsonContent(ref: '#/components/schemas/ServerDatabase')
            ),
            new OA\Response(response: 400, description: 'Bad request - Missing or invalid parameters'),
            new OA\Response(response: 401, description: 'Unauthorized - User not authenticated'),
            new OA\Response(response: 403, description: 'Forbidden - Access denied to server'),
            new OA\Response(response: 404, description: 'Not found - Server or database not found'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to retrieve database'),
        ]
    )]
    public function getServerDatabase(Request $request, string $serverUuid, int $databaseId): Response
    {
        // Get server info
        $server = Server::getServerByUuid($serverUuid);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }

        // Check database.read permission
        $permissionCheck = $this->checkPermission($request, $server, SubuserPermissions::DATABASE_READ);
        if ($permissionCheck !== null) {
            return $permissionCheck;
        }

        // Get database info with details
        $database = ServerDatabase::getServerDatabaseWithDetails($databaseId);
        if (!$database) {
            return ApiResponse::error('Database not found', 'DATABASE_NOT_FOUND', 404);
        }

        // Verify database belongs to this server
        if ($database['server_id'] != $server['id']) {
            return ApiResponse::error('Database not found', 'DATABASE_NOT_FOUND', 404);
        }

        // Check if user has permission to view password
        $user = $request->attributes->get('user');
        $userId = $user['id'] ?? 0;
        $serverId = $server['id'] ?? 0;

        $canViewPassword = \App\Helpers\SubuserPermissionChecker::hasPermission($userId, $serverId, SubuserPermissions::DATABASE_VIEW_PASSWORD);
        if (!$canViewPassword) {
            // User cannot view password, redact it
            $database['password'] = '[REDACTED]';
        }

        $databaseHost = DatabaseInstance::getDatabaseById((int) ($database['database_host_id'] ?? 0));
        $this->applyConnectionHost($database, $databaseHost, true, $canViewPassword);

        // Get node information
        $node = Node::getNodeById($server['node_id']);
        if (!$node) {
            return ApiResponse::error('Node not found', 'NODE_NOT_FOUND', 404);
        }

        // Log activity
        $this->logActivity($server, $node, 'database_details_retrieved', $database, $user);

        return ApiResponse::success($database);
    }

    /**
     * Create a new server database.
     *
     * @param Request $request The HTTP request
     * @param string $serverUuid The server UUID
     *
     * @return Response The HTTP response
     */
    #[OA\Post(
        path: '/api/user/servers/{uuidShort}/databases',
        summary: 'Create database',
        description: 'Create a new database for a server. Checks database limits and creates database on the specified host.',
        tags: ['User - Server Databases'],
        parameters: [
            new OA\Parameter(
                name: 'uuidShort',
                in: 'path',
                description: 'Server short UUID',
                required: true,
                schema: new OA\Schema(type: 'string')
            ),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/DatabaseCreateRequest')
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'Database created successfully',
                content: new OA\JsonContent(ref: '#/components/schemas/DatabaseCreateResponse')
            ),
            new OA\Response(response: 400, description: 'Bad request - Missing UUID, database limit reached, or invalid request body'),
            new OA\Response(response: 401, description: 'Unauthorized - User not authenticated'),
            new OA\Response(response: 403, description: 'Forbidden - Access denied to server'),
            new OA\Response(response: 404, description: 'Not found - Server or database host not found'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to create database'),
        ]
    )]
    public function createServerDatabase(Request $request, string $serverUuid): Response
    {
        // Get server info
        $server = Server::getServerByUuid($serverUuid);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }

        // Check database.create permission
        $permissionCheck = $this->checkPermission($request, $server, SubuserPermissions::DATABASE_CREATE);
        if ($permissionCheck !== null) {
            return $permissionCheck;
        }

        // Check database limit
        $currentDatabases = count(ServerDatabase::getServerDatabasesWithDetailsByServerId($server['id']));
        $databaseLimit = (int) ($server['database_limit'] ?? 1);

        if ($currentDatabases >= $databaseLimit) {
            return ApiResponse::error('Database limit reached', 'DATABASE_LIMIT_REACHED', 400);
        }

        // Parse request body
        $body = RequestValidator::json($request, [
            'database_host_id' => 'required|integer|min:1|max:2147483647',
            'database_name' => 'required|string|max:64|single_line',
            'remote' => 'sometimes|nullable|string|max:191|single_line',
            'max_connections' => 'sometimes|nullable|integer|min:0|max:2147483647',
            'engine' => 'sometimes|nullable|string|max:16|single_line',
        ]);
        if ($body instanceof Response) {
            return $body;
        }
        $body['database_host_id'] = (int) $body['database_host_id'];

        // Get database host info
        $databaseHost = DatabaseInstance::getDatabaseById($body['database_host_id']);
        if (!$databaseHost) {
            return ApiResponse::error('Database host not found', 'DATABASE_HOST_NOT_FOUND', 404);
        }

        // Host must be global (all nodes) or tied to this server's node
        $hostNodeId = $databaseHost['node_id'] ?? null;
        if ($hostNodeId !== null && (int) $hostNodeId > 0 && (int) $server['node_id'] !== (int) $hostNodeId) {
            return ApiResponse::error(
                'This database host is assigned to a different node. Choose a host for this server\'s node or a global host.',
                'DATABASE_HOST_NODE_MISMATCH',
                400
            );
        }

        if (FeatherNestHost::isFeatherNest($databaseHost)) {
            return $this->createFeatherNestInstance($request, $server, $databaseHost, $body);
        }

        // Check if database type is supported
        if (!in_array($databaseHost['database_type'], ['mysql', 'mariadb', 'postgresql'])) {
            return ApiResponse::error(
                'Database type ' . $databaseHost['database_type'] . ' is not supported for user database creation.',
                'UNSUPPORTED_DATABASE_TYPE',
                400
            );
        }

        // Generate database name: s{server_id}_{database_name}
        $namePart = trim((string) $body['database_name']);
        $databaseName = 's' . $server['id'] . '_' . $namePart;
        $nameError = RemoteDatabaseProvisioner::validateDatabaseName($namePart, $databaseName);
        if ($nameError !== null) {
            return ApiResponse::error($nameError, 'INVALID_DATABASE_NAME', 400);
        }

        // Generate username: u{server_id}_{random_string}
        $username = 'u' . $server['id'] . '_' . $this->generateRandomString(10);

        // Generate password
        $password = $this->generateRandomString(16);

        try {
            // Create database and user on the database host
            $this->createDatabaseOnHost($databaseHost, $databaseName, $username, $password);

            // Create server database record
            $databaseData = [
                'server_id' => $server['id'],
                'database_host_id' => $body['database_host_id'],
                'database' => $databaseName,
                'username' => $username,
                'password' => $password,
                'remote' => $body['remote'] ?? '%',
                'max_connections' => (int) ($body['max_connections'] ?? 0),
                'created_at' => date('Y-m-d H:i:s'),
                'updated_at' => date('Y-m-d H:i:s'),
            ];

            $databaseId = ServerDatabase::createServerDatabase($databaseData);
            if (!$databaseId) {
                // Rollback: delete the created database and user
                $this->deleteDatabaseFromHost($databaseHost, $databaseName, $username);

                return ApiResponse::error('Failed to create server database record', 'CREATION_FAILED', 500);
            }

            // Get node information
            $node = Node::getNodeById($server['node_id']);
            if (!$node) {
                return ApiResponse::error('Node not found', 'NODE_NOT_FOUND', 404);
            }

            // Log activity
            $user = $request->attributes->get('user');
            $this->logActivity($server, $node, 'database_created', [
                'database_id' => $databaseId,
                'database_name' => $databaseName,
                'username' => $username,
                'database_host_name' => $databaseHost['name'],
            ], $user);

            // Emit event
            global $eventManager;
            if (isset($eventManager)) {
                $eventManager->emit(
                    ServerDatabaseEvent::onServerDatabaseCreated(),
                    [
                        'user_uuid' => $request->attributes->get('user')['uuid'],
                        'server_uuid' => $server['uuid'],
                        'database_id' => $databaseId,
                    ]
                );
            }

            return ApiResponse::success([
                'id' => $databaseId,
                'database_name' => $databaseName,
                'username' => $username,
                'password' => $password,
                'message' => 'Database created successfully',
            ]);
        } catch (\Exception $e) {
            App::getInstance(true)->getLogger()->error('Failed to create database: ' . $e->getMessage());

            return ApiResponse::error('Failed to create database: ' . $e->getMessage(), 'CREATION_FAILED', 500);
        }
    }

    /**
     * Update a server database.
     *
     * @param Request $request The HTTP request
     * @param string $serverUuid The server UUID
     * @param int $databaseId The database ID
     *
     * @return Response The HTTP response
     */
    #[OA\Patch(
        path: '/api/user/servers/{uuidShort}/databases/{databaseId}',
        summary: 'Update database',
        description: 'Update database settings including remote access pattern and maximum connections.',
        tags: ['User - Server Databases'],
        parameters: [
            new OA\Parameter(
                name: 'uuidShort',
                in: 'path',
                description: 'Server short UUID',
                required: true,
                schema: new OA\Schema(type: 'string')
            ),
            new OA\Parameter(
                name: 'databaseId',
                in: 'path',
                description: 'Database ID',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/DatabaseUpdateRequest')
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'Database updated successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'message', type: 'string', description: 'Success message'),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Missing parameters or invalid request body'),
            new OA\Response(response: 401, description: 'Unauthorized - User not authenticated'),
            new OA\Response(response: 403, description: 'Forbidden - Access denied to server'),
            new OA\Response(response: 404, description: 'Not found - Server or database not found'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to update database'),
        ]
    )]
    public function updateServerDatabase(Request $request, string $serverUuid, int $databaseId): Response
    {
        // Get server info
        $server = Server::getServerByUuid($serverUuid);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }

        // Check database.update permission
        $permissionCheck = $this->checkPermission($request, $server, SubuserPermissions::DATABASE_UPDATE);
        if ($permissionCheck !== null) {
            return $permissionCheck;
        }

        // Get database info
        $database = ServerDatabase::getServerDatabaseById($databaseId);
        if (!$database) {
            return ApiResponse::error('Database not found', 'DATABASE_NOT_FOUND', 404);
        }

        // Verify database belongs to this server
        if ($database['server_id'] != $server['id']) {
            return ApiResponse::error('Database not found', 'DATABASE_NOT_FOUND', 404);
        }

        // Parse request body
        $body = RequestValidator::json($request, [
            'remote' => 'sometimes|nullable|string|max:191|single_line',
            'max_connections' => 'sometimes|nullable|integer|min:0|max:2147483647',
        ]);
        if ($body instanceof Response) {
            return $body;
        }

        // Prepare update data
        $updateData = [];
        if (isset($body['remote'])) {
            $updateData['remote'] = $body['remote'];
        }
        if (isset($body['max_connections'])) {
            $updateData['max_connections'] = (int) $body['max_connections'];
        }

        if (empty($updateData)) {
            return ApiResponse::error('No valid fields to update', 'NO_VALID_FIELDS', 400);
        }

        // Update the database
        if (!ServerDatabase::updateServerDatabase($databaseId, $updateData)) {
            return ApiResponse::error('Failed to update database', 'UPDATE_FAILED', 500);
        }

        // Get node information
        $node = Node::getNodeById($server['node_id']);
        if (!$node) {
            return ApiResponse::error('Node not found', 'NODE_NOT_FOUND', 404);
        }

        // Log activity
        $user = $request->attributes->get('user');
        $this->logActivity($server, $node, 'database_updated', [
            'database_id' => $databaseId,
            'database_name' => $database['database'],
            'updated_fields' => array_keys($updateData),
        ], $user);

        // Emit event
        global $eventManager;
        if (isset($eventManager)) {
            $eventManager->emit(
                ServerDatabaseEvent::onServerDatabaseUpdated(),
                [
                    'user_uuid' => $request->attributes->get('user')['uuid'],
                    'server_uuid' => $server['uuid'],
                    'database_id' => $databaseId,
                ]
            );
        }

        return ApiResponse::success([
            'message' => 'Database updated successfully',
        ]);
    }

    /**
     * Delete a server database.
     *
     * @param Request $request The HTTP request
     * @param string $serverUuid The server UUID
     * @param int $databaseId The database ID
     *
     * @return Response The HTTP response
     */
    #[OA\Delete(
        path: '/api/user/servers/{uuidShort}/databases/{databaseId}',
        summary: 'Delete database',
        description: 'Permanently delete a database from a server. This action cannot be undone.',
        tags: ['User - Server Databases'],
        parameters: [
            new OA\Parameter(
                name: 'uuidShort',
                in: 'path',
                description: 'Server short UUID',
                required: true,
                schema: new OA\Schema(type: 'string')
            ),
            new OA\Parameter(
                name: 'databaseId',
                in: 'path',
                description: 'Database ID',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Database deleted successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'message', type: 'string', description: 'Success message'),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Missing parameters'),
            new OA\Response(response: 401, description: 'Unauthorized - User not authenticated'),
            new OA\Response(response: 403, description: 'Forbidden - Access denied to server'),
            new OA\Response(response: 404, description: 'Not found - Server, database, or database host not found'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to delete database'),
        ]
    )]
    public function deleteServerDatabase(Request $request, string $serverUuid, int $databaseId): Response
    {
        // Get server info
        $server = Server::getServerByUuid($serverUuid);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }

        // Check database.delete permission
        $permissionCheck = $this->checkPermission($request, $server, SubuserPermissions::DATABASE_DELETE);
        if ($permissionCheck !== null) {
            return $permissionCheck;
        }

        // Get database info with details
        $database = ServerDatabase::getServerDatabaseWithDetails($databaseId);
        if (!$database) {
            return ApiResponse::error('Database not found', 'DATABASE_NOT_FOUND', 404);
        }

        // Verify database belongs to this server
        if ($database['server_id'] != $server['id']) {
            return ApiResponse::error('Database not found', 'DATABASE_NOT_FOUND', 404);
        }

        // Get database host info
        $databaseHost = DatabaseInstance::getDatabaseById($database['database_host_id']);
        if (!$databaseHost) {
            return ApiResponse::error('Database host not found', 'DATABASE_HOST_NOT_FOUND', 404);
        }

        try {
            // Delete database and user from the database host (or the instance from its FeatherNest node)
            $this->removeFromHost($databaseHost, $database);

            // Delete server database record
            if (!ServerDatabase::deleteServerDatabase($databaseId)) {
                return ApiResponse::error('Failed to delete server database record', 'DELETE_FAILED', 500);
            }

            // Get node information
            $node = Node::getNodeById($server['node_id']);
            if (!$node) {
                return ApiResponse::error('Node not found', 'NODE_NOT_FOUND', 404);
            }

            // Log activity
            $user = $request->attributes->get('user');
            $this->logActivity($server, $node, 'database_deleted', [
                'database_id' => $databaseId,
                'database_name' => $database['database'],
                'username' => $database['username'],
                'database_host_name' => $databaseHost['name'],
            ], $user);

            // Emit event
            global $eventManager;
            if (isset($eventManager)) {
                $eventManager->emit(
                    ServerDatabaseEvent::onServerDatabaseDeleted(),
                    [
                        'user_uuid' => $request->attributes->get('user')['uuid'],
                        'server_uuid' => $server['uuid'],
                        'database_id' => $databaseId,
                    ]
                );
            }

            return ApiResponse::success([
                'message' => 'Database deleted successfully',
            ]);
        } catch (\Exception $e) {
            App::getInstance(true)->getLogger()->error('Failed to delete database: ' . $e->getMessage());

            return ApiResponse::error('Failed to delete database: ' . $e->getMessage(), 'DELETE_FAILED', 500);
        }
    }

    /**
     * Bulk delete server databases.
     *
     * @param Request $request The HTTP request
     * @param string $serverUuid The server UUID
     *
     * @return Response The HTTP response
     */
    #[OA\Delete(
        path: '/api/user/servers/{uuidShort}/databases/bulk-delete',
        summary: 'Bulk delete server databases',
        description: 'Delete multiple databases at once. Pass an array of database IDs, or set all=true to delete every database for the server.',
        tags: ['User - Server Databases'],
        parameters: [
            new OA\Parameter(
                name: 'uuidShort',
                in: 'path',
                description: 'Server short UUID',
                required: true,
                schema: new OA\Schema(type: 'string')
            ),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'ids', type: 'array', items: new OA\Items(type: 'integer'), description: 'Database IDs to delete'),
                    new OA\Property(property: 'all', type: 'boolean', description: 'When true, delete all databases for the server'),
                ]
            )
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'Bulk delete completed',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'deleted_count', type: 'integer'),
                        new OA\Property(property: 'failed_count', type: 'integer'),
                        new OA\Property(property: 'failed', type: 'array', items: new OA\Items(type: 'object')),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Invalid or missing parameters'),
            new OA\Response(response: 401, description: 'Unauthorized - User not authenticated'),
            new OA\Response(response: 403, description: 'Forbidden - Access denied to server'),
            new OA\Response(response: 404, description: 'Not found - Server or node not found'),
            new OA\Response(response: 500, description: 'Internal server error'),
        ]
    )]
    public function bulkDeleteServerDatabases(Request $request, string $serverUuid): Response
    {
        $server = Server::getServerByUuid($serverUuid);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }

        $permissionCheck = $this->checkPermission($request, $server, SubuserPermissions::DATABASE_DELETE);
        if ($permissionCheck !== null) {
            return $permissionCheck;
        }

        $data = RequestValidator::json($request, [
            'all' => 'sometimes|nullable|boolean',
            'ids' => 'sometimes|nullable|array|max:1000',
            'ids.*' => 'integer|min:1|max:2147483647',
        ]);
        if ($data instanceof Response) {
            return $data;
        }

        $deleteAll = !empty($data['all']);
        $ids = $data['ids'] ?? [];

        if (!$deleteAll) {
            if (!is_array($ids) || empty($ids)) {
                return ApiResponse::error('Provide a non-empty ids array or set all=true', 'MISSING_IDS', 400);
            }
            if (count($ids) > 100) {
                return ApiResponse::error('Cannot delete more than 100 databases at once', 'TOO_MANY_IDS', 400);
            }
            $normalizedIds = [];
            foreach ($ids as $id) {
                if (!is_numeric($id) || (int) $id <= 0) {
                    return ApiResponse::error('All IDs must be positive integers', 'INVALID_IDS', 400);
                }
                $normalizedIds[] = (int) $id;
            }
            $ids = array_values(array_unique($normalizedIds));
        }

        $node = Node::getNodeById($server['node_id']);
        if (!$node) {
            return ApiResponse::error('Node not found', 'NODE_NOT_FOUND', 404);
        }

        $databasesToDelete = [];
        if ($deleteAll) {
            $databasesToDelete = ServerDatabase::getServerDatabasesWithDetailsByServerId((int) $server['id']);
        } else {
            foreach ($ids as $databaseId) {
                $database = ServerDatabase::getServerDatabaseWithDetails($databaseId);
                if (!$database || (int) $database['server_id'] !== (int) $server['id']) {
                    continue;
                }
                $databasesToDelete[] = $database;
            }
        }

        if (empty($databasesToDelete)) {
            return ApiResponse::error('No databases to delete', 'NO_DATABASES', 400);
        }

        $deletedCount = 0;
        $failed = [];
        $user = $request->attributes->get('user');

        foreach ($databasesToDelete as $database) {
            $databaseId = (int) $database['id'];
            try {
                $databaseHost = DatabaseInstance::getDatabaseById($database['database_host_id']);
                if (!$databaseHost) {
                    $failed[] = [
                        'id' => $databaseId,
                        'error' => 'Database host not found',
                    ];
                    continue;
                }

                $this->removeFromHost($databaseHost, $database);

                if (!ServerDatabase::deleteServerDatabase($databaseId)) {
                    $failed[] = [
                        'id' => $databaseId,
                        'error' => 'Failed to delete server database record',
                    ];
                    continue;
                }

                $this->logActivity($server, $node, 'database_deleted', [
                    'database_id' => $databaseId,
                    'database_name' => $database['database'],
                    'username' => $database['username'],
                    'database_host_name' => $databaseHost['name'],
                    'bulk' => true,
                ], $user);

                global $eventManager;
                if (isset($eventManager)) {
                    $eventManager->emit(
                        ServerDatabaseEvent::onServerDatabaseDeleted(),
                        [
                            'user_uuid' => $user['uuid'] ?? null,
                            'server_uuid' => $server['uuid'],
                            'database_id' => $databaseId,
                            'bulk' => true,
                        ]
                    );
                }

                ++$deletedCount;
            } catch (\Exception $e) {
                App::getInstance(true)->getLogger()->error(
                    'Failed to bulk delete database ' . $databaseId . ': ' . $e->getMessage()
                );
                $failed[] = [
                    'id' => $databaseId,
                    'error' => $e->getMessage(),
                ];
            }
        }

        return ApiResponse::success([
            'deleted_count' => $deletedCount,
            'failed_count' => count($failed),
            'failed' => $failed,
        ], 'Bulk database delete completed', 200);
    }

    /**
     * Get available database hosts.
     *
     * @param Request $request The HTTP request
     * @param string $serverUuid The server UUID
     *
     * @return Response The HTTP response
     */
    #[OA\Get(
        path: '/api/user/servers/{uuidShort}/databases/hosts',
        summary: 'Get available database hosts',
        description: 'Retrieve all available database hosts that can be used for creating databases.',
        tags: ['User - Server Databases'],
        parameters: [
            new OA\Parameter(
                name: 'uuidShort',
                in: 'path',
                description: 'Server short UUID',
                required: true,
                schema: new OA\Schema(type: 'string')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Database hosts retrieved successfully',
                content: new OA\JsonContent(
                    type: 'array',
                    items: new OA\Items(ref: '#/components/schemas/DatabaseHost')
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Missing or invalid UUID short'),
            new OA\Response(response: 401, description: 'Unauthorized - User not authenticated'),
            new OA\Response(response: 403, description: 'Forbidden - Access denied to server'),
            new OA\Response(response: 404, description: 'Not found - Server not found'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to retrieve database hosts'),
        ]
    )]
    public function getAvailableDatabaseHosts(Request $request, string $serverUuid): Response
    {
        // Get server info
        $server = Server::getServerByUuid($serverUuid);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }

        // Check database.read permission
        $permissionCheck = $this->checkPermission($request, $server, SubuserPermissions::DATABASE_READ);
        if ($permissionCheck !== null) {
            return $permissionCheck;
        }

        // Hosts available for this server: global (all nodes) + hosts for this server's node
        $databaseHosts = DatabaseInstance::getDatabasesForServerNode((int) $server['node_id']);

        // Host credentials (and FeatherNest node tokens) are for the panel only.
        return ApiResponse::success(array_map([FeatherNestHost::class, 'publicHostView'], $databaseHosts));
    }

    /**
     * Check if phpMyAdmin module is installed.
     *
     * @param Request $request The HTTP request
     *
     * @return Response The HTTP response
     */
    #[OA\Get(
        path: '/api/user/servers/{uuidShort}/databases/phpmyadmin/check',
        summary: 'Check phpMyAdmin installation',
        description: 'Check if phpMyAdmin module is installed and available.',
        tags: ['User - Server Databases'],
        parameters: [
            new OA\Parameter(
                name: 'uuidShort',
                in: 'path',
                description: 'Server short UUID',
                required: true,
                schema: new OA\Schema(type: 'string')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'phpMyAdmin installation status',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'installed', type: 'boolean', description: 'Whether phpMyAdmin is installed'),
                    ]
                )
            ),
        ]
    )]
    public function checkPhpMyAdminInstalled(Request $request, string $serverUuid): Response
    {
        // Get server info
        $server = Server::getServerByUuid($serverUuid);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }

        // Check database.read permission
        $permissionCheck = $this->checkPermission($request, $server, SubuserPermissions::DATABASE_READ);
        if ($permissionCheck !== null) {
            return $permissionCheck;
        }

        // Cheap status check only — do not reinstall / re-copy bridge files on every
        // databases page load (that was a major source of "phpMyAdmin is slow").
        $isInstalled = \App\Helpers\PhpMyAdmin::isInstalled();

        return ApiResponse::success([
            'installed' => $isInstalled,
        ]);
    }

    /**
     * Generate phpMyAdmin signon token for a database.
     *
     * @param Request $request The HTTP request
     * @param string $serverUuid The server UUID
     * @param int $databaseId The database ID
     *
     * @return Response The HTTP response
     */
    #[OA\Post(
        path: '/api/user/servers/{uuidShort}/databases/{databaseId}/phpmyadmin/token',
        summary: 'Generate phpMyAdmin signon token',
        description: 'Mint a single-use phpMyAdmin signon token (credentials stay server-side; URL carries only the opaque token).',
        tags: ['User - Server Databases'],
        parameters: [
            new OA\Parameter(
                name: 'uuidShort',
                in: 'path',
                description: 'Server short UUID',
                required: true,
                schema: new OA\Schema(type: 'string')
            ),
            new OA\Parameter(
                name: 'databaseId',
                in: 'path',
                description: 'Database ID',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Token generated successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'url', type: 'string', description: 'phpMyAdmin URL with single-use token query param only'),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Missing parameters'),
            new OA\Response(response: 401, description: 'Unauthorized - User not authenticated'),
            new OA\Response(response: 403, description: 'Forbidden - Access denied to server'),
            new OA\Response(response: 404, description: 'Not found - Server, database, or phpMyAdmin not found'),
        ]
    )]
    public function generatePhpMyAdminToken(Request $request, string $serverUuid, int $databaseId): Response
    {
        // Get server info
        $server = Server::getServerByUuid($serverUuid);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }

        // Check database.read permission
        $permissionCheck = $this->checkPermission($request, $server, SubuserPermissions::DATABASE_READ);
        if ($permissionCheck !== null) {
            return $permissionCheck;
        }

        // Check if phpMyAdmin is installed
        $pmaPath = dirname(__DIR__, 4) . '/public/pma';
        if (!is_dir($pmaPath) || !file_exists($pmaPath . '/index.php')) {
            return ApiResponse::error('phpMyAdmin is not installed', 'PHPMYADMIN_NOT_INSTALLED', 404);
        }

        // Get database info with details
        $database = ServerDatabase::getServerDatabaseWithDetails($databaseId);
        if (!$database) {
            return ApiResponse::error('Database not found', 'DATABASE_NOT_FOUND', 404);
        }

        // Verify database belongs to this server
        if ($database['server_id'] != $server['id']) {
            return ApiResponse::error('Database not found', 'DATABASE_NOT_FOUND', 404);
        }

        // Check if user has permission to view password
        $user = $request->attributes->get('user');
        $userId = $user['id'] ?? 0;
        $serverId = $server['id'] ?? 0;

        $canViewPassword = \App\Helpers\SubuserPermissionChecker::hasPermission($userId, $serverId, SubuserPermissions::DATABASE_VIEW_PASSWORD);
        if (!$canViewPassword) {
            return ApiResponse::error('Insufficient permissions to access database credentials', 'FORBIDDEN', 403);
        }

        // Get database host info
        $databaseHost = DatabaseInstance::getDatabaseById($database['database_host_id']);
        if (!$databaseHost) {
            return ApiResponse::error('Database host not found', 'DATABASE_HOST_NOT_FOUND', 404);
        }

        // Keep credentials out of the URL: mint a single-use token exchanged server-side by token.php.
        // Return a same-origin relative URL so a stale/placeholder APP_URL
        // (seeded demo APP_URL) can never redirect the browser off-panel.
        try {
            $token = \App\Helpers\DatabaseSignonToken::mint([
                'db' => $database['database'],
                'host' => FeatherNestInstances::isNestRow($database)
                    ? (string) $database['database_host']
                    : \App\Helpers\DatabaseSignonToken::backendHost($databaseHost),
                'port' => (int) ($database['database_port'] ?? $databaseHost['database_port'] ?? 3306),
                'user' => $database['username'],
                'pass' => $database['password'],
            ]);
        } catch (\Throwable $e) {
            return ApiResponse::error('Failed to prepare phpMyAdmin session', 'PHPMYADMIN_TOKEN_FAILED', 500);
        }

        $pmaUrl = '/pma/token.php?' . http_build_query([
            'token' => $token,
        ]);

        return ApiResponse::success([
            'url' => $pmaUrl,
        ]);
    }

    /**
     * Test connection to a database host.
     *
     * @param Request $request The HTTP request
     * @param string $serverUuid The server UUID
     * @param int $databaseHostId The database host ID to test
     *
     * @return Response The HTTP response
     */
    #[OA\Post(
        path: '/api/user/servers/{uuidShort}/databases/hosts/{databaseHostId}/test',
        summary: 'Test database host connection',
        description: 'Test the connection to a specific database host to verify connectivity and performance.',
        tags: ['User - Server Databases'],
        parameters: [
            new OA\Parameter(
                name: 'uuidShort',
                in: 'path',
                description: 'Server short UUID',
                required: true,
                schema: new OA\Schema(type: 'string')
            ),
            new OA\Parameter(
                name: 'databaseHostId',
                in: 'path',
                description: 'Database host ID to test',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Connection test completed',
                content: new OA\JsonContent(ref: '#/components/schemas/ConnectionTestResponse')
            ),
            new OA\Response(response: 400, description: 'Bad request - Missing or invalid parameters'),
            new OA\Response(response: 401, description: 'Unauthorized - User not authenticated'),
            new OA\Response(response: 404, description: 'Not found - Server or database host not found'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to test connection'),
        ]
    )]
    public function testDatabaseHostConnection(Request $request, string $serverUuid, int $databaseHostId): Response
    {
        // Get server info
        $server = Server::getServerByUuid($serverUuid);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }

        // Check database.read permission
        $permissionCheck = $this->checkPermission($request, $server, SubuserPermissions::DATABASE_READ);
        if ($permissionCheck !== null) {
            return $permissionCheck;
        }

        // Get database host info
        $databaseHost = DatabaseInstance::getDatabaseById($databaseHostId);
        if (!$databaseHost) {
            return ApiResponse::error('Database host not found', 'DATABASE_HOST_NOT_FOUND', 404);
        }

        // Test the connection
        $connectionTest = $this->testDatabaseConnection($databaseHost);

        // Get node information
        $node = Node::getNodeById($server['node_id']);
        if (!$node) {
            return ApiResponse::error('Node not found', 'NODE_NOT_FOUND', 404);
        }

        // Log activity
        $user = $request->attributes->get('user');
        $this->logActivity($server, $node, 'database_host_connection_tested', [
            'database_host_id' => $databaseHostId,
        ], $user);

        return ApiResponse::success([
            'database_host_id' => $databaseHostId,
            'healthy' => $connectionTest['success'],
            'message' => $connectionTest['message'],
            'response_time' => $connectionTest['response_time'] ?? null,
        ], 'Connection test completed', 200);
    }

    #[OA\Get(
        path: '/api/user/servers/{uuidShort}/databases/{databaseId}/export',
        summary: 'Export database as SQL dump',
        description: 'Generate a SQL dump of the database including CREATE TABLE statements and INSERT data. Requires database.view_password permission. Only supported for MySQL/MariaDB databases.',
        tags: ['User - Server Databases'],
        parameters: [
            new OA\Parameter(
                name: 'uuidShort',
                in: 'path',
                description: 'Server short UUID',
                required: true,
                schema: new OA\Schema(type: 'string')
            ),
            new OA\Parameter(
                name: 'databaseId',
                in: 'path',
                description: 'Database ID',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'SQL dump generated successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'sql', type: 'string', description: 'SQL dump content'),
                        new OA\Property(property: 'filename', type: 'string', description: 'Suggested filename'),
                        new OA\Property(property: 'table_count', type: 'integer', description: 'Number of tables exported'),
                        new OA\Property(property: 'exported_at', type: 'string', description: 'Export timestamp'),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Unsupported database type'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden - Requires database.view_password permission'),
            new OA\Response(response: 404, description: 'Server or database not found'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to generate dump'),
        ]
    )]
    public function exportDatabase(Request $request, string $serverUuid, int $databaseId): Response
    {
        $server = Server::getServerByUuid($serverUuid);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }

        $user = $request->attributes->get('user');
        $canViewPassword = \App\Helpers\SubuserPermissionChecker::hasPermission(
            $user['id'],
            $server['id'],
            SubuserPermissions::DATABASE_VIEW_PASSWORD
        );
        if (!$canViewPassword) {
            return ApiResponse::error('Insufficient permissions to export database', 'FORBIDDEN', 403);
        }

        $database = ServerDatabase::getServerDatabaseWithDetails($databaseId);
        if (!$database || $database['server_id'] != $server['id']) {
            return ApiResponse::error('Database not found', 'DATABASE_NOT_FOUND', 404);
        }

        if (!in_array($database['database_type'], ['mysql', 'mariadb'])) {
            return ApiResponse::error(
                'SQL dump export is only supported for MySQL/MariaDB databases',
                'UNSUPPORTED_DATABASE_TYPE',
                400
            );
        }

        try {
            $dump = \App\Services\Database\ServerDatabaseDumpService::exportToSql(
                $database,
                \App\Services\Database\ServerDatabaseDumpService::DEFAULT_MAX_ROWS_PER_TABLE
            );

            $node = Node::getNodeById($server['node_id']);
            if ($node) {
                $this->logActivity($server, $node, 'database_exported', [
                    'database_id' => $databaseId,
                    'database_name' => $database['database'],
                    'table_count' => $dump['table_count'],
                ], $user);
            }

            return ApiResponse::success([
                'sql' => $dump['sql'],
                'filename' => $dump['filename'],
                'table_count' => $dump['table_count'],
                'exported_at' => $dump['exported_at'],
            ], 'Database exported successfully', 200);
        } catch (\Exception $e) {
            App::getInstance(true)->getLogger()->error('Failed to export database: ' . $e->getMessage());

            return ApiResponse::error('Failed to export database: ' . $e->getMessage(), 'EXPORT_FAILED', 500);
        }
    }

    #[OA\Post(
        path: '/api/user/servers/{uuidShort}/databases/{databaseId}/import',
        summary: 'Import SQL dump into database',
        description: 'Execute a SQL dump against the database. Requires database.view_password permission. Statements are executed sequentially; execution stops on the first error by default.',
        tags: ['User - Server Databases'],
        parameters: [
            new OA\Parameter(
                name: 'uuidShort',
                in: 'path',
                description: 'Server short UUID',
                required: true,
                schema: new OA\Schema(type: 'string')
            ),
            new OA\Parameter(
                name: 'databaseId',
                in: 'path',
                description: 'Database ID',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'sql', type: 'string', description: 'SQL content to import'),
                    new OA\Property(property: 'ignore_errors', type: 'boolean', nullable: true, description: 'Continue on errors (default: false)', default: false),
                ]
            )
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'SQL import completed',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'executed_statements', type: 'integer', description: 'Number of statements executed'),
                        new OA\Property(property: 'errors', type: 'array', items: new OA\Items(type: 'string'), description: 'List of errors encountered'),
                        new OA\Property(property: 'success', type: 'boolean', description: 'Whether all statements succeeded'),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Missing SQL or unsupported database type'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden - Requires database.view_password permission'),
            new OA\Response(response: 404, description: 'Server or database not found'),
            new OA\Response(response: 500, description: 'Internal server error'),
        ]
    )]
    public function importDatabase(Request $request, string $serverUuid, int $databaseId): Response
    {
        $server = Server::getServerByUuid($serverUuid);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }

        $user = $request->attributes->get('user');
        $canViewPassword = \App\Helpers\SubuserPermissionChecker::hasPermission(
            $user['id'],
            $server['id'],
            SubuserPermissions::DATABASE_VIEW_PASSWORD
        );
        if (!$canViewPassword) {
            return ApiResponse::error('Insufficient permissions to import into database', 'FORBIDDEN', 403);
        }

        $database = ServerDatabase::getServerDatabaseWithDetails($databaseId);
        if (!$database || $database['server_id'] != $server['id']) {
            return ApiResponse::error('Database not found', 'DATABASE_NOT_FOUND', 404);
        }

        if (!in_array($database['database_type'], ['mysql', 'mariadb', 'postgresql'])) {
            return ApiResponse::error(
                'SQL import is not supported for database type: ' . $database['database_type'],
                'UNSUPPORTED_DATABASE_TYPE',
                400
            );
        }

        $body = RequestValidator::json($request, [
            'sql' => 'sometimes|nullable|string|max:104857600',
            'ignore_errors' => 'sometimes|nullable|boolean',
        ]);
        if ($body instanceof Response) {
            return $body;
        }
        if (empty($body['sql'])) {
            return ApiResponse::error('Missing SQL content', 'MISSING_SQL', 400);
        }

        $sql = $body['sql'];
        $ignoreErrors = (bool) ($body['ignore_errors'] ?? false);

        try {
            $result = \App\Services\Database\ServerDatabaseDumpService::importSql($database, $sql, $ignoreErrors);

            $node = Node::getNodeById($server['node_id']);
            if ($node) {
                $this->logActivity($server, $node, 'database_imported', [
                    'database_id' => $databaseId,
                    'database_name' => $database['database'],
                    'executed_statements' => $result['executed_statements'],
                    'errors' => count($result['errors']),
                ], $user);
            }

            return ApiResponse::success([
                'executed_statements' => $result['executed_statements'],
                'errors' => $result['errors'],
                'success' => $result['success'],
            ], 'SQL import completed', 200);
        } catch (\InvalidArgumentException $e) {
            $code = str_contains($e->getMessage(), '50 MB') ? 'SQL_TOO_LARGE' : 'IMPORT_FAILED';

            return ApiResponse::error($e->getMessage(), $code, 400);
        } catch (\Exception $e) {
            App::getInstance(true)->getLogger()->error('Failed to import database: ' . $e->getMessage());

            return ApiResponse::error('Failed to import database: ' . $e->getMessage(), 'IMPORT_FAILED', 500);
        }
    }

    #[OA\Post(
        path: '/api/user/servers/{uuidShort}/databases/{databaseId}/query',
        summary: 'Run a SQL query',
        description: 'Execute a SQL query against the database and return results. Requires database.view_password permission. SELECT queries return rows (max 500); DML queries return affected row count.',
        tags: ['User - Server Databases'],
        parameters: [
            new OA\Parameter(
                name: 'uuidShort',
                in: 'path',
                description: 'Server short UUID',
                required: true,
                schema: new OA\Schema(type: 'string')
            ),
            new OA\Parameter(
                name: 'databaseId',
                in: 'path',
                description: 'Database ID',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'query', type: 'string', description: 'SQL query to execute'),
                ]
            )
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'Query executed successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'type', type: 'string', enum: ['select', 'dml'], description: 'Query type'),
                        new OA\Property(property: 'columns', type: 'array', items: new OA\Items(type: 'string'), nullable: true, description: 'Column names (for SELECT)'),
                        new OA\Property(property: 'rows', type: 'array', items: new OA\Items(type: 'array'), nullable: true, description: 'Result rows as arrays (for SELECT)'),
                        new OA\Property(property: 'row_count', type: 'integer', nullable: true, description: 'Number of rows returned (for SELECT)'),
                        new OA\Property(property: 'affected_rows', type: 'integer', nullable: true, description: 'Number of rows affected (for DML)'),
                        new OA\Property(property: 'truncated', type: 'boolean', description: 'Whether the result was truncated to 500 rows'),
                        new OA\Property(property: 'execution_time_ms', type: 'number', description: 'Query execution time in milliseconds'),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Missing or empty query'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden - Requires database.view_password permission'),
            new OA\Response(response: 404, description: 'Server or database not found'),
            new OA\Response(response: 422, description: 'Query execution error'),
            new OA\Response(response: 500, description: 'Internal server error'),
        ]
    )]
    public function runQuery(Request $request, string $serverUuid, int $databaseId): Response
    {
        $server = Server::getServerByUuid($serverUuid);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }

        $user = $request->attributes->get('user');
        $canViewPassword = \App\Helpers\SubuserPermissionChecker::hasPermission(
            $user['id'],
            $server['id'],
            SubuserPermissions::DATABASE_VIEW_PASSWORD
        );
        if (!$canViewPassword) {
            return ApiResponse::error('Insufficient permissions to run queries', 'FORBIDDEN', 403);
        }

        $database = ServerDatabase::getServerDatabaseWithDetails($databaseId);
        if (!$database || $database['server_id'] != $server['id']) {
            return ApiResponse::error('Database not found', 'DATABASE_NOT_FOUND', 404);
        }

        if (!in_array($database['database_type'], ['mysql', 'mariadb', 'postgresql'])) {
            return ApiResponse::error(
                'Query execution is not supported for database type: ' . $database['database_type'],
                'UNSUPPORTED_DATABASE_TYPE',
                400
            );
        }

        $body = RequestValidator::json($request, [
            'query' => 'sometimes|nullable|string|max:1000000',
        ]);
        if ($body instanceof Response) {
            return $body;
        }
        $query = (string) ($body['query'] ?? '');
        if ($query === '') {
            return ApiResponse::error('Missing query', 'MISSING_QUERY', 400);
        }

        if ($this->isDangerousStatement($query)) {
            return ApiResponse::error(
                'Query contains a blocked statement (LOAD DATA INFILE / INTO OUTFILE / INTO DUMPFILE / LOAD_FILE)',
                'DANGEROUS_QUERY',
                400
            );
        }

        try {
            $dbPort = (int) $database['database_port'];

            if (in_array($database['database_type'], ['mysql', 'mariadb'])) {
                $options = [
                    \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                    \PDO::ATTR_TIMEOUT => 30,
                    \Pdo\Mysql::ATTR_MULTI_STATEMENTS => false,
                ];
                $dsn = "mysql:host={$database['database_host']};port={$dbPort};dbname={$database['database']};charset=utf8mb4";
            } else {
                $options = [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_TIMEOUT => 30];
                $dsn = "pgsql:host={$database['database_host']};port={$dbPort};dbname={$database['database']}";
            }

            $pdo = new \PDO($dsn, $database['username'], $database['password'], $options);

            $startTime = microtime(true);
            $stmt = $pdo->query($query);
            $executionMs = round((microtime(true) - $startTime) * 1000, 2);

            $node = Node::getNodeById($server['node_id']);
            if ($node) {
                $this->logActivity($server, $node, 'database_query_run', [
                    'database_id' => $databaseId,
                    'database_name' => $database['database'],
                    'query_preview' => mb_substr($query, 0, 200),
                ], $user);
            }

            $columnCount = $stmt->columnCount();
            if ($columnCount > 0) {
                $columns = [];
                for ($i = 0; $i < $columnCount; ++$i) {
                    $meta = $stmt->getColumnMeta($i);
                    $columns[] = $meta['name'] ?? "col{$i}";
                }

                $rows = [];
                $truncated = false;
                while (($row = $stmt->fetch(\PDO::FETCH_NUM)) !== false) {
                    if (count($rows) >= 500) {
                        $truncated = true;
                        break;
                    }
                    $rows[] = $row;
                }

                return ApiResponse::success([
                    'type' => 'select',
                    'columns' => $columns,
                    'rows' => $rows,
                    'row_count' => count($rows),
                    'truncated' => $truncated,
                    'execution_time_ms' => $executionMs,
                ], 'Query executed successfully', 200);
            }

            return ApiResponse::success([
                'type' => 'dml',
                'affected_rows' => $stmt->rowCount(),
                'truncated' => false,
                'execution_time_ms' => $executionMs,
            ], 'Query executed successfully', 200);
        } catch (\PDOException $e) {
            return ApiResponse::error('Query error: ' . $e->getMessage(), 'QUERY_ERROR', 422);
        } catch (\Exception $e) {
            App::getInstance(true)->getLogger()->error('Failed to run database query: ' . $e->getMessage());

            return ApiResponse::error('Failed to run query: ' . $e->getMessage(), 'QUERY_FAILED', 500);
        }
    }

    /**
     * Centralized check using ServerGateway with current request user.
     */
    private function userCanAccessServer(Request $request, array $server): bool
    {
        $currentUser = $request->attributes->get('user');
        if (!$currentUser || !isset($currentUser['uuid'])) {
            return false;
        }

        return ServerGateway::canUserAccessServer($currentUser['uuid'], $server['uuid']);
    }

    /**
     * Create database and user on the database host.
     *
     * @param array $databaseHost Database host information
     * @param string $databaseName Database name to create
     * @param string $username Username to create
     * @param string $password Password for the user
     *
     * @throws \Exception If creation fails
     */
    private function createDatabaseOnHost(array $databaseHost, string $databaseName, string $username, string $password): void
    {
        try {
            // Connect directly to the external database host (not the panel's database)
            $options = [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_TIMEOUT => 10, // 10 second timeout
            ];

            // Handle different database types
            switch ($databaseHost['database_type']) {
                case 'mysql':
                case 'mariadb':
                    $safeDbName = $this->quoteIdentifierMySQL($databaseName);
                    $safeUser = $this->quoteIdentifierMySQL($username);
                    $dsn = "mysql:host={$databaseHost['database_host']};port={$databaseHost['database_port']}";
                    $pdo = new \PDO($dsn, $databaseHost['database_username'], $databaseHost['database_password'], $options);

                    // Grant target with "_" and "%" escaped, so the grant covers only this database.
                    // Worked out first so a name that cannot be granted leaves nothing behind.
                    $grantTarget = RemoteDatabaseProvisioner::mysqlGrantTarget($pdo, $databaseName);

                    // Create the database
                    $pdo->exec("CREATE DATABASE IF NOT EXISTS {$safeDbName} CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

                    // Create the user
                    $pdo->exec("CREATE USER IF NOT EXISTS {$safeUser}@'%' IDENTIFIED BY " . $pdo->quote($password));

                    // Grant privileges to the user on the specific database
                    $pdo->exec("GRANT ALL PRIVILEGES ON {$grantTarget}.* TO {$safeUser}@'%'");

                    // Flush privileges
                    $pdo->exec('FLUSH PRIVILEGES');
                    break;

                case 'postgresql':
                    $safeDbName = $this->quoteIdentifier($databaseName);
                    $safeUser = $this->quoteIdentifier($username);
                    $dsn = "pgsql:host={$databaseHost['database_host']};port={$databaseHost['database_port']}";
                    $pdo = new \PDO($dsn, $databaseHost['database_username'], $databaseHost['database_password'], $options);

                    // Create the database
                    $pdo->exec("CREATE DATABASE {$safeDbName} WITH ENCODING 'UTF8' LC_COLLATE='en_US.UTF-8' LC_CTYPE='en_US.UTF-8'");

                    // Create the user
                    $pdo->exec("CREATE USER {$safeUser} WITH PASSWORD " . $pdo->quote($password));

                    // Grant privileges to the user on the specific database
                    $pdo->exec("GRANT ALL PRIVILEGES ON DATABASE {$safeDbName} TO {$safeUser}");
                    break;

                default:
                    throw new \Exception("Unsupported database type: {$databaseHost['database_type']}");
            }
        } catch (\PDOException | \InvalidArgumentException $e) {
            throw new \Exception("Failed to create database on host {$databaseHost['name']}: " . $e->getMessage());
        }
    }

    /**
     * Delete database and user from the database host.
     *
     * @param array $databaseHost Database host information
     * @param string $databaseName Database name to delete
     * @param string $username Username to delete
     *
     * @throws \Exception If deletion fails
     */
    private function deleteDatabaseFromHost(array $databaseHost, string $databaseName, string $username): void
    {
        try {
            // Connect directly to the external database host (not the panel's database)
            $options = [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_TIMEOUT => 10, // 10 second timeout
            ];

            // Handle different database types
            switch ($databaseHost['database_type']) {
                case 'mysql':
                case 'mariadb':
                    $safeDbName = $this->quoteIdentifierMySQL($databaseName);
                    $safeUser = $this->quoteIdentifierMySQL($username);
                    $dsn = "mysql:host={$databaseHost['database_host']};port={$databaseHost['database_port']}";
                    $pdo = new \PDO($dsn, $databaseHost['database_username'], $databaseHost['database_password'], $options);

                    // Revoke privileges from the user (current and older grant forms)
                    RemoteDatabaseProvisioner::revokeMySQLDatabaseGrants($pdo, $databaseName, $safeUser, "'%'");

                    // Drop the user
                    $pdo->exec("DROP USER IF EXISTS {$safeUser}@'%'");

                    // Drop the database
                    $pdo->exec("DROP DATABASE IF EXISTS {$safeDbName}");

                    // Flush privileges
                    $pdo->exec('FLUSH PRIVILEGES');
                    break;

                case 'postgresql':
                    $safeDbName = $this->quoteIdentifier($databaseName);
                    $safeUser = $this->quoteIdentifier($username);
                    $dsn = "pgsql:host={$databaseHost['database_host']};port={$databaseHost['database_port']}";
                    $pdo = new \PDO($dsn, $databaseHost['database_username'], $databaseHost['database_password'], $options);

                    // Revoke privileges from the user
                    $pdo->exec("REVOKE ALL PRIVILEGES ON DATABASE {$safeDbName} FROM {$safeUser}");

                    // Drop the user
                    $pdo->exec("DROP USER IF EXISTS {$safeUser}");

                    // Drop the database
                    $pdo->exec("DROP DATABASE IF EXISTS {$safeDbName}");
                    break;

                default:
                    throw new \Exception("Unsupported database type: {$databaseHost['database_type']}");
            }
        } catch (\PDOException $e) {
            throw new \Exception("Failed to delete database from host {$databaseHost['name']}: " . $e->getMessage());
        }
    }

    /**
     * Test database connection to an external host.
     *
     * @param array $databaseHost Database host information
     *
     * @return array Connection test result
     */
    /**
     * Create a dedicated instance on a FeatherNest node.
     *
     * @param array<string, mixed> $server
     * @param array<string, mixed> $databaseHost
     * @param array<string, mixed> $body
     */
    private function createFeatherNestInstance(Request $request, array $server, array $databaseHost, array $body): Response
    {
        $settings = FeatherNestHost::settings($databaseHost);
        $engine = isset($body['engine']) && is_string($body['engine']) ? $body['engine'] : ($settings['engines'][0] ?? '');
        if (!in_array($engine, FeatherNestHost::ENGINES, true)) {
            return ApiResponse::error('Engine must be one of ' . implode(', ', $settings['engines']), 'INVALID_ENGINE', 400);
        }

        try {
            $database = FeatherNestInstances::provision($server, $databaseHost, $engine, trim((string) $body['database_name']));
        } catch (\InvalidArgumentException $e) {
            return ApiResponse::error($e->getMessage(), 'INVALID_DATABASE_REQUEST', 400);
        } catch (FeatherNestException $e) {
            App::getInstance(true)->getLogger()->error('FeatherNest create failed: ' . $e->getMessage());

            return ApiResponse::error('Failed to create database: ' . $e->getMessage(), 'CREATION_FAILED', $e->httpStatus());
        } catch (\Throwable $e) {
            App::getInstance(true)->getLogger()->error('FeatherNest create failed: ' . $e->getMessage());

            return ApiResponse::error('Failed to create database: ' . $e->getMessage(), 'CREATION_FAILED', 500);
        }

        $user = $request->attributes->get('user');
        $node = Node::getNodeById($server['node_id']);
        if ($node) {
            $this->logActivity($server, $node, 'database_created', [
                'database_id' => (int) $database['id'],
                'database_name' => $database['database'],
                'username' => $database['username'],
                'database_host_name' => $databaseHost['name'],
                'engine' => $engine,
            ], $user);
        }

        global $eventManager;
        if (isset($eventManager)) {
            $eventManager->emit(
                ServerDatabaseEvent::onServerDatabaseCreated(),
                [
                    'user_uuid' => $user['uuid'],
                    'server_uuid' => $server['uuid'],
                    'database_id' => (int) $database['id'],
                ]
            );
        }

        return ApiResponse::success([
            'id' => (int) $database['id'],
            'database_name' => $database['database'],
            'username' => $database['username'],
            'password' => $database['password'],
            'feathernest' => FeatherNestInstances::view($database, $databaseHost, true),
            'message' => 'Database created successfully',
        ]);
    }

    /**
     * Drop the database from a shared host, or remove the instance from its FeatherNest node.
     *
     * @param array<string, mixed> $databaseHost
     * @param array<string, mixed> $database
     */
    private function removeFromHost(array $databaseHost, array $database): void
    {
        if (FeatherNestInstances::isNestRow($database)) {
            FeatherNestInstances::destroy($database, $databaseHost);

            return;
        }
        $this->deleteDatabaseFromHost($databaseHost, $database['database'], $database['username']);
    }

    /**
     * Set the hostname users connect to and, for FeatherNest instances, add the instance view.
     *
     * @param array<string, mixed> $database
     * @param array<string, mixed>|null $databaseHost
     */
    private function applyConnectionHost(array &$database, ?array $databaseHost, bool $live, bool $showPassword = false): void
    {
        if (!$databaseHost) {
            return;
        }
        if (!FeatherNestInstances::isNestRow($database)) {
            $database['database_host'] = DatabaseInstance::getDatabaseHostname($databaseHost);

            return;
        }
        $database['database_host'] = FeatherNestHost::connectionHost($database, $databaseHost);
        $liveData = null;
        if ($live) {
            try {
                $liveData = FeatherNestClient::forHost($databaseHost, 10)->getInstance((string) $database['nest_instance_id']);
            } catch (FeatherNestException $e) {
                $liveData = ['state' => 'unknown', 'state_reason' => $e->getMessage()];
            }
        }
        $database['feathernest'] = FeatherNestInstances::view($database, $databaseHost, $showPassword, $liveData);
    }

    private function testDatabaseConnection(array $databaseHost): array
    {
        $startTime = microtime(true);

        try {
            switch ($databaseHost['database_type']) {
                case FeatherNestHost::TYPE:
                    FeatherNestClient::forHost($databaseHost, 10)->system();

                    return [
                        'success' => true,
                        'message' => 'FeatherNest node is reachable',
                        'response_time' => round((microtime(true) - $startTime) * 1000, 2),
                    ];

                case 'mysql':
                case 'mariadb':
                    return $this->testPDOConnection(
                        "mysql:host={$databaseHost['database_host']};port={$databaseHost['database_port']}",
                        $databaseHost['database_username'],
                        $databaseHost['database_password'],
                        $startTime
                    );

                case 'postgresql':
                    return $this->testPDOConnection(
                        "pgsql:host={$databaseHost['database_host']};port={$databaseHost['database_port']}",
                        $databaseHost['database_username'],
                        $databaseHost['database_password'],
                        $startTime
                    );

                default:
                    return [
                        'success' => false,
                        'message' => "Unsupported database type: {$databaseHost['database_type']}",
                    ];
            }
        } catch (\Exception $e) {
            $endTime = microtime(true);
            $responseTime = round(($endTime - $startTime) * 1000, 2);

            return [
                'success' => false,
                'message' => 'Unexpected error: ' . $e->getMessage(),
                'response_time' => $responseTime,
            ];
        }
    }

    private function testPDOConnection(string $dsn, string $username, string $password, float $startTime): array
    {
        try {
            $options = [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_TIMEOUT => 10,
            ];

            $pdo = new \PDO($dsn, $username, $password, $options);
            $pdo->query('SELECT 1');

            $endTime = microtime(true);
            $responseTime = round(($endTime - $startTime) * 1000, 2);

            return [
                'success' => true,
                'message' => 'Successful',
                'response_time' => $responseTime,
            ];
        } catch (\PDOException $e) {
            $endTime = microtime(true);
            $responseTime = round(($endTime - $startTime) * 1000, 2);

            return [
                'success' => false,
                'message' => 'Connection failed: ' . $e->getMessage(),
                'response_time' => $responseTime,
            ];
        }
    }

    /**
     * Generate a random string.
     *
     * @param int $length Length of the string
     *
     * @return string Random string
     */
    private function generateRandomString(int $length): string
    {
        $characters = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
        $randomString = '';
        $max = strlen($characters) - 1;

        for ($i = 0; $i < $length; ++$i) {
            // Database usernames and passwords must come from a CSPRNG;
            // mt_rand()'s output stream is predictable once enough values from
            // the same request lifetime have been observed.
            $randomString .= $characters[random_int(0, $max)];
        }

        return $randomString;
    }

    /**
     * Safely quote a PostgreSQL identifier by escaping double quotes.
     *
     * @param string $identifier The identifier to quote
     *
     * @return string The safely quoted identifier
     */
    private function quoteIdentifier(string $identifier): string
    {
        return '"' . str_replace('"', '""', $identifier) . '"';
    }

    /**
     * Safely quote a MySQL/MariaDB identifier by escaping backticks.
     *
     * @param string $identifier The identifier to quote
     *
     * @return string The safely quoted identifier
     */
    private function quoteIdentifierMySQL(string $identifier): string
    {
        return '`' . str_replace('`', '``', $identifier) . '`';
    }

    /**
     * Returns true if the SQL statement uses dangerous filesystem-access
     * capabilities (LOAD DATA INFILE, INTO OUTFILE, INTO DUMPFILE, LOAD_FILE).
     * These are blocked as defence-in-depth even though the per-server
     * database user should not hold the MySQL FILE privilege.
     */
    private function isDangerousStatement(string $sql): bool
    {
        $normalised = strtoupper(preg_replace('/\s+/', ' ', trim($sql)));
        $patterns = [
            'LOAD DATA ',
            'LOAD_FILE(',
            'INTO OUTFILE',
            'INTO DUMPFILE',
        ];
        foreach ($patterns as $pattern) {
            if (str_contains($normalised, $pattern)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Split a SQL file into individual statements, handling strings and comments.
     *
     * @param string $sql The SQL content to split
     *
     * @return array Array of individual SQL statements
     */
    private function splitSqlStatements(string $sql): array
    {
        $statements = [];
        $current = '';
        $inSingleQuote = false;
        $inDoubleQuote = false;
        $inLineComment = false;
        $inBlockComment = false;
        $len = strlen($sql);

        for ($i = 0; $i < $len; ++$i) {
            $char = $sql[$i];
            $next = $i + 1 < $len ? $sql[$i + 1] : '';

            if ($inLineComment) {
                if ($char === "\n") {
                    $inLineComment = false;
                }
                continue;
            }

            if ($inBlockComment) {
                if ($char === '*' && $next === '/') {
                    $inBlockComment = false;
                    ++$i;
                }
                continue;
            }

            if (!$inSingleQuote && !$inDoubleQuote) {
                if ($char === '-' && $next === '-') {
                    $inLineComment = true;
                    ++$i;
                    continue;
                }
                if ($char === '#') {
                    $inLineComment = true;
                    continue;
                }
                if ($char === '/' && $next === '*') {
                    $inBlockComment = true;
                    ++$i;
                    continue;
                }
            }

            if ($char === "'" && !$inDoubleQuote) {
                if ($inSingleQuote && $next === "'") {
                    $current .= $char;
                    ++$i;
                    continue;
                }
                $inSingleQuote = !$inSingleQuote;
            } elseif ($char === '"' && !$inSingleQuote) {
                if ($inDoubleQuote && $next === '"') {
                    $current .= $char;
                    ++$i;
                    continue;
                }
                $inDoubleQuote = !$inDoubleQuote;
            }

            if ($char === ';' && !$inSingleQuote && !$inDoubleQuote) {
                $stmt = trim($current);
                if ($stmt !== '') {
                    $statements[] = $stmt;
                }
                $current = '';
            } else {
                $current .= $char;
            }
        }

        $last = trim($current);
        if ($last !== '') {
            $statements[] = $last;
        }

        return $statements;
    }

    /**
     * Helper method to log server activity.
     */
    private function logActivity(array $server, array $node, string $event, array $metadata, array $user): void
    {
        ServerActivity::createActivity([
            'server_id' => $server['id'],
            'node_id' => $server['node_id'],
            'user_id' => $user['id'],
            'ip' => $user['last_ip'],
            'event' => $event,
            'metadata' => json_encode($metadata),
        ]);
    }
}
