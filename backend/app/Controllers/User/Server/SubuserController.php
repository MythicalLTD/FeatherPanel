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
use App\Chat\User;
use App\Chat\Server;
use App\Chat\Subuser;
use App\SubuserPermissions;
use App\Chat\ServerActivity;
use App\Helpers\ApiResponse;
use App\Services\Wings\Wings;
use OpenApi\Attributes as OA;
use App\Config\ConfigInterface;
use App\Helpers\UserIgnoredFiles;
use App\Helpers\DaemonCapabilities;
use App\Helpers\DaemonFeatureProbe;
use App\Helpers\SubuserPermissionChecker;
use App\Helpers\Validation\RequestValidator;
use Symfony\Component\HttpFoundation\Request;
use App\Services\Notifications\WarningService;
use Symfony\Component\HttpFoundation\Response;
use App\Plugins\Events\Events\ServerSubuserEvent;

#[OA\Schema(
    schema: 'Subuser',
    type: 'object',
    properties: [
        new OA\Property(property: 'id', type: 'integer', description: 'Subuser ID'),
        new OA\Property(property: 'user_id', type: 'integer', description: 'User ID'),
        new OA\Property(property: 'server_id', type: 'integer', description: 'Server ID'),
        new OA\Property(property: 'permissions', type: 'array', items: new OA\Items(type: 'string'), description: 'Array of permission strings'),
        new OA\Property(property: 'created_at', type: 'string', format: 'date-time', description: 'Creation timestamp'),
        new OA\Property(property: 'updated_at', type: 'string', format: 'date-time', description: 'Last update timestamp'),
    ]
)]
#[OA\Schema(
    schema: 'SubuserWithDetails',
    type: 'object',
    properties: [
        new OA\Property(property: 'id', type: 'integer', description: 'Subuser ID'),
        new OA\Property(property: 'user_id', type: 'integer', description: 'User ID'),
        new OA\Property(property: 'server_id', type: 'integer', description: 'Server ID'),
        new OA\Property(property: 'permissions', type: 'array', items: new OA\Items(type: 'string'), description: 'Array of permission strings'),
        new OA\Property(property: 'created_at', type: 'string', format: 'date-time', description: 'Creation timestamp'),
        new OA\Property(property: 'updated_at', type: 'string', format: 'date-time', description: 'Last update timestamp'),
        new OA\Property(property: 'username', type: 'string', description: 'User username'),
        new OA\Property(property: 'email', type: 'string', format: 'email', description: 'User email'),
        new OA\Property(property: 'first_name', type: 'string', nullable: true, description: 'User first name'),
        new OA\Property(property: 'last_name', type: 'string', nullable: true, description: 'User last name'),
        new OA\Property(property: 'uuid', type: 'string', description: 'User UUID'),
    ]
)]
#[OA\Schema(
    schema: 'SubuserPagination',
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
    schema: 'SubuserCreateRequest',
    type: 'object',
    required: ['email'],
    properties: [
        new OA\Property(property: 'email', type: 'string', format: 'email', description: 'Email address of user to add as subuser'),
    ]
)]
#[OA\Schema(
    schema: 'SubuserUpdateRequest',
    type: 'object',
    properties: [
        new OA\Property(property: 'permissions', type: 'array', items: new OA\Items(type: 'string'), nullable: true, description: 'Array of permission strings'),
    ]
)]
#[OA\Schema(
    schema: 'UserSearchResult',
    type: 'object',
    properties: [
        new OA\Property(property: 'id', type: 'integer', description: 'User ID'),
        new OA\Property(property: 'username', type: 'string', description: 'Username'),
        new OA\Property(property: 'email', type: 'string', format: 'email', description: 'Email address'),
        new OA\Property(property: 'uuid', type: 'string', description: 'User UUID'),
        new OA\Property(property: 'first_name', type: 'string', nullable: true, description: 'First name'),
        new OA\Property(property: 'last_name', type: 'string', nullable: true, description: 'Last name'),
    ]
)]
#[OA\Schema(
    schema: 'UserSearchResponse',
    type: 'object',
    properties: [
        new OA\Property(property: 'users', type: 'array', items: new OA\Items(ref: '#/components/schemas/UserSearchResult')),
        new OA\Property(property: 'total', type: 'integer', description: 'Total number of users found'),
    ]
)]
#[OA\Schema(
    schema: 'PermissionsResponse',
    type: 'object',
    properties: [
        new OA\Property(property: 'permissions', type: 'array', items: new OA\Items(type: 'string'), description: 'Array of available permissions'),
        new OA\Property(property: 'total', type: 'integer', description: 'Total number of permissions'),
    ]
)]
class SubuserController
{
    use CheckSubuserPermissionsTrait;

