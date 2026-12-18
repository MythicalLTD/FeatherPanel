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

namespace App\Controllers\Admin;

use App\Chat\Node;
use App\Chat\Activity;
use App\Chat\ServerDatabase;
use App\Helpers\ApiResponse;
use OpenApi\Attributes as OA;
use App\Chat\DatabaseInstance;
use App\Helpers\ClickHouseHttp;
use App\CloudFlare\CloudFlareRealIP;
use App\Services\NodeVisibilityService;
use App\Plugins\Events\Events\DatabasesEvent;
use App\Services\FeatherNest\FeatherNestHost;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use App\Services\FeatherNest\FeatherNestClient;
use App\Services\FeatherNest\FeatherNestException;

#[OA\Schema(
    schema: 'Database',
    type: 'object',
    properties: [
        new OA\Property(property: 'id', type: 'integer', description: 'Database ID'),
        new OA\Property(property: 'name', type: 'string', description: 'Database name'),
        new OA\Property(property: 'node_id', type: 'integer', nullable: true, description: 'Node ID (optional)'),
        new OA\Property(property: 'database_type', type: 'string', description: 'Database type', enum: ['mysql', 'postgresql', 'mariadb', 'mongodb', 'redis', 'clickhouse', 'feathernest']),
        new OA\Property(property: 'database_port', type: 'integer', description: 'Database port', minimum: 1, maximum: 65535),
        new OA\Property(property: 'database_username', type: 'string', description: 'Database username'),
        new OA\Property(property: 'database_host', type: 'string', description: 'Database host'),
        new OA\Property(
            property: 'database_subdomain',
            type: 'string',
            nullable: true,
            description: 'Optional custom hostname shown to users for database access (e.g. db1.node.domain.de)'
        ),
        new OA\Property(property: 'created_at', type: 'string', format: 'date-time', description: 'Creation timestamp'),
        new OA\Property(property: 'updated_at', type: 'string', format: 'date-time', description: 'Last update timestamp'),
    ]
)]
#[OA\Schema(
    schema: 'DatabaseCreate',
    type: 'object',
    required: ['name', 'database_type', 'database_port', 'database_username', 'database_password', 'database_host'],
    properties: [
        new OA\Property(property: 'name', type: 'string', description: 'Database name', minLength: 1, maxLength: 255),
        new OA\Property(property: 'node_id', type: 'integer', nullable: true, description: 'Node ID (optional)', minimum: 1),
        new OA\Property(property: 'database_type', type: 'string', description: 'Database type', enum: ['mysql', 'postgresql', 'mariadb', 'mongodb', 'redis', 'clickhouse', 'feathernest']),
        new OA\Property(property: 'database_port', type: 'integer', description: 'Database port', minimum: 1, maximum: 65535),
        new OA\Property(property: 'database_username', type: 'string', description: 'Database username', minLength: 1, maxLength: 255),
        new OA\Property(property: 'database_password', type: 'string', description: 'Database password', minLength: 1, maxLength: 255),
        new OA\Property(property: 'database_host', type: 'string', description: 'Database host', minLength: 1, maxLength: 255),
        new OA\Property(
            property: 'database_subdomain',
            type: 'string',
            nullable: true,
            description: 'Optional custom hostname shown to users for database access',
            minLength: 1,
            maxLength: 255
        ),
        new OA\Property(property: 'id', type: 'integer', nullable: true, description: 'Optional database ID (useful for migrations from other platforms)'),
    ]
)]
#[OA\Schema(
    schema: 'DatabaseUpdate',
    type: 'object',
    properties: [
        new OA\Property(property: 'name', type: 'string', description: 'Database name', minLength: 1, maxLength: 255),
        new OA\Property(property: 'node_id', type: 'integer', description: 'Node ID', minimum: 1),
        new OA\Property(property: 'database_type', type: 'string', description: 'Database type', enum: ['mysql', 'postgresql', 'mariadb', 'mongodb', 'redis', 'clickhouse', 'feathernest']),
        new OA\Property(property: 'database_port', type: 'integer', description: 'Database port', minimum: 1, maximum: 65535),
        new OA\Property(property: 'database_username', type: 'string', description: 'Database username', minLength: 1, maxLength: 255),
        new OA\Property(property: 'database_password', type: 'string', description: 'Database password', minLength: 1, maxLength: 255),
        new OA\Property(property: 'database_host', type: 'string', description: 'Database host', minLength: 1, maxLength: 255),
        new OA\Property(
            property: 'database_subdomain',
            type: 'string',
            nullable: true,
            description: 'Optional custom hostname shown to users for database access',
            minLength: 1,
            maxLength: 255
        ),
    ]
)]
#[OA\Schema(
    schema: 'ConnectionTest',
    type: 'object',
    required: ['database_type', 'database_port', 'database_username', 'database_password', 'database_host'],
    properties: [
        new OA\Property(property: 'database_type', type: 'string', description: 'Database type', enum: ['mysql', 'postgresql', 'mariadb', 'mongodb', 'redis', 'clickhouse', 'feathernest']),
        new OA\Property(property: 'database_port', type: 'integer', description: 'Database port', minimum: 1, maximum: 65535),
        new OA\Property(property: 'database_username', type: 'string', description: 'Database username'),
        new OA\Property(property: 'database_password', type: 'string', description: 'Database password'),
        new OA\Property(property: 'database_host', type: 'string', description: 'Database host'),
    ]
)]
class DatabasesController
{
    #[OA\Get(
        path: '/api/admin/databases',
        summary: 'Get all databases',
        description: 'Retrieve a paginated list of all database instances with optional filtering by node and search query.',
        tags: ['Admin - Databases'],
        parameters: [
            new OA\Parameter(
                name: 'page',
                in: 'query',
                description: 'Page number for pagination',
                required: false,
                schema: new OA\Schema(type: 'integer', minimum: 1, default: 1)
            ),
            new OA\Parameter(
                name: 'limit',
                in: 'query',
                description: 'Number of records per page',
                required: false,
                schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 10)
            ),
            new OA\Parameter(
                name: 'search',
                in: 'query',
                description: 'Search term to filter databases by name',
                required: false,
                schema: new OA\Schema(type: 'string')
            ),
            new OA\Parameter(
                name: 'node_id',
                in: 'query',
                description: 'Filter databases by node ID',
                required: false,
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Databases retrieved successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'databases', type: 'array', items: new OA\Items(ref: '#/components/schemas/Database')),
                        new OA\Property(property: 'pagination', type: 'object', properties: [
                            new OA\Property(property: 'current_page', type: 'integer'),
                            new OA\Property(property: 'per_page', type: 'integer'),
                            new OA\Property(property: 'total_records', type: 'integer'),
                            new OA\Property(property: 'total_pages', type: 'integer'),
                            new OA\Property(property: 'has_next', type: 'boolean'),
                            new OA\Property(property: 'has_prev', type: 'boolean'),
                            new OA\Property(property: 'from', type: 'integer'),
                            new OA\Property(property: 'to', type: 'integer'),
                        ]),
                        new OA\Property(property: 'search', type: 'object', properties: [
                            new OA\Property(property: 'query', type: 'string'),
                            new OA\Property(property: 'has_results', type: 'boolean'),
                        ]),
                    ]
                )
            ),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden - Insufficient permissions'),
        ]
    )]
    /**
     * GET /api/admin/databases - lists registered database hosts.
     */
    public function index(Request $request): Response
    {
        $query = $request->query->all();
        $page = max(1, (int) (is_scalar($query['page'] ?? null) ? $query['page'] : 1));
        $limit = max(1, min(100, (int) (is_scalar($query['limit'] ?? null) ? $query['limit'] : 10)));
        $search = is_scalar($query['search'] ?? null) ? (string) $query['search'] : '';
        $nodeId = is_scalar($query['node_id'] ?? null) ? $query['node_id'] : null;

        $user = $request->attributes->get('user');
        if ($nodeId && !NodeVisibilityService::canViewNode($user, 'wings', (int) $nodeId)) {
            return ApiResponse::error('Node not found', 'NODE_NOT_FOUND', 404);
        }
        $allowedNodeIds = NodeVisibilityService::getEffectiveAllowedNodeIds($user, 'wings');
        $allowedWebNodeIds = NodeVisibilityService::getEffectiveAllowedNodeIds($user, 'web');

        $databases = DatabaseInstance::searchDatabases(
            (int) $page,
            (int) $limit,
            $search,
            [
                'id',
                'name',
                'node_id',
                'database_type',
                'database_port',
                'database_username',
                'database_host',
                'database_subdomain',
                'created_at',
                'updated_at',
            ],
            'name',
            'ASC',
            $nodeId ? (int) $nodeId : null,
            $allowedNodeIds,
            $allowedWebNodeIds
        );

        // Get total count for pagination
        $total = DatabaseInstance::getDatabasesCount($search, $nodeId ? (int) $nodeId : null, $allowedNodeIds, $allowedWebNodeIds);

        // Calculate pagination metadata
        $totalPages = ceil($total / $limit);
        $from = ($page - 1) * $limit + 1;
        $to = min($from + $limit - 1, $total);

        return ApiResponse::success([
            'databases' => $databases,
            'pagination' => [
                'current_page' => (int) $page,
                'per_page' => (int) $limit,
                'total_records' => (int) $total,
                'total_pages' => $totalPages,
                'has_next' => $page < $totalPages,
                'has_prev' => $page > 1,
                'from' => $from,
                'to' => $to,
            ],
            'search' => [
                'query' => $search,
                'has_results' => count($databases) > 0,
            ],
        ], 'Databases fetched successfully', 200);
    }

    #[OA\Get(
        path: '/api/admin/databases/{id}',
        summary: 'Get database by ID',
        description: 'Retrieve a specific database instance by its ID with associated node information. Password is excluded from response.',
        tags: ['Admin - Databases'],
        parameters: [
            new OA\Parameter(
                name: 'id',
                in: 'path',
                description: 'Database ID',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Database retrieved successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'database', ref: '#/components/schemas/Database'),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Invalid ID format'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden - Insufficient permissions'),
            new OA\Response(response: 404, description: 'Database not found'),
        ]
    )]
    /**
     * GET /api/admin/databases/{id} - returns one database host.
     */
    public function show(Request $request, int $id): Response
    {
        $database = DatabaseInstance::getDatabaseWithNode($id);
        if (!$database || !$this->canReadHost($request, $database)) {
            return ApiResponse::error('Database not found', 'DATABASE_NOT_FOUND', 404);
        }

        // Remove sensitive information
        unset($database['database_password']);

        return ApiResponse::success(['database' => $database], 'Database fetched successfully', 200);
    }

    #[OA\Put(
        path: '/api/admin/databases',
        summary: 'Create new database',
        description: 'Create a new database instance. Health checks are skipped by default. Use /api/admin/databases/test-connection endpoint to test the connection before creating if needed. Node ID is optional for migration purposes.',
        tags: ['Admin - Databases'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/DatabaseCreate')
        ),
        responses: [
            new OA\Response(
                response: 201,
                description: 'Database created successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'database_id', type: 'integer', description: 'ID of the created database'),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Invalid data'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden - Insufficient permissions'),
            new OA\Response(response: 404, description: 'Node not found (only if node_id is provided)'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to create database'),
        ]
    )]
    /**
     * POST /api/admin/databases - registers a new remote database host.
     */
    public function create(Request $request): Response
    {
        $data = json_decode($request->getContent(), true);

        // Required fields for database creation
        $requiredFields = [
            'name',
            'database_type',
            'database_port',
            'database_username',
            'database_password',
            'database_host',
        ];

        $missingFields = [];
        foreach ($requiredFields as $field) {
            if (!isset($data[$field]) || !is_scalar($data[$field]) || trim((string) $data[$field]) === '') {
                $missingFields[] = $field;
            }
        }

        if (!empty($missingFields)) {
            return ApiResponse::error('Missing required fields: ' . implode(', ', $missingFields), 'MISSING_REQUIRED_FIELDS');
        }

        // Validate data types and format
        foreach ($requiredFields as $field) {
            if (!is_string($data[$field]) && $field !== 'database_port') {
                return ApiResponse::error(ucfirst(str_replace('_', ' ', $field)) . ' must be a string', 'INVALID_DATA_TYPE');
            }
            if ($field !== 'database_port') {
                $data[$field] = trim($data[$field]);
            }
        }

        // Validate data length
        $lengthRules = [
            'name' => [1, 255],
            'database_username' => [1, 255],
            'database_password' => [1, 255],
            'database_host' => [1, 255],
        ];

        foreach ($lengthRules as $field => [$min, $max]) {
            $len = strlen($data[$field]);
            if ($len < $min) {
                return ApiResponse::error(ucfirst(str_replace('_', ' ', $field)) . " must be at least $min characters long", 'INVALID_DATA_LENGTH');
            }
            if ($len > $max) {
                return ApiResponse::error(ucfirst(str_replace('_', ' ', $field)) . " must be less than $max characters long", 'INVALID_DATA_LENGTH');
            }
        }

        if (array_key_exists('database_subdomain', $data)) {
            $data['database_subdomain'] = $data['database_subdomain'] === null ? null : trim((string) $data['database_subdomain']);
            if ($data['database_subdomain'] === '') {
                $data['database_subdomain'] = null;
            }
            if (!DatabaseInstance::isValidSubdomain($data['database_subdomain'])) {
                return ApiResponse::error('database_subdomain must be a valid DNS hostname', 'INVALID_DATABASE_SUBDOMAIN', 400);
            }
        }

        // Validate node_id if provided (optional for migration purposes)
        if (isset($data['node_id']) && $data['node_id'] !== null && $data['node_id'] !== '') {
            // Handle string '0' or empty string as not provided
            if ($data['node_id'] === '0' || $data['node_id'] === 0) {
                unset($data['node_id']);
            } elseif (!is_numeric($data['node_id']) || (int) $data['node_id'] <= 0) {
                return ApiResponse::error('Node ID must be a positive number', 'INVALID_NODE_ID');
            }
        } else {
            // Remove node_id from data if not provided
            unset($data['node_id']);
        }

        // Optional web_node_id (NULL = global / all web nodes)
        if (array_key_exists('web_node_id', $data)) {
            if ($data['web_node_id'] === null || $data['web_node_id'] === '' || $data['web_node_id'] === '0' || $data['web_node_id'] === 0) {
                $data['web_node_id'] = null;
            } elseif (!is_numeric($data['web_node_id']) || (int) $data['web_node_id'] <= 0) {
                return ApiResponse::error('Web node ID must be a positive number', 'INVALID_WEB_NODE_ID');
            } elseif (!\App\Chat\WebNode::getWebNodeById((int) $data['web_node_id'])) {
                return ApiResponse::error('Web node not found', 'WEB_NODE_NOT_FOUND', 404);
            } else {
                $data['web_node_id'] = (int) $data['web_node_id'];
            }
        }

        // Set default port if not provided or is 0
        if (!isset($data['database_port']) || (int) $data['database_port'] === 0) {
            $data['database_port'] = $this->getDefaultPort($data['database_type']);
        }

        // Validate database_port
        if (!is_numeric($data['database_port']) || (int) $data['database_port'] < 1 || (int) $data['database_port'] > 65535) {
            return ApiResponse::error('Database port must be between 1 and 65535', 'INVALID_DATABASE_PORT');
        }

        // Validate database_type
        $allowedTypes = ['mysql', 'postgresql', 'mariadb', 'mongodb', 'redis', 'clickhouse', FeatherNestHost::TYPE];
        if (!in_array($data['database_type'], $allowedTypes)) {
            return ApiResponse::error('Invalid database type. Allowed types: ' . implode(', ', $allowedTypes), 'INVALID_DATABASE_TYPE');
        }

        if ($data['database_type'] === FeatherNestHost::TYPE) {
            $settingsError = FeatherNestHost::validateSettings($data['feathernest_settings'] ?? null);
            if ($settingsError !== null) {
                return ApiResponse::error($settingsError, 'INVALID_FEATHERNEST_SETTINGS', 400);
            }
            $data['feathernest_settings'] = FeatherNestHost::normalizeSettings(is_array($data['feathernest_settings'] ?? null) ? $data['feathernest_settings'] : []);
        } else {
            unset($data['feathernest_settings']);
        }

        // Check if node exists (only if node_id is provided)
        if (isset($data['node_id']) && $data['node_id'] !== null) {
            if (!Node::getNodeById($data['node_id'])) {
                return ApiResponse::error('Node not found', 'NODE_NOT_FOUND', 404);
            }
        }

        if (!$this->canWriteHost($request, ['node_id' => $data['node_id'] ?? null, 'web_node_id' => $data['web_node_id'] ?? null])) {
            return ApiResponse::error('You cannot manage database hosts outside your own node visibility scope', 'NODE_VISIBILITY_SCOPE_EXCEEDED', 403);
        }

        // Health check is always skipped by default
        // Users can test the connection manually via /api/admin/databases/test-connection endpoint

        // Handle optional ID for migrations
        if (isset($data['id'])) {
            if (!is_int($data['id']) && !ctype_digit((string) $data['id'])) {
                return ApiResponse::error('ID must be an integer', 'INVALID_DATA_TYPE');
            }
            $data['id'] = (int) $data['id'];
            if ($data['id'] < 1) {
                return ApiResponse::error('ID must be a positive integer', 'INVALID_DATA_LENGTH');
            }
            // Check if database with this ID already exists
            if (DatabaseInstance::getDatabaseById($data['id'])) {
                return ApiResponse::error('Database with this ID already exists', 'DUPLICATE_ID', 400);
            }
        }

        $databaseId = DatabaseInstance::createDatabase($data);
        if (!$databaseId) {
            return ApiResponse::error('Failed to create database', 'FAILED_TO_CREATE_DATABASE', 500);
        }

        Activity::createActivity([
            'user_uuid' => $request->attributes->get('user')['uuid'],
            'name' => 'create_database',
            'context' => 'Created a new database ' . $data['name'],
            'ip_address' => CloudFlareRealIP::getRealIP(),
        ]);

        // Emit event
        global $eventManager;
        if (isset($eventManager) && $eventManager !== null) {
            $eventManager->emit(
                DatabasesEvent::onDatabaseCreated(),
                [
                    'database_id' => $databaseId,
                    'database_data' => $data,
                    'created_by' => $request->attributes->get('user'),
                ]
            );
        }

        return ApiResponse::success(['database_id' => $databaseId], 'Database created successfully', 201);
    }

    #[OA\Patch(
        path: '/api/admin/databases/{id}',
        summary: 'Update database',
        description: 'Update an existing database instance. Only provided fields will be updated.',
        tags: ['Admin - Databases'],
        parameters: [
            new OA\Parameter(
                name: 'id',
                in: 'path',
                description: 'Database ID',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/DatabaseUpdate')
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
            new OA\Response(response: 400, description: 'Bad request - Invalid data'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden - Insufficient permissions'),
            new OA\Response(response: 404, description: 'Database or node not found'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to update database'),
        ]
    )]
    /**
     * PUT /api/admin/databases/{id} - updates an existing database host configuration.
     */
    public function update(Request $request, int $id): Response
    {
        $database = DatabaseInstance::getDatabaseById($id);
        if (!$database || !$this->canReadHost($request, $database)) {
            return ApiResponse::error('Database not found', 'DATABASE_NOT_FOUND', 404);
        }
        if (!$this->canWriteHost($request, $database)) {
            return ApiResponse::error('You cannot manage database hosts outside your own node visibility scope', 'NODE_VISIBILITY_SCOPE_EXCEEDED', 403);
        }

        $data = json_decode($request->getContent(), true);
        if (empty($data)) {
            return ApiResponse::error('No data provided', 'NO_DATA_PROVIDED', 400);
        }

        // Prevent updating primary key
        if (isset($data['id'])) {
            unset($data['id']);
        }

        // Omit password when empty so PATCH can update other fields without rotating credentials
        if (array_key_exists('database_password', $data)) {
            if ($data['database_password'] === null || trim((string) $data['database_password']) === '') {
                unset($data['database_password']);
            }
        }

        if (empty($data)) {
            return ApiResponse::error('No data provided', 'NO_DATA_PROVIDED', 400);
        }

        // Validation rules (only for fields being updated)
        $lengthRules = [
            'name' => [1, 255],
            'database_username' => [1, 255],
            'database_password' => [1, 255],
            'database_host' => [1, 255],
        ];

        foreach ($data as $field => $value) {
            if (isset($lengthRules[$field])) {
                if (!is_string($value)) {
                    return ApiResponse::error(ucfirst(str_replace('_', ' ', $field)) . ' must be a string', 'INVALID_DATA_TYPE');
                }
                $len = strlen($value);
                [$min, $max] = $lengthRules[$field];
                if ($len < $min) {
                    return ApiResponse::error(ucfirst(str_replace('_', ' ', $field)) . " must be at least $min characters long", 'INVALID_DATA_LENGTH');
                }
                if ($len > $max) {
                    return ApiResponse::error(ucfirst(str_replace('_', ' ', $field)) . " must be less than $max characters long", 'INVALID_DATA_LENGTH');
                }
            }
        }

        if (array_key_exists('database_subdomain', $data)) {
            $data['database_subdomain'] = $data['database_subdomain'] === null ? null : trim((string) $data['database_subdomain']);
            if ($data['database_subdomain'] === '') {
                $data['database_subdomain'] = null;
            }
            if (!DatabaseInstance::isValidSubdomain($data['database_subdomain'])) {
                return ApiResponse::error('database_subdomain must be a valid DNS hostname', 'INVALID_DATABASE_SUBDOMAIN', 400);
            }
        }

        // Validate node_id if updating (null = all nodes / global database host)
        if (array_key_exists('node_id', $data)) {
            if ($data['node_id'] === null || $data['node_id'] === '') {
                $data['node_id'] = null;
            } elseif (!is_numeric($data['node_id']) || (int) $data['node_id'] <= 0) {
                return ApiResponse::error('Node ID must be a positive number or null', 'INVALID_NODE_ID');
            } elseif (!Node::getNodeById((int) $data['node_id'])) {
                return ApiResponse::error('Node not found', 'NODE_NOT_FOUND', 404);
            }
        }

        // Optional web_node_id (NULL = global / all web nodes)
        if (array_key_exists('web_node_id', $data)) {
            if ($data['web_node_id'] === null || $data['web_node_id'] === '' || $data['web_node_id'] === '0' || $data['web_node_id'] === 0) {
                $data['web_node_id'] = null;
            } elseif (!is_numeric($data['web_node_id']) || (int) $data['web_node_id'] <= 0) {
                return ApiResponse::error('Web node ID must be a positive number or null', 'INVALID_WEB_NODE_ID');
            } elseif (!\App\Chat\WebNode::getWebNodeById((int) $data['web_node_id'])) {
                return ApiResponse::error('Web node not found', 'WEB_NODE_NOT_FOUND', 404);
            } else {
                $data['web_node_id'] = (int) $data['web_node_id'];
            }
        }

        $resulting = [
            'node_id' => array_key_exists('node_id', $data) ? $data['node_id'] : ($database['node_id'] ?? null),
            'web_node_id' => array_key_exists('web_node_id', $data) ? $data['web_node_id'] : ($database['web_node_id'] ?? null),
        ];
        if (!$this->canWriteHost($request, $resulting)) {
            return ApiResponse::error('You cannot manage database hosts outside your own node visibility scope', 'NODE_VISIBILITY_SCOPE_EXCEEDED', 403);
        }

        // Validate database_port if updating
        if (isset($data['database_port'])) {
            if (!is_numeric($data['database_port']) || (int) $data['database_port'] < 1 || (int) $data['database_port'] > 65535) {
                return ApiResponse::error('Database port must be between 1 and 65535', 'INVALID_DATABASE_PORT');
            }
        }

        // Validate database_type if updating
        if (isset($data['database_type'])) {
            $allowedTypes = ['mysql', 'postgresql', 'mariadb', 'mongodb', 'redis', 'clickhouse', FeatherNestHost::TYPE];
            if (!in_array($data['database_type'], $allowedTypes)) {
                return ApiResponse::error('Invalid database type. Allowed types: ' . implode(', ', $allowedTypes), 'INVALID_DATABASE_TYPE');
            }
        }

        $wasNest = FeatherNestHost::isFeatherNest($database);
        $isNest = isset($data['database_type']) ? $data['database_type'] === FeatherNestHost::TYPE : $wasNest;
        if ($wasNest !== $isNest && ServerDatabase::count(['database_host_id' => $id]) > 0) {
            return ApiResponse::error('Cannot switch a database host to or from a FeatherNest node while servers have databases on it', 'DATABASE_HAS_SERVERS', 400);
        }
        if ($isNest) {
            if (array_key_exists('feathernest_settings', $data)) {
                $settingsError = FeatherNestHost::validateSettings($data['feathernest_settings']);
                if ($settingsError !== null) {
                    return ApiResponse::error($settingsError, 'INVALID_FEATHERNEST_SETTINGS', 400);
                }
                // Merge onto the stored settings so partial updates keep the rest.
                $data['feathernest_settings'] = FeatherNestHost::normalizeSettings(array_replace(
                    FeatherNestHost::settings($database),
                    is_array($data['feathernest_settings']) ? $data['feathernest_settings'] : []
                ));
            }
        } else {
            unset($data['feathernest_settings']);
        }

        $updated = DatabaseInstance::updateDatabase($id, $data);
        if (!$updated) {
            return ApiResponse::error('Failed to update database', 'FAILED_TO_UPDATE_DATABASE', 500);
        }

        Activity::createActivity([
            'user_uuid' => $request->attributes->get('user')['uuid'],
            'name' => 'update_database',
            'context' => 'Updated database ' . $database['name'],
            'ip_address' => CloudFlareRealIP::getRealIP(),
        ]);

        // Emit event
        global $eventManager;
        if (isset($eventManager) && $eventManager !== null) {
            $eventManager->emit(
                DatabasesEvent::onDatabaseUpdated(),
                [
                    'database' => $database,
                    'updated_data' => $data,
                    'updated_by' => $request->attributes->get('user'),
                ]
            );
        }

        return ApiResponse::success([], 'Database updated successfully', 200);
    }

    #[OA\Delete(
        path: '/api/admin/databases/{id}',
        summary: 'Delete database',
        description: 'Permanently delete a database instance. This action cannot be undone.',
        tags: ['Admin - Databases'],
        parameters: [
            new OA\Parameter(
                name: 'id',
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
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden - Insufficient permissions'),
            new OA\Response(response: 404, description: 'Database not found'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to delete database'),
        ]
    )]
    /**
     * DELETE /api/admin/databases/{id} - removes a database host.
     */
    public function delete(Request $request, int $id): Response
    {
        $database = DatabaseInstance::getDatabaseById($id);
        if (!$database || !$this->canReadHost($request, $database)) {
            return ApiResponse::error('Database not found', 'DATABASE_NOT_FOUND', 404);
        }
        if (!$this->canWriteHost($request, $database)) {
            return ApiResponse::error('You cannot manage database hosts outside your own node visibility scope', 'NODE_VISIBILITY_SCOPE_EXCEEDED', 403);
        }

        // Ensure there are no server databases using this database host before deleting
        if (ServerDatabase::count(['database_host_id' => $id]) > 0) {
            return ApiResponse::error('Cannot delete database: there are servers assigned to this database. Please remove or reassign all servers before deleting the database.', 'DATABASE_HAS_SERVERS', 400);
        }
        $deleted = DatabaseInstance::hardDeleteDatabase($id);
        if (!$deleted) {
            return ApiResponse::error('Failed to delete database', 'FAILED_TO_DELETE_DATABASE', 500);
        }

        Activity::createActivity([
            'user_uuid' => $request->attributes->get('user')['uuid'],
            'name' => 'delete_database',
            'context' => 'Deleted database ' . $database['name'],
            'ip_address' => CloudFlareRealIP::getRealIP(),
        ]);

        // Emit event
        global $eventManager;
        if (isset($eventManager) && $eventManager !== null) {
            $eventManager->emit(
                DatabasesEvent::onDatabaseDeleted(),
                [
                    'database' => $database,
                    'deleted_by' => $request->attributes->get('user'),
                ]
            );
        }

        return ApiResponse::success([], 'Database deleted successfully', 200);
    }

    #[OA\Get(
        path: '/api/admin/databases/node/{nodeId}',
        summary: 'Get databases by node',
        description: 'Retrieve all database instances for a specific node with pagination and search capabilities.',
        tags: ['Admin - Databases'],
        parameters: [
            new OA\Parameter(
                name: 'nodeId',
                in: 'path',
                description: 'Node ID',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
            new OA\Parameter(
                name: 'page',
                in: 'query',
                description: 'Page number for pagination',
                required: false,
                schema: new OA\Schema(type: 'integer', minimum: 1, default: 1)
            ),
            new OA\Parameter(
                name: 'limit',
                in: 'query',
                description: 'Number of records per page',
                required: false,
                schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 10)
            ),
            new OA\Parameter(
                name: 'search',
                in: 'query',
                description: 'Search term to filter databases by name',
                required: false,
                schema: new OA\Schema(type: 'string')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Databases for node retrieved successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'databases', type: 'array', items: new OA\Items(ref: '#/components/schemas/Database')),
                        new OA\Property(property: 'pagination', type: 'object', properties: [
                            new OA\Property(property: 'current_page', type: 'integer'),
                            new OA\Property(property: 'per_page', type: 'integer'),
                            new OA\Property(property: 'total_records', type: 'integer'),
                            new OA\Property(property: 'total_pages', type: 'integer'),
                            new OA\Property(property: 'has_next', type: 'boolean'),
                            new OA\Property(property: 'has_prev', type: 'boolean'),
                            new OA\Property(property: 'from', type: 'integer'),
                            new OA\Property(property: 'to', type: 'integer'),
                        ]),
                        new OA\Property(property: 'search', type: 'object', properties: [
                            new OA\Property(property: 'query', type: 'string'),
                            new OA\Property(property: 'has_results', type: 'boolean'),
                        ]),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Invalid node ID format'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden - Insufficient permissions'),
            new OA\Response(response: 404, description: 'Node not found'),
        ]
    )]
    /**
     * GET /api/admin/databases/node/{nodeId} - lists hosts bound to a node.
     */
    public function getByNode(Request $request, int $nodeId): Response
    {
        // Check if node exists
        if (!Node::getNodeById($nodeId) || !NodeVisibilityService::canViewNode($request->attributes->get('user'), 'wings', $nodeId)) {
            return ApiResponse::error('Node not found', 'NODE_NOT_FOUND', 404);
        }

        $allowedWebNodeIds = NodeVisibilityService::getEffectiveAllowedNodeIds($request->attributes->get('user'), 'web');
        $page = $request->query->get('page', 1);
        $limit = $request->query->get('limit', 10);
        $search = $request->query->get('search', '');

        $databases = DatabaseInstance::searchDatabases(
            (int) $page,
            (int) $limit,
            $search,
            [
                'id',
                'name',
                'node_id',
                'database_type',
                'database_port',
                'database_username',
                'database_host',
                'created_at',
                'updated_at',
            ],
            'name',
            'ASC',
            $nodeId,
            null,
            $allowedWebNodeIds
        );

        // Get total count for pagination
        $total = DatabaseInstance::getDatabasesCount($search, $nodeId, null, $allowedWebNodeIds);

        // Calculate pagination metadata
        $totalPages = ceil($total / $limit);
        $from = ($page - 1) * $limit + 1;
        $to = min($from + $limit - 1, $total);

        return ApiResponse::success([
            'databases' => $databases,
            'pagination' => [
                'current_page' => (int) $page,
                'per_page' => (int) $limit,
                'total_records' => (int) $total,
                'total_pages' => $totalPages,
                'has_next' => $page < $totalPages,
                'has_prev' => $page > 1,
                'from' => $from,
                'to' => $to,
            ],
            'search' => [
                'query' => $search,
                'has_results' => count($databases) > 0,
            ],
        ], 'Databases for node fetched successfully', 200);
    }

    #[OA\Get(
        path: '/api/admin/databases/{id}/health',
        summary: 'Check database health',
        description: 'Perform a health check on a specific database instance by testing the connection.',
        tags: ['Admin - Databases'],
        parameters: [
            new OA\Parameter(
                name: 'id',
                in: 'path',
                description: 'Database ID',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Health check completed',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'database_id', type: 'integer', description: 'Database ID'),
                        new OA\Property(property: 'healthy', type: 'boolean', description: 'Whether the database is healthy'),
                        new OA\Property(property: 'message', type: 'string', description: 'Health check message'),
                        new OA\Property(property: 'response_time', type: 'number', nullable: true, description: 'Connection response time in milliseconds'),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Invalid ID format'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden - Insufficient permissions'),
            new OA\Response(response: 404, description: 'Database not found'),
        ]
    )]
    /**
     * POST /api/admin/databases/{id}/health-check - re-tests connectivity of a host.
     */
    public function healthCheck(Request $request, int $id): Response
    {
        $database = DatabaseInstance::getDatabaseById($id);
        if (!$database || !$this->canReadHost($request, $database)) {
            return ApiResponse::error('Database not found', 'DATABASE_NOT_FOUND', 404);
        }

        $healthCheck = $this->testDatabaseConnection($database);

        return ApiResponse::success([
            'database_id' => $id,
            'healthy' => $healthCheck['success'],
            'message' => $healthCheck['message'],
            'response_time' => $healthCheck['response_time'] ?? null,
        ], 'Health check completed', 200);
    }

    #[OA\Post(
        path: '/api/admin/databases/test-connection',
        summary: 'Test database connection',
        description: 'Test a database connection without creating a database record. Useful for validating connection parameters.',
        tags: ['Admin - Databases'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/ConnectionTest')
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'Connection test completed',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'success', type: 'boolean', description: 'Whether the connection was successful'),
                        new OA\Property(property: 'message', type: 'string', description: 'Connection test message'),
                        new OA\Property(property: 'response_time', type: 'number', nullable: true, description: 'Connection response time in milliseconds'),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Missing required fields'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden - Insufficient permissions'),
        ]
    )]
    /**
     * POST /api/admin/databases/test - connectivity check for unsaved credentials.
     */
    public function testConnection(Request $request): Response
    {
        $data = json_decode($request->getContent(), true);

        if (empty($data)) {
            return ApiResponse::error('No connection data provided', 'NO_DATA_PROVIDED', 400);
        }

        $requiredFields = ['database_type', 'database_port', 'database_username', 'database_password', 'database_host'];
        $missingFields = [];

        foreach ($requiredFields as $field) {
            if (!isset($data[$field]) || !is_scalar($data[$field]) || trim((string) $data[$field]) === '') {
                $missingFields[] = $field;
            }
        }

        if (!empty($missingFields)) {
            return ApiResponse::error('Missing required fields: ' . implode(', ', $missingFields), 'MISSING_REQUIRED_FIELDS');
        }

        $connectionTest = $this->testDatabaseConnection($data);

        return ApiResponse::success([
            'success' => $connectionTest['success'],
            'message' => $connectionTest['message'],
            'response_time' => $connectionTest['response_time'] ?? null,
        ], 'Connection test completed', 200);
    }

    /**
     * Get default port for database type.
     *
     * @return int Default port
     */
    /**
     * GET /api/admin/databases/{id}/feathernest - live status of a FeatherNest node:
     * agent info (version, engines, port pool) and its instances matched to panel servers.
     */
    public function featherNestStatus(Request $request, int $id): Response
    {
        $host = DatabaseInstance::getDatabaseById($id);
        if (!$host || !$this->canReadHost($request, $host)) {
            return ApiResponse::error('Database not found', 'DATABASE_NOT_FOUND', 404);
        }
        if (!FeatherNestHost::isFeatherNest($host)) {
            return ApiResponse::error('This database host is not a FeatherNest node', 'NOT_A_FEATHERNEST_NODE', 400);
        }

        $rows = [];
        foreach (ServerDatabase::getServerDatabasesWithDetailsByDatabaseHostId($id) as $row) {
            if (!empty($row['nest_instance_id'])) {
                $rows[(string) $row['nest_instance_id']] = $row;
            }
        }

        try {
            $client = FeatherNestClient::forHost($host, 15);
            $system = $client->system();
            $instances = [];
            foreach ($client->listInstances() as $instance) {
                $row = $rows[(string) ($instance['id'] ?? '')] ?? null;
                unset($instance['connection'], $instance['password']);
                $instance['engine'] = FeatherNestHost::toPanelEngine((string) ($instance['engine'] ?? ''));
                $instance['server_database_id'] = $row ? (int) $row['id'] : null;
                $instance['server_name'] = $row['server_name'] ?? null;
                $instance['database'] = $row['database'] ?? null;
                // An instance the panel has no row for is left over on the node.
                $instance['orphaned'] = $row === null;
                $instances[] = $instance;
            }
        } catch (FeatherNestException $e) {
            return ApiResponse::error($e->getMessage(), 'FEATHERNEST_UNREACHABLE', 502);
        }

        return ApiResponse::success([
            'settings' => FeatherNestHost::settings($host),
            'system' => $system,
            'instances' => $instances,
            'missing' => array_values(array_map(
                fn ($row) => ['server_database_id' => (int) $row['id'], 'server_name' => $row['server_name'], 'database' => $row['database']],
                array_diff_key($rows, array_flip(array_map(fn ($i) => (string) ($i['id'] ?? ''), $instances)))
            )),
        ]);
    }

    /**
     * Dispatches a live connectivity check to the handler matching the database type.
     */
    private function testDatabaseConnection(array $data): array
    {
        $startTime = microtime(true);

        try {
            switch ($data['database_type']) {
                case FeatherNestHost::TYPE:
                    return $this->testFeatherNestConnection($data, $startTime);

                case 'mysql':
                case 'mariadb':
                    return $this->testPDOConnection(
                        "mysql:host={$data['database_host']};port={$data['database_port']}",
                        $data['database_username'],
                        $data['database_password'],
                        $startTime
                    );

                case 'postgresql':
                    return $this->testPDOConnection(
                        "pgsql:host={$data['database_host']};port={$data['database_port']}",
                        $data['database_username'],
                        $data['database_password'],
                        $startTime
                    );

                case 'clickhouse':
                    return $this->testClickHouseConnection(
                        (string) $data['database_host'],
                        (int) $data['database_port'],
                        (string) $data['database_username'],
                        (string) $data['database_password'],
                        $startTime
                    );

                case 'mongodb':
                    return $this->testMongoConnection(
                        (string) $data['database_host'],
                        (int) $data['database_port'],
                        (string) $data['database_username'],
                        (string) $data['database_password'],
                        $startTime
                    );

                default:
                    return [
                        'success' => false,
                        'message' => 'Unsupported database type',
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

    /**
     * Verifies credentials by opening a MongoDB driver connection.
     */
    private function testMongoConnection(string $host, int $port, string $username, string $password, float $startTime): array
    {
        try {
            if (!extension_loaded('mongodb')) {
                return ['success' => false, 'message' => 'PHP mongodb extension is not available'];
            }
            $mgr = new \MongoDB\Driver\Manager(sprintf(
                'mongodb://%s:%s@%s:%d/admin?authSource=admin&serverSelectionTimeoutMS=10000',
                rawurlencode($username),
                rawurlencode($password),
                $host,
                $port
            ));
            $mgr->executeCommand('admin', new \MongoDB\Driver\Command(['ping' => 1]));

            return [
                'success' => true,
                'message' => 'Connection successful',
                'response_time' => round((microtime(true) - $startTime) * 1000, 2),
            ];
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Verifies credentials against a ClickHouse HTTP(S) endpoint and returns latency + server version.
     *
     * Uses the same transport rules as provisioning (verified HTTPS for non-local
     * hosts, no redirects) and only reports success for an HTTP 200 whose body
     * is a ClickHouse version string.
     */
    private function testClickHouseConnection(string $host, int $port, string $username, string $password, float $startTime): array
    {
        try {
            $res = ClickHouseHttp::request($host, $port, $username, $password, 'SELECT version()', 10);
            $responseTime = round((microtime(true) - $startTime) * 1000, 2);
            $version = trim($res['body']);

            if ($res['error'] !== '' || $res['code'] !== 200 || $res['exception'] !== null || !preg_match('/^\d+(\.\d+)+$/', $version)) {
                $detail = $res['error'] !== '' ? $res['error'] : substr($version, 0, 200);

                return [
                    'success' => false,
                    'message' => 'Connection failed: HTTP ' . $res['code'] . ' ' . $detail,
                    'response_time' => $responseTime,
                ];
            }

            return ['success' => true, 'message' => 'Successful (ClickHouse ' . $version . ')', 'response_time' => $responseTime];
        } catch (\Exception $e) {
            $responseTime = round((microtime(true) - $startTime) * 1000, 2);

            return [
                'success' => false,
                'message' => 'Connection failed: ' . $e->getMessage(),
                'response_time' => $responseTime,
            ];
        }
    }

    /**
     * Verifies credentials through a plain PDO connect (MySQL/MariaDB/PostgreSQL).
     */
    private function testPDOConnection(string $dsn, string $username, string $password, float $startTime): array
    {
        try {
            $options = [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_TIMEOUT => 10, // 10 second timeout
            ];

            $pdo = new \PDO($dsn, $username, $password, $options);

            // Test the connection with a simple query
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

            $message = 'Connection failed: ' . $e->getMessage();
            if ($this->postgresDefaultDatabaseMissing($dsn, $username, $password)) {
                $message .= ' The same login works for the "postgres" database. Without a database name, PostgreSQL connects to the database set in PGDATABASE or to one with the same name as the user. A possible cause is that this database does not exist or that the server does not allow this user to connect to it; check the database named in the error above.';
            }

            return [
                'success' => false,
                'message' => $message,
                'response_time' => $responseTime,
            ];
        }
    }

    /**
     * True when a PostgreSQL login without a database name failed but the same login works for the
     * "postgres" database. Points at the default database (user name or PGDATABASE) as a possible
     * cause. Checked by connecting instead of reading the error text, which PostgreSQL translates.
     */
    private function postgresDefaultDatabaseMissing(string $dsn, string $username, string $password): bool
    {
        if (!str_starts_with($dsn, 'pgsql:') || str_contains($dsn, 'dbname=')) {
            return false;
        }
        try {
            new \PDO($dsn . ';dbname=postgres', $username, $password, [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_TIMEOUT => 10,
            ]);

            return true;
        } catch (\PDOException) {
            return false;
        }
    }

    /**
     * Reach the FeatherNest agent API with the node token.
     *
     * @param array<string, mixed> $data host row or test-connection input
     */
    private function testFeatherNestConnection(array $data, float $startTime): array
    {
        if (isset($data['feathernest_settings']) && is_array($data['feathernest_settings'])) {
            $data['feathernest_settings'] = json_encode($data['feathernest_settings']);
        }
        try {
            $info = FeatherNestClient::forHost($data, 10)->system();
            $engines = [];
            foreach (($info['engines'] ?? []) as $name => $engine) {
                if (!empty($engine['enabled'])) {
                    $engines[] = FeatherNestHost::toPanelEngine((string) $name);
                }
            }

            return [
                'success' => true,
                'message' => 'Connected to FeatherNest ' . ($info['version'] ?? '') . ' (' . (int) ($info['instances'] ?? 0) . ' instances, engines: ' . implode(', ', $engines) . ')',
                'response_time' => round((microtime(true) - $startTime) * 1000, 2),
            ];
        } catch (FeatherNestException $e) {
            return [
                'success' => false,
                'message' => $e->getMessage(),
                'response_time' => round((microtime(true) - $startTime) * 1000, 2),
            ];
        }
    }

    private function getDefaultPort(string $databaseType): int
    {
        return match ($databaseType) {
            'mysql', 'mariadb' => 3306,
            'postgresql' => 5432,
            'mongodb' => 27017,
            'clickhouse' => 8123,
            FeatherNestHost::TYPE => FeatherNestHost::DEFAULT_API_PORT,
            default => 3306,
        };
    }

    /**
     * A host bound to a node the user cannot see is treated as missing.
     * Hosts that are not bound to a node stay readable.
     *
     * @param array<string, mixed> $host
     */
    private function canReadHost(Request $request, array $host): bool
    {
        $user = $request->attributes->get('user');

        return NodeVisibilityService::canViewScoped($user, 'wings', $host['node_id'] ?? null)
            && NodeVisibilityService::canViewScoped($user, 'web', $host['web_node_id'] ?? null);
    }

    /**
     * A restricted administrator may only create or change hosts bound to nodes
     * inside their own scope, never shared ones.
     *
     * @param array<string, mixed> $host
     */
    private function canWriteHost(Request $request, array $host): bool
    {
        $user = $request->attributes->get('user');

        return NodeVisibilityService::canManageScoped($user, 'wings', $host['node_id'] ?? null)
            && NodeVisibilityService::canManageScoped($user, 'web', $host['web_node_id'] ?? null);
    }
}