    #[OA\Get(
        path: '/api/user/servers/{uuidShort}/subusers',
        summary: 'Get server subusers',
        description: 'Retrieve all subusers for a specific server that the user owns or has subuser access to.',
        tags: ['User - Server Subusers'],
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
                description: 'Search term to filter subusers by username or email',
                required: false,
                schema: new OA\Schema(type: 'string')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Server subusers retrieved successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/SubuserWithDetails')),
                        new OA\Property(property: 'pagination', ref: '#/components/schemas/SubuserPagination'),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Missing or invalid UUID short'),
            new OA\Response(response: 401, description: 'Unauthorized - User not authenticated'),
            new OA\Response(response: 403, description: 'Forbidden - Access denied to server'),
            new OA\Response(response: 404, description: 'Not found - Server not found'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to retrieve subusers'),
        ]
    )]
    public function getSubusers(Request $request, string $serverUuid): Response
    {
        // Get server info
        $server = Server::getServerByUuid($serverUuid);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }

        $permissionCheck = $this->checkPermission($request, $server, SubuserPermissions::USER_READ);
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

        // Get subusers from database with pagination and user details
        $subusers = Subuser::getSubusersWithDetailsByServerId($server['id']);

        // Apply search filter if provided
        if (!empty($search)) {
            $subusers = array_filter($subusers, function ($subuser) use ($search) {
                return stripos($subuser['username'], $search) !== false
                    || stripos($subuser['email'], $search) !== false;
            });
        }

        // Apply pagination
        $total = count($subusers);
        $offset = ($page - 1) * $perPage;
        $subusers = array_slice($subusers, $offset, $perPage);

        // Decode permissions from JSON string to array for each subuser
        foreach ($subusers as &$subuser) {
            if (isset($subuser['permissions']) && is_string($subuser['permissions'])) {
                $decoded = json_decode($subuser['permissions'], true);
                $subuser['permissions'] = is_array($decoded) ? $decoded : [];
            }
            $subuser['ignored_files'] = UserIgnoredFiles::decode($subuser['ignored_files'] ?? null);
        }
        unset($subuser); // Unset reference

        // Log activity
        $node = Node::getNodeById($server['node_id']);
        if (!$node) {
            return ApiResponse::error('Node not found', 'NODE_NOT_FOUND', 404);
        }
        $user = $request->attributes->get('user');
        $this->logActivity($server, $node, 'subusers_retrieved', [
            'subusers' => $subusers,
        ], $user);

        return ApiResponse::success([
            'data' => $subusers,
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

    #[OA\Get(
        path: '/api/user/servers/{uuidShort}/subusers/{subuserId}',
        summary: 'Get specific subuser',
        description: 'Retrieve details of a specific subuser for a server that the user owns or has subuser access to.',
        tags: ['User - Server Subusers'],
        parameters: [
            new OA\Parameter(
                name: 'uuidShort',
                in: 'path',
                description: 'Server short UUID',
                required: true,
                schema: new OA\Schema(type: 'string')
            ),
            new OA\Parameter(
                name: 'subuserId',
                in: 'path',
                description: 'Subuser ID',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Subuser details retrieved successfully',
                content: new OA\JsonContent(ref: '#/components/schemas/Subuser')
            ),
            new OA\Response(response: 400, description: 'Bad request - Missing or invalid parameters'),
            new OA\Response(response: 401, description: 'Unauthorized - User not authenticated'),
            new OA\Response(response: 403, description: 'Forbidden - Access denied to server'),
            new OA\Response(response: 404, description: 'Not found - Server or subuser not found'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to retrieve subuser'),
        ]
    )]
    public function getSubuser(Request $request, string $serverUuid, int $subuserId): Response
    {
        // Get server info
        $server = Server::getServerByUuid($serverUuid);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }

        $permissionCheck = $this->checkPermission($request, $server, SubuserPermissions::USER_READ);
        if ($permissionCheck !== null) {
            return $permissionCheck;
        }

        // Get subuser info
        $subuser = Subuser::getSubuserById($subuserId);
        if (!$subuser) {
            return ApiResponse::error('Subuser not found', 'SUBUSER_NOT_FOUND', 404);
        }

        // Verify subuser belongs to this server
        if ($subuser['server_id'] != $server['id']) {
            return ApiResponse::error('Subuser not found', 'SUBUSER_NOT_FOUND', 404);
        }

        return ApiResponse::success(self::presentIgnoredFiles($subuser));
    }

    #[OA\Post(
        path: '/api/user/servers/{uuidShort}/subusers',
        summary: 'Create subuser',
        description: 'Create a new subuser for a server by email address. The user must exist in the system and not already be a subuser for this server.',
        tags: ['User - Server Subusers'],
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
            content: new OA\JsonContent(ref: '#/components/schemas/SubuserCreateRequest')
        ),
        responses: [
            new OA\Response(
                response: 201,
                description: 'Subuser created successfully',
                content: new OA\JsonContent(ref: '#/components/schemas/SubuserWithDetails')
            ),
            new OA\Response(response: 400, description: 'Bad request - Missing required fields, invalid email format, user not found, cannot add self, or subuser already exists'),
            new OA\Response(response: 401, description: 'Unauthorized - User not authenticated'),
            new OA\Response(response: 403, description: 'Forbidden - Access denied to server'),
            new OA\Response(response: 404, description: 'Not found - Server or user not found'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to create subuser'),
        ]
    )]
    public function createSubuser(Request $request, string $serverUuid): Response
    {
        $config = App::getInstance(true)->getConfig();
        if ($config->getSetting(ConfigInterface::SERVER_ALLOW_SUBUSERS, 'true') == 'false') {
            return ApiResponse::error('Subusers are disabled on this host. Please contact your administrator to enable this feature.', 'SUBUSERS_NOT_ALLOWED', 403);
        }

        // Get server info
        $server = Server::getServerByUuid($serverUuid);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }

        $permissionCheck = $this->checkPermission($request, $server, SubuserPermissions::USER_CREATE);
        if ($permissionCheck !== null) {
            return $permissionCheck;
        }

        // Get request data (ignored_files may be a list or newline-separated text: parseIgnoredFiles() checks it)
        $data = RequestValidator::json($request, [
            'email' => 'required|string|max:255|single_line',
            'ignored_files' => 'sometimes|nullable',
        ]);
        if ($data instanceof Response) {
            return $data;
        }

        // Validate email format
        if (!filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
            return ApiResponse::error('Invalid email format', 'INVALID_EMAIL_FORMAT', 400);
        }

        // Find user by email
        $user = User::getUserByEmail($data['email']);
        if (!$user) {
            return ApiResponse::error('User not found with this email', 'USER_NOT_FOUND', 404);
        }

        if (Server::isSystem($server)) {
            return ApiResponse::error('System servers cannot have subusers', 'SYSTEM_SERVER_NO_SUBUSERS', 400);
        }

        $ownerServerID = $server['owner_id'];
        if ($ownerServerID !== null && (int) $ownerServerID === (int) $user['id']) {
            return ApiResponse::error('Cannot add yourself as a subuser', 'CANNOT_ADD_SELF', 400);
        }

        $actor = $request->attributes->get('user');
        if (($actor['id'] ?? null) == $user['id']) {
            return ApiResponse::error('Cannot add yourself as a subuser', 'CANNOT_ADD_SELF', 400);
        }

        // Check if subuser already exists for this user+server combination
        $existingSubuser = Subuser::getSubuserByUserAndServer($user['id'], $server['id']);
        if ($existingSubuser) {
            return ApiResponse::error('User is already a subuser for this server', 'SUBUSER_ALREADY_EXISTS', 400);
        }

        // Optional ignored_files patterns; a subuser with patterns passes its own on.
        $ignoredFiles = array_key_exists('ignored_files', $data) ? self::parseIgnoredFiles($data['ignored_files']) : [];
        if ($ignoredFiles === null) {
            return ApiResponse::error('ignored_files must be a list of at most ' . UserIgnoredFiles::MAX_PATTERNS . ' patterns of at most ' . UserIgnoredFiles::MAX_PATTERN_LENGTH . ' characters', 'INVALID_IGNORED_FILES', 400);
        }
        $ignoredFiles = self::withActorPatterns((int) ($actor['id'] ?? 0), (int) $server['id'], $ignoredFiles);

        // Prepare subuser data - Start with NO permissions by default (user must assign them)
        $subuserData = [
            'user_id' => $user['id'],
            'server_id' => $server['id'],
            'permissions' => json_encode([]), // Empty permissions - user must assign them manually
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ];
        $encodedIgnored = UserIgnoredFiles::encode($ignoredFiles);
        if ($encodedIgnored !== null) {
            $subuserData['ignored_files'] = $encodedIgnored;
        }

        // Create subuser
        $subuserId = Subuser::createSubuser($subuserData);
        if (!$subuserId) {
            return ApiResponse::error('Failed to create subuser', 'CREATE_FAILED', 500);
        }

        // Log activity
        $node = Node::getNodeById($server['node_id']);
        if (!$node) {
            return ApiResponse::error('Node not found', 'NODE_NOT_FOUND', 404);
        }
        $this->logActivity($server, $node, 'subuser_created', [
            'subuser_id' => $subuserId,
        ], $actor);

        // Get created subuser with details
        $subuser = Subuser::getSubuserWithDetails($subuserId);

        // Emit event
        global $eventManager;
        if (isset($eventManager) && $eventManager !== null) {
            $eventManager->emit(
                ServerSubuserEvent::onServerSubuserCreated(),
                [
                    'user_uuid' => $actor['uuid'],
                    'server_uuid' => $server['uuid'],
                    'subuser_id' => $subuserId,
                ]
            );
        }

        return ApiResponse::success(self::presentIgnoredFiles($subuser), 'Subuser created successfully', 201);
    }

    #[OA\Put(
        path: '/api/user/servers/{uuidShort}/subusers/{subuserId}',
        summary: 'Update subuser',
        description: 'Update an existing subuser\'s permissions and other details.',
        tags: ['User - Server Subusers'],
        parameters: [
            new OA\Parameter(
                name: 'uuidShort',
                in: 'path',
                description: 'Server short UUID',
                required: true,
                schema: new OA\Schema(type: 'string')
            ),
            new OA\Parameter(
                name: 'subuserId',
                in: 'path',
                description: 'Subuser ID',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/SubuserUpdateRequest')
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'Subuser updated successfully',
                content: new OA\JsonContent(ref: '#/components/schemas/SubuserWithDetails')
            ),
            new OA\Response(response: 400, description: 'Bad request - Invalid request data'),
            new OA\Response(response: 401, description: 'Unauthorized - User not authenticated'),
            new OA\Response(response: 403, description: 'Forbidden - Access denied to server'),
            new OA\Response(response: 404, description: 'Not found - Server or subuser not found'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to update subuser'),
        ]
    )]
    public function updateSubuser(Request $request, string $serverUuid, int $subuserId): Response
    {
        // Get server info
        $server = Server::getServerByUuid($serverUuid);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }

        $permissionCheck = $this->checkPermission($request, $server, SubuserPermissions::USER_UPDATE);
        if ($permissionCheck !== null) {
            return $permissionCheck;
        }

        // Get subuser info
        $subuser = Subuser::getSubuserById($subuserId);
        if (!$subuser) {
            return ApiResponse::error('Subuser not found', 'SUBUSER_NOT_FOUND', 404);
        }

        // Verify subuser belongs to this server
        if ($subuser['server_id'] != $server['id']) {
            return ApiResponse::error('Subuser not found', 'SUBUSER_NOT_FOUND', 404);
        }

        $actor = $request->attributes->get('user');
        // Subusers cannot modify their own access record
        if (($actor['id'] ?? null) == $subuser['user_id']) {
            return ApiResponse::error('You cannot modify your own subuser permissions', 'CANNOT_MODIFY_SELF', 403);
        }

        // Get request data (ignored_files may be a list or newline-separated text: parseIgnoredFiles() checks it)
        $data = RequestValidator::json($request, [
            'permissions' => 'sometimes|array|max:500',
            'permissions.*' => 'string|max:191|single_line',
            'ignored_files' => 'sometimes|nullable',
        ]);
        if ($data instanceof Response) {
            return $data;
        }

        $previousPermissions = json_decode((string) ($subuser['permissions'] ?? '[]'), true);
        if (!is_array($previousPermissions)) {
            $previousPermissions = [];
        }

        // Permissions and ignored_files may be updated via this endpoint
        $hasIgnoredFiles = array_key_exists('ignored_files', $data);
        if (!$hasIgnoredFiles && (!array_key_exists('permissions', $data) || !is_array($data['permissions']))) {
            return ApiResponse::error('Permissions array is required', 'INVALID_PERMISSIONS', 400);
        }
        if (array_key_exists('permissions', $data) && !is_array($data['permissions'])) {
            return ApiResponse::error('Permissions array is required', 'INVALID_PERMISSIONS', 400);
        }

        $previousIgnored = UserIgnoredFiles::decode($subuser['ignored_files'] ?? null);
        $ignoredFiles = $previousIgnored;
        if ($hasIgnoredFiles) {
            $ignoredFiles = self::parseIgnoredFiles($data['ignored_files']);
            if ($ignoredFiles === null) {
                return ApiResponse::error('ignored_files must be a list of at most ' . UserIgnoredFiles::MAX_PATTERNS . ' patterns of at most ' . UserIgnoredFiles::MAX_PATTERN_LENGTH . ' characters', 'INVALID_IGNORED_FILES', 400);
            }
            $ignoredFiles = self::withActorPatterns((int) ($actor['id'] ?? 0), (int) $server['id'], $ignoredFiles);
        }
        $addedIgnored = array_values(array_diff($ignoredFiles, $previousIgnored));
        $removedIgnored = array_values(array_diff($previousIgnored, $ignoredFiles));
        $ignoredChanged = $addedIgnored !== [] || $removedIgnored !== [];

        $permissions = array_values(array_unique(is_array($data['permissions'] ?? null) ? $data['permissions'] : $previousPermissions));

        if (!Subuser::validatePermissions($permissions)) {
            return ApiResponse::error('One or more permissions are invalid', 'INVALID_PERMISSIONS', 400);
        }

        // Subusers may only grant permissions they themselves hold
        if (!SubuserPermissionChecker::canAssignPermissions((int) $actor['id'], (int) $server['id'], $permissions)) {
            return ApiResponse::error(
                'You cannot assign permissions you do not have',
                'PERMISSION_ESCALATION_DENIED',
                403
            );
        }

        $removedPermissions = array_values(array_diff($previousPermissions, $permissions));
        $grantedPermissions = array_values(array_diff($permissions, $previousPermissions));

        $updateData = [
            'permissions' => json_encode($permissions),
            'updated_at' => date('Y-m-d H:i:s'),
        ];
        if ($ignoredChanged) {
            $updateData['ignored_files'] = UserIgnoredFiles::encode($ignoredFiles);
        }

        // Update subuser
        $success = Subuser::updateSubuser($subuserId, $updateData);
        if (!$success) {
            return ApiResponse::error('Failed to update subuser', 'UPDATE_FAILED', 500);
        }

        // Log activity
        $node = Node::getNodeById($server['node_id']);
        if (!$node) {
            return ApiResponse::error('Node not found', 'NODE_NOT_FOUND', 404);
        }

        // Live-update websocket permissions on Calagopus (wings_rs)
        if (DaemonCapabilities::fromNode($node)->supports(DaemonCapabilities::FEATURE_WS_LIVE_PERMISSIONS)) {
            $subuserUser = User::getUserById((int) $subuser['user_id']);
            if ($subuserUser && !empty($subuserUser['uuid'])) {
                try {
                    $wings = Wings::fromNode($node, 15);
                    $wsResponse = $wings->getServer()->updateWsPermissions($server['uuid'], [
                        [
                            'user' => $subuserUser['uuid'],
                            'permissions' => $permissions,
                        ],
                    ]);
                    if (!$wsResponse->isSuccessful()) {
                        $error = $wsResponse->getError();
                        $isRevocation = $removedPermissions !== [];
                        $logMessage = ($isRevocation ? 'Failed to revoke live WS permissions' : 'Failed to grant live WS permissions')
                            . ' for subuser ' . $subuserId . ': ' . $error;
                        if ($isRevocation) {
                            App::getInstance(true)->getLogger()->error($logMessage);
                            WarningService::send([
                                'title' => 'Live permission revocation failed',
                                'message_markdown' => 'Websocket permission revocation for a subuser on server **'
                                    . ($server['name'] ?? $server['uuid'])
                                    . '** did not reach the daemon. Removed permissions remain active until the subuser reconnects. Error: `'
                                    . $error . '`',
                                'type' => 'warning',
                                'user_id' => (int) ($actor['id'] ?? 0) ?: null,
                                'server_id' => (int) $server['id'],
                                'actor_uuid' => $actor['uuid'] ?? null,
                            ]);
                        } else {
                            App::getInstance(true)->getLogger()->warning(
                                $logMessage . ($grantedPermissions !== [] ? ' (grants: ' . implode(',', $grantedPermissions) . ')' : '')
                            );
                        }
                    }
                } catch (\Throwable $e) {
                    $isRevocation = $removedPermissions !== [];
                    $logMessage = ($isRevocation ? 'Failed to revoke live WS permissions' : 'Failed to grant live WS permissions')
                        . ' for subuser ' . $subuserId . ': ' . $e->getMessage();
                    if ($isRevocation) {
                        App::getInstance(true)->getLogger()->error($logMessage);
                        WarningService::send([
                            'title' => 'Live permission revocation failed',
                            'message_markdown' => 'Websocket permission revocation for a subuser on server **'
                                . ($server['name'] ?? $server['uuid'])
                                . '** did not reach the daemon. Removed permissions remain active until the subuser reconnects. Error: `'
                                . $e->getMessage() . '`',
                            'type' => 'warning',
                            'user_id' => (int) ($actor['id'] ?? 0) ?: null,
                            'server_id' => (int) $server['id'],
                            'actor_uuid' => $actor['uuid'] ?? null,
                        ]);
                    } else {
                        App::getInstance(true)->getLogger()->warning($logMessage);
                    }
                }
            }
        }

        // Daemons without live permission updates keep the old permissions on open console and SFTP
        // sessions, so end those sessions when a permission was taken away.
        if ($removedPermissions !== [] && !DaemonCapabilities::fromNode($node)->supports(DaemonCapabilities::FEATURE_WS_LIVE_PERMISSIONS)) {
            $subuserUser = User::getUserById((int) $subuser['user_id']);
            if ($subuserUser && !empty($subuserUser['uuid'])) {
                try {
                    $deauth = Wings::fromNode($node, 15)->getServer()->deAuthUser((string) $subuserUser['uuid'], (string) $server['uuid']);
                    if (!$deauth->isSuccessful()) {
                        App::getInstance(true)->getLogger()->warning(
                            'Ending sessions after a permission change failed for subuser ' . $subuserId . ': ' . ($deauth->getError() ?? 'unknown')
                        );
                    }
                } catch (\Throwable $e) {
                    App::getInstance(true)->getLogger()->warning(
                        'Ending sessions after a permission change failed for subuser ' . $subuserId . ': ' . $e->getMessage()
                    );
                }
            }
        }

        if ($ignoredChanged) {
            $this->applyIgnoredFilesChange($server, $node, $subuser, $permissions, $ignoredFiles, $addedIgnored !== [], $actor);
        }

        $this->logActivity($server, $node, 'subuser_updated', [
            'subuser_id' => $subuserId,
            'granted_permissions' => $grantedPermissions,
            'removed_permissions' => $removedPermissions,
            'ignored_files_added' => $addedIgnored,
            'ignored_files_removed' => $removedIgnored,
        ], $actor);

        // Get updated subuser
        $updatedSubuser = Subuser::getSubuserWithDetails($subuserId);

        // Emit event
        global $eventManager;
        if (isset($eventManager) && $eventManager !== null) {
            $eventManager->emit(
                ServerSubuserEvent::onServerSubuserUpdated(),
                [
                    'user_uuid' => $actor['uuid'],
                    'server_uuid' => $server['uuid'],
                    'subuser_id' => $subuserId,
                ]
            );
        }

        return ApiResponse::success(self::presentIgnoredFiles($updatedSubuser), 'Subuser updated successfully');
    }

    #[OA\Delete(
        path: '/api/user/servers/{uuidShort}/subusers/{subuserId}',
        summary: 'Delete subuser',
        description: 'Remove a subuser from a server.',
        tags: ['User - Server Subusers'],
        parameters: [
            new OA\Parameter(
                name: 'uuidShort',
                in: 'path',
                description: 'Server short UUID',
                required: true,
                schema: new OA\Schema(type: 'string')
            ),
            new OA\Parameter(
                name: 'subuserId',
                in: 'path',
                description: 'Subuser ID',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Subuser deleted successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'message', type: 'string', description: 'Success message'),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Missing or invalid parameters'),
            new OA\Response(response: 401, description: 'Unauthorized - User not authenticated'),
            new OA\Response(response: 403, description: 'Forbidden - Access denied to server'),
            new OA\Response(response: 404, description: 'Not found - Server or subuser not found'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to delete subuser'),
        ]
    )]
    public function deleteSubuser(Request $request, string $serverUuid, int $subuserId): Response
    {
        // Get server info
        $server = Server::getServerByUuid($serverUuid);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }

        $permissionCheck = $this->checkPermission($request, $server, SubuserPermissions::USER_DELETE);
        if ($permissionCheck !== null) {
            return $permissionCheck;
        }

        // Get subuser info
        $subuser = Subuser::getSubuserById($subuserId);
        if (!$subuser) {
            return ApiResponse::error('Subuser not found', 'SUBUSER_NOT_FOUND', 404);
        }

        // Verify subuser belongs to this server
        if ($subuser['server_id'] != $server['id']) {
            return ApiResponse::error('Subuser not found', 'SUBUSER_NOT_FOUND', 404);
        }

        $actor = $request->attributes->get('user');
        // Subusers cannot remove their own access via this endpoint
        if (($actor['id'] ?? null) == $subuser['user_id']) {
            return ApiResponse::error('You cannot delete your own subuser access', 'CANNOT_MODIFY_SELF', 403);
        }

        // Get user info for logging and deauthorization
        // Note: subuser table stores user_id (integer), not UUID, so we need to look up the User record
        $subuserUser = User::getUserById($subuser['user_id']);
        if (!$subuserUser || !isset($subuserUser['uuid']) || empty($subuserUser['uuid'])) {
            // User doesn't exist or doesn't have a UUID - log warning but continue with deletion
            App::getInstance(true)->getLogger()->warning('Subuser deletion: User not found or missing UUID for user_id: ' . $subuser['user_id'] . ', subuser_id: ' . $subuserId);
            $subuserUserUuid = null;
        } else {
            $subuserUserUuid = $subuserUser['uuid'];
        }

        // Delete subuser
        $success = Subuser::deleteSubuser($subuserId);
        if (!$success) {
            return ApiResponse::error('Failed to delete subuser', 'DELETE_FAILED', 500);
        }

        // Emit event
        global $eventManager;
        if (isset($eventManager) && $eventManager !== null) {
            $eventManager->emit(
                ServerSubuserEvent::onServerSubuserDeleted(),
                [
                    'user_uuid' => $actor['uuid'],
                    'server_uuid' => $server['uuid'],
                    'subuser_id' => $subuserId,
                ]
            );
        }

        // Get node info
        $node = Node::getNodeById($server['node_id']);
        if (!$node) {
            return ApiResponse::error('Node not found', 'NODE_NOT_FOUND', 404);
        }

        // Deauthorize user from Wings (best-effort; do not fail the delete if unsupported).
        if ($subuserUserUuid !== null) {
            try {
                $wings = $this->createWings($node);
                $response = $wings->getServer()->deAuthUser($subuserUserUuid, $server['uuid']);
                if (!$response->isSuccessful()) {
                    App::getInstance(true)->getLogger()->warning(
                        'Wings deauthorization failed for subuser_id: ' . $subuserId
                        . ' (continuing): ' . ($response->getError() ?? 'unknown')
                    );
                }
            } catch (\Throwable $e) {
                App::getInstance(true)->getLogger()->warning(
                    'Wings deauthorization threw for subuser_id: ' . $subuserId
                    . ' (continuing): ' . $e->getMessage()
                );
            }
        } else {
            // Log that we skipped deauthorization due to missing UUID
            App::getInstance(true)->getLogger()->warning('Skipped Wings deauthorization for subuser_id: ' . $subuserId . ' - user UUID not available');
        }

        // Log activity
        $this->logActivity($server, $node, 'subuser_deleted', [
            'subuser_id' => $subuserId,
        ], $actor);

        return ApiResponse::success(null, 'Subuser deleted successfully');
    }

    #[OA\Get(
        path: '/api/user/servers/{uuidShort}/subusers/{subuserId}/details',
        summary: 'Get subuser with details',
        description: 'Retrieve detailed information about a specific subuser including user and server information.',
        tags: ['User - Server Subusers'],
        parameters: [
            new OA\Parameter(
                name: 'uuidShort',
                in: 'path',
                description: 'Server short UUID',
                required: true,
                schema: new OA\Schema(type: 'string')
            ),
            new OA\Parameter(
                name: 'subuserId',
                in: 'path',
                description: 'Subuser ID',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Subuser details retrieved successfully',
                content: new OA\JsonContent(ref: '#/components/schemas/SubuserWithDetails')
            ),
            new OA\Response(response: 400, description: 'Bad request - Missing or invalid parameters'),
            new OA\Response(response: 401, description: 'Unauthorized - User not authenticated'),
            new OA\Response(response: 403, description: 'Forbidden - Access denied to server'),
            new OA\Response(response: 404, description: 'Not found - Server or subuser not found'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to retrieve subuser details'),
        ]
    )]
    public function getSubuserWithDetails(Request $request, string $serverUuid, int $subuserId): Response
    {
        // Get server info
        $server = Server::getServerByUuid($serverUuid);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }

        $permissionCheck = $this->checkPermission($request, $server, SubuserPermissions::USER_READ);
        if ($permissionCheck !== null) {
            return $permissionCheck;
        }

        // Get subuser with details
        $subuser = Subuser::getSubuserWithDetails($subuserId);
        if (!$subuser) {
            return ApiResponse::error('Subuser not found', 'SUBUSER_NOT_FOUND', 404);
        }

        // Verify subuser belongs to this server
        if ($subuser['server_id'] != $server['id']) {
            return ApiResponse::error('Subuser not found', 'SUBUSER_NOT_FOUND', 404);
        }

        // Log activity
        $node = Node::getNodeById($server['node_id']);
        if (!$node) {
            return ApiResponse::error('Node not found', 'NODE_NOT_FOUND', 404);
        }
        $user = $request->attributes->get('user');
        $this->logActivity($server, $node, 'subuser_with_details_retrieved', [
            'subuser' => $subuser,
        ], $user);

        return ApiResponse::success(self::presentIgnoredFiles($subuser));
    }

    #[OA\Get(
        path: '/api/user/servers/{uuidShort}/subusers/details',
        summary: 'Get all subusers with details',
        description: 'Retrieve all subusers for a server with detailed user information.',
        tags: ['User - Server Subusers'],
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
                description: 'Subusers with details retrieved successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/SubuserWithDetails')),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Missing or invalid UUID short'),
            new OA\Response(response: 401, description: 'Unauthorized - User not authenticated'),
            new OA\Response(response: 403, description: 'Forbidden - Access denied to server'),
            new OA\Response(response: 404, description: 'Not found - Server not found'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to retrieve subusers'),
        ]
    )]
    public function getSubusersWithDetails(Request $request, string $serverUuid): Response
    {
        // Get server info
        $server = Server::getServerByUuid($serverUuid);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }

        $permissionCheck = $this->checkPermission($request, $server, SubuserPermissions::USER_READ);
        if ($permissionCheck !== null) {
            return $permissionCheck;
        }

        // Get subusers with details
        $subusers = Subuser::getSubusersWithDetailsByServerId($server['id']);

        // Log activity
        $node = Node::getNodeById($server['node_id']);
        if (!$node) {
            return ApiResponse::error('Node not found', 'NODE_NOT_FOUND', 404);
        }
        $user = $request->attributes->get('user');
        $this->logActivity($server, $node, 'subusers_with_details_retrieved', [
            'subusers' => $subusers,
        ], $user);

        return ApiResponse::success(array_map(static fn ($row) => is_array($row) ? self::presentIgnoredFiles($row) : $row, $subusers));
    }

    #[OA\Get(
        path: '/api/user/servers/{uuidShort}/subusers/search-users',
        summary: 'Search users for subuser',
        description: 'Search for users by email or username to add as subusers. Excludes users who are already subusers for this server.',
        tags: ['User - Server Subusers'],
        parameters: [
            new OA\Parameter(
                name: 'uuidShort',
                in: 'path',
                description: 'Server short UUID',
                required: true,
                schema: new OA\Schema(type: 'string')
            ),
            new OA\Parameter(
                name: 'search',
                in: 'query',
                description: 'Search term for username or email',
                required: true,
                schema: new OA\Schema(type: 'string')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Users found successfully',
                content: new OA\JsonContent(ref: '#/components/schemas/UserSearchResponse')
            ),
            new OA\Response(response: 400, description: 'Bad request - Missing UUID short or search query'),
            new OA\Response(response: 401, description: 'Unauthorized - User not authenticated'),
            new OA\Response(response: 403, description: 'Forbidden - Access denied to server'),
            new OA\Response(response: 404, description: 'Not found - Server not found'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to search users'),
        ]
    )]
    public function searchUsers(Request $request, string $serverUuid): Response
    {
        // Get server info
        $server = Server::getServerByUuid($serverUuid);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }

        $permissionCheck = $this->checkPermission($request, $server, SubuserPermissions::USER_CREATE);
        if ($permissionCheck !== null) {
            return $permissionCheck;
        }

        $query = RequestValidator::query($request, [
            'search' => 'sometimes|nullable|string|max:255|single_line',
        ]);
        if ($query instanceof Response) {
            return $query;
        }

        // Get search query
        $search = (string) ($query['search'] ?? '');
        if ($search === '') {
            return ApiResponse::error('Search query is required', 'MISSING_SEARCH_QUERY', 400);
        }

        // Search for users by email or username
        $users = User::searchUsers(
            page: 1,
            limit: 10,
            search: $search
        );

        // Filter out users who are already subusers for this server
        $existingSubuserIds = array_map(
            fn ($subuser) => $subuser['user_id'],
            Subuser::getSubusersByServerId($server['id'])
        );

        $availableUsers = array_filter($users, function ($user) use ($existingSubuserIds) {
            return !in_array($user['id'], $existingSubuserIds);
        });

        // Format user data for response
        $formattedUsers = array_map(function ($user) {
            return [
                'id' => $user['id'],
                'username' => $user['username'],
                'email' => $user['email'],
                'uuid' => $user['uuid'],
                'first_name' => $user['first_name'] ?? '',
                'last_name' => $user['last_name'] ?? '',
            ];
        }, $availableUsers);

        // Log activity
        $node = Node::getNodeById($server['node_id']);
        if (!$node) {
            return ApiResponse::error('Node not found', 'NODE_NOT_FOUND', 404);
        }
        $user = $request->attributes->get('user');
        $this->logActivity($server, $node, 'users_searched', [
            'users' => $formattedUsers,
        ], $user);

        return ApiResponse::success([
            'users' => $formattedUsers,
            'total' => count($formattedUsers),
        ]);
    }

    #[OA\Get(
        path: '/api/user/servers/{uuidShort}/subusers/permissions',
        summary: 'Get valid permissions',
        description: 'Retrieve the list of valid permissions that can be assigned to subusers.',
        tags: ['User - Server Subusers'],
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
                description: 'Valid permissions retrieved successfully',
                content: new OA\JsonContent(ref: '#/components/schemas/PermissionsResponse')
            ),
            new OA\Response(response: 400, description: 'Bad request - Missing or invalid UUID short'),
            new OA\Response(response: 401, description: 'Unauthorized - User not authenticated'),
            new OA\Response(response: 403, description: 'Forbidden - Access denied to server'),
            new OA\Response(response: 404, description: 'Not found - Server not found'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to retrieve permissions'),
        ]
    )]
    public function getValidPermissions(Request $request, string $serverUuid): Response
    {
        // Get server info
        $server = Server::getServerByUuid($serverUuid);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }

        $permissionCheck = $this->checkPermission($request, $server, SubuserPermissions::USER_READ);
        if ($permissionCheck !== null) {
            return $permissionCheck;
        }

        $actor = $request->attributes->get('user');
        $actorPermissions = SubuserPermissionChecker::getPermissions((int) $actor['id'], (int) $server['id']);

        // Owners see the full set; subusers only see permissions they can assign
        $allPermissions = SubuserPermissions::getAllPermissionValues();
        $permissions = $actorPermissions === null
            ? $allPermissions
            : array_values(array_intersect($allPermissions, $actorPermissions));

        $grouped = SubuserPermissions::getGroupedPermissions();
        if ($actorPermissions !== null) {
            foreach ($grouped as $group => $groupData) {
                $groupPermissions = $groupData['permissions'] ?? [];
                $filtered = array_values(array_intersect($groupPermissions, $actorPermissions));
                if (empty($filtered)) {
                    unset($grouped[$group]);
                    continue;
                }
                $grouped[$group]['permissions'] = $filtered;
            }
        }

        return ApiResponse::success([
            'permissions' => $permissions,
            'grouped_permissions' => $grouped,
            'total' => count($permissions),
        ]);
    }

    /**
     * Create a Wings instance for the given node.
     */
    /**
     * Patterns from a request: a list of strings or one pattern per line. null when the
     * value is not valid.
     *
     * @return string[]|null
     */
    private static function parseIgnoredFiles(mixed $value): ?array
    {
        if ($value === null || $value === '') {
            return [];
        }
        if (is_string($value)) {
            $value = preg_split('/\r?\n/', $value) ?: [];
        }
        if (!is_array($value) || count($value) > 1000) {
            return null;
        }
        $meaningful = 0;
        foreach ($value as $pattern) {
            if (!is_string($pattern) || strlen(trim($pattern)) > UserIgnoredFiles::MAX_PATTERN_LENGTH) {
                return null;
            }
            $trimmed = trim($pattern);
            if ($trimmed !== '' && !str_starts_with($trimmed, '#')) {
                ++$meaningful;
            }
        }
        if ($meaningful > UserIgnoredFiles::MAX_PATTERNS) {
            return null;
        }

        return UserIgnoredFiles::normalize($value);
    }

    /**
     * A subuser that has patterns itself cannot give another subuser access to them:
     * its own patterns are always added.
     *
     * @param string[] $patterns
     *
     * @return string[]
     */
    private static function withActorPatterns(int $actorId, int $serverId, array $patterns): array
    {
        $own = UserIgnoredFiles::forUser($actorId, $serverId);
        if ($own === []) {
            return $patterns;
        }

        return array_slice(UserIgnoredFiles::normalize(array_merge($own, $patterns)), 0, UserIgnoredFiles::MAX_PATTERNS);
    }

    /** Subuser row with ignored_files as a list. */
    private static function presentIgnoredFiles(?array $subuser): ?array
    {
        if ($subuser === null) {
            return null;
        }
        $subuser['ignored_files'] = UserIgnoredFiles::decode($subuser['ignored_files'] ?? null);

        return $subuser;
    }

    /**
     * Sends changed ignored_files to the daemon so open console, SFTP and file sessions
     * use them. When the daemon cannot take them and patterns were added, the
     * subuser's sessions are ended so new ones start with the patterns.
     *
     * @param string[] $permissions
     * @param string[] $ignoredFiles
     */
    private function applyIgnoredFilesChange(array $server, array $node, array $subuser, array $permissions, array $ignoredFiles, bool $restricted, array $actor): void
    {
        $subuserUser = User::getUserById((int) $subuser['user_id']);
        if (!$subuserUser || empty($subuserUser['uuid'])) {
            return;
        }
        $pushed = false;
        if (DaemonFeatureProbe::has($node, DaemonFeatureProbe::USER_IGNORED_FILES)) {
            try {
                $response = Wings::fromNode($node, 15)->getServer()->updateWsPermissions((string) $server['uuid'], [
                    [
                        'user' => $subuserUser['uuid'],
                        'permissions' => $permissions,
                        'ignored_files' => $ignoredFiles,
                    ],
                ]);
                $pushed = $response->isSuccessful();
                if (!$pushed) {
                    App::getInstance(true)->getLogger()->warning('Sending ignored files to the daemon failed for subuser ' . $subuser['id'] . ': ' . $response->getError());
                }
            } catch (\Throwable $e) {
                App::getInstance(true)->getLogger()->warning('Sending ignored files to the daemon failed for subuser ' . $subuser['id'] . ': ' . $e->getMessage());
            }
        }
        if ($pushed || !$restricted) {
            return;
        }
        try {
            $deauth = Wings::fromNode($node, 15)->getServer()->deAuthUser((string) $subuserUser['uuid'], (string) $server['uuid']);
            if (!$deauth->isSuccessful()) {
                App::getInstance(true)->getLogger()->warning('Ending sessions after an ignored files change failed for subuser ' . $subuser['id'] . ': ' . $deauth->getError());
            }
        } catch (\Throwable $e) {
            App::getInstance(true)->getLogger()->warning('Ending sessions after an ignored files change failed for subuser ' . $subuser['id'] . ': ' . $e->getMessage());
        }
    }

    private function createWings(array $node): Wings
    {
        return Wings::fromNode($node, 30);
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
