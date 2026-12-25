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

namespace App\Controllers\User\User;

use App\App;
use App\Chat\User;
use App\Cache\Cache;
use App\Permissions;
use App\Chat\Activity;
use GuzzleHttp\Client;
use App\Chat\ApiClient;
use GuzzleHttp\Psr7\Utils;
use App\Helpers\ApiResponse;
use App\Helpers\AppUrlHelper;
use GuzzleHttp\Psr7\FnStream;
use OpenApi\Attributes as OA;
use App\Config\ConfigInterface;
use App\Helpers\IpAddressMatcher;
use App\Helpers\PermissionHelper;
use App\Helpers\ApiKeyPermissions;
use App\Middleware\AuthMiddleware;
use App\Chat\OAuth2ApiAuthorization;
use App\CloudFlare\CloudFlareRealIP;
use App\Services\Webhooks\WebhookSender;
use GuzzleHttp\Exception\GuzzleException;
use App\Helpers\Validation\RequestValidator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use App\Plugins\Events\Events\UserApiClientEvent;

#[OA\Schema(
    schema: 'ApiClient',
    type: 'object',
    properties: [
        new OA\Property(property: 'id', type: 'integer', description: 'API client ID'),
        new OA\Property(property: 'user_uuid', type: 'string', description: 'User UUID'),
        new OA\Property(property: 'name', type: 'string', description: 'API client name'),
        new OA\Property(property: 'public_key', type: 'string', description: 'Public API key'),
        new OA\Property(property: 'private_key', type: 'string', description: 'Private API key (only shown on creation)'),
        new OA\Property(property: 'created_at', type: 'string', format: 'date-time', description: 'Creation timestamp'),
        new OA\Property(property: 'updated_at', type: 'string', format: 'date-time', description: 'Last update timestamp'),
        new OA\Property(property: 'allowed_ips', type: 'string', nullable: true, description: 'Allowed client IPs/CIDR (newline or comma separated); empty = no restriction'),
        new OA\Property(property: 'notify_foreign_ip', type: 'string', enum: ['false', 'true'], description: 'Email owner when a non-allowed IP attempts to use this key'),
        new OA\Property(property: 'description', type: 'string', nullable: true, description: 'Optional description'),
        new OA\Property(property: 'panel_permissions', type: 'array', items: new OA\Items(type: 'string'), nullable: true, description: 'Panel permission nodes this key may use; null = full access of the owner (legacy keys)'),
        new OA\Property(property: 'key_mode', type: 'string', enum: ['full', 'scoped'], description: 'full = same access as the owner, scoped = limited to panel_permissions'),
        new OA\Property(property: 'permission_count', type: 'integer', nullable: true, description: 'Number of listed permissions for scoped keys'),
        new OA\Property(property: 'public_key_preview', type: 'string', description: 'First characters of the public key'),
        new OA\Property(property: 'expires_at', type: 'string', nullable: true, description: 'Expiry (UTC, Y-m-d H:i:s); null = never'),
        new OA\Property(property: 'is_expired', type: 'boolean', description: 'Whether the key has expired'),
        new OA\Property(property: 'last_used_at', type: 'string', nullable: true, description: 'Last use (UTC, Y-m-d H:i:s)'),
        new OA\Property(property: 'last_used_ip', type: 'string', nullable: true, description: 'IP address of the last use'),
    ]
)]
#[OA\Schema(
    schema: 'ApiClientList',
    type: 'object',
    properties: [
        new OA\Property(property: 'id', type: 'integer', description: 'API client ID'),
        new OA\Property(property: 'user_uuid', type: 'string', description: 'User UUID'),
        new OA\Property(property: 'name', type: 'string', description: 'API client name'),
        new OA\Property(property: 'public_key', type: 'string', description: 'Public API key (truncated)'),
        new OA\Property(property: 'created_at', type: 'string', format: 'date-time', description: 'Creation timestamp'),
        new OA\Property(property: 'updated_at', type: 'string', format: 'date-time', description: 'Last update timestamp'),
        new OA\Property(property: 'allowed_ips', type: 'string', nullable: true, description: 'Allowed client IPs/CIDR list'),
        new OA\Property(property: 'notify_foreign_ip', type: 'string', enum: ['false', 'true']),
        new OA\Property(property: 'panel_permissions', type: 'array', items: new OA\Items(type: 'string'), nullable: true),
        new OA\Property(property: 'key_mode', type: 'string', enum: ['full', 'scoped']),
        new OA\Property(property: 'permission_count', type: 'integer', nullable: true),
        new OA\Property(property: 'public_key_preview', type: 'string'),
        new OA\Property(property: 'expires_at', type: 'string', nullable: true),
        new OA\Property(property: 'is_expired', type: 'boolean'),
        new OA\Property(property: 'last_used_at', type: 'string', nullable: true),
        new OA\Property(property: 'last_used_ip', type: 'string', nullable: true),
    ]
)]
#[OA\Schema(
    schema: 'ApiClientPagination',
    type: 'object',
    properties: [
        new OA\Property(property: 'current_page', type: 'integer', description: 'Current page number'),
        new OA\Property(property: 'per_page', type: 'integer', description: 'Records per page'),
        new OA\Property(property: 'total_records', type: 'integer', description: 'Total number of records'),
        new OA\Property(property: 'total_pages', type: 'integer', description: 'Total number of pages'),
        new OA\Property(property: 'has_next', type: 'boolean', description: 'Whether there is a next page'),
        new OA\Property(property: 'has_prev', type: 'boolean', description: 'Whether there is a previous page'),
        new OA\Property(property: 'from', type: 'integer', description: 'Starting record number'),
        new OA\Property(property: 'to', type: 'integer', description: 'Ending record number'),
    ]
)]
#[OA\Schema(
    schema: 'ApiClientSearch',
    type: 'object',
    properties: [
        new OA\Property(property: 'query', type: 'string', description: 'Search query'),
        new OA\Property(property: 'has_results', type: 'boolean', description: 'Whether search returned results'),
    ]
)]
#[OA\Schema(
    schema: 'ApiClientCreateRequest',
    type: 'object',
    required: ['name'],
    properties: [
        new OA\Property(property: 'name', type: 'string', minLength: 1, maxLength: 191, description: 'API client name'),
        new OA\Property(property: 'allowed_ips', type: 'string', nullable: true, description: 'Allowed IPs/CIDR (newline or comma); omit or empty for no restriction'),
        new OA\Property(property: 'notify_foreign_ip', type: 'boolean', nullable: true, description: 'Email when the key is used from a non-allowed IP (requires allowed_ips)'),
        new OA\Property(property: 'description', type: 'string', nullable: true, maxLength: 1000, description: 'Optional description'),
        new OA\Property(property: 'panel_permissions', type: 'array', items: new OA\Items(type: 'string'), nullable: true, description: 'Scoped key: permission nodes from GET /api/user/api-clients/permissions. Omit or null for a full-access key. "permissions" is accepted as an alias when it is a list.'),
        new OA\Property(property: 'expires_at', type: 'string', format: 'date-time', nullable: true, description: 'Optional expiry (ISO 8601, future); null = never'),
    ]
)]
#[OA\Schema(
    schema: 'ApiClientUpdateRequest',
    type: 'object',
    properties: [
        new OA\Property(property: 'name', type: 'string', minLength: 1, maxLength: 191, description: 'API client name'),
        new OA\Property(property: 'allowed_ips', type: 'string', nullable: true, description: 'Allowed IPs/CIDR; empty/null clears restriction'),
        new OA\Property(property: 'notify_foreign_ip', type: 'boolean', nullable: true, description: 'Email when the key is used from a off-list IP'),
        new OA\Property(property: 'description', type: 'string', nullable: true, maxLength: 1000, description: 'Optional description'),
        new OA\Property(property: 'panel_permissions', type: 'array', items: new OA\Items(type: 'string'), nullable: true, description: 'Scoped key: permission nodes from GET /api/user/api-clients/permissions. Omit or null for a full-access key. "permissions" is accepted as an alias when it is a list.'),
        new OA\Property(property: 'expires_at', type: 'string', format: 'date-time', nullable: true, description: 'Optional expiry (ISO 8601, future); null = never'),
    ]
)]
#[OA\Schema(
    schema: 'ApiClientValidationRequest',
    type: 'object',
    required: ['public_key'],
    properties: [
        new OA\Property(property: 'public_key', type: 'string', description: 'Public API key to validate'),
    ]
)]
#[OA\Schema(
    schema: 'ApiClientValidationResponse',
    type: 'object',
    properties: [
        new OA\Property(property: 'valid', type: 'boolean', description: 'Whether the API client is valid'),
    ]
)]
#[OA\Schema(
    schema: 'ApiClientActivity',
    type: 'object',
    properties: [
        new OA\Property(property: 'id', type: 'integer', description: 'Activity ID'),
        new OA\Property(property: 'user_uuid', type: 'string', description: 'User UUID'),
        new OA\Property(property: 'name', type: 'string', description: 'Activity name'),
        new OA\Property(property: 'context', type: 'string', description: 'Activity context'),
        new OA\Property(property: 'ip_address', type: 'string', description: 'IP address'),
        new OA\Property(property: 'created_at', type: 'string', format: 'date-time', description: 'Creation timestamp'),
    ]
)]
class ApiClientController
{
    private const OAUTH2_MAX_NAME_LENGTH = 191;
    private const OAUTH2_MAX_APP_NAME_LENGTH = 191;
    private const OAUTH2_DEVICE_EXPIRES_IN = 900;
    private const OAUTH2_DEVICE_POLL_INTERVAL = 5;
    private const OAUTH2_DEVICE_USER_CODE_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    private const OAUTH2_REQUEST_EXPIRES_IN = 86400; // 24h validity for interactive consent requests

    #[OA\Get(
        path: '/api/user/api-clients',
        summary: 'Get API clients',
        description: 'Retrieve all API clients for the authenticated user with pagination and search functionality.',
        tags: ['User - API Clients'],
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
                description: 'Search term to filter API clients by name',
                required: false,
                schema: new OA\Schema(type: 'string')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'API clients retrieved successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'api_clients', type: 'array', items: new OA\Items(ref: '#/components/schemas/ApiClientList')),
                        new OA\Property(property: 'pagination', ref: '#/components/schemas/ApiClientPagination'),
                        new OA\Property(property: 'search', ref: '#/components/schemas/ApiClientSearch'),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Invalid authentication token'),
            new OA\Response(response: 401, description: 'Unauthorized - User not authenticated'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to retrieve API clients'),
        ]
    )]
    public function getApiClients(Request $request): Response
    {
        $user = AuthMiddleware::getCurrentUser($request);
        if ($user == null) {
            return ApiResponse::error('You are not allowed to access this resource!', 'INVALID_ACCOUNT_TOKEN', 400, []);
        }

        $page = (int) $request->query->get('page', 1);
        $limit = (int) $request->query->get('limit', 150);
        $search = $request->query->get('search', '');

        if ($page < 1) {
            $page = 1;
        }
        if ($limit < 1) {
            $limit = 150;
        }

        // Get user's API clients with pagination and search
        $apiClients = ApiClient::searchApiClients(
            page: $page,
            limit: $limit,
            search: $search,
            userUuid: $user['uuid']
        );

        // Sanitize sensitive data for response
        foreach ($apiClients as &$client) {
            $client = $this->presentApiClient($client);
            unset($client['private_key'], $client['public_key']); // Never expose private key in list
            // Don't expose full public key in list
        }
        unset($client);

        $total = ApiClient::getCount($search, $user['uuid']);
        $totalPages = ceil($total / $limit);
        $from = ($page - 1) * $limit + 1;
        $to = min($from + $limit - 1, $total);

        return ApiResponse::success([
            'api_clients' => $apiClients,
            'pagination' => [
                'current_page' => $page,
                'per_page' => $limit,
                'total_records' => $total,
                'total_pages' => $totalPages,
                'has_next' => $page < $totalPages,
                'has_prev' => $page > 1,
                'from' => $from,
                'to' => $to,
            ],
            'search' => [
                'query' => $search,
                'has_results' => count($apiClients) > 0,
            ],
        ], 'API clients fetched successfully', 200);
    }

    #[OA\Get(
        path: '/api/user/api-clients/{id}',
        summary: 'Get specific API client',
        description: 'Retrieve details of a specific API client by ID for the authenticated user.',
        tags: ['User - API Clients'],
        parameters: [
            new OA\Parameter(
                name: 'id',
                in: 'path',
                description: 'API client ID',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'API client retrieved successfully',
                content: new OA\JsonContent(ref: '#/components/schemas/ApiClient')
            ),
            new OA\Response(response: 400, description: 'Bad request - Invalid authentication token or API client ID'),
            new OA\Response(response: 401, description: 'Unauthorized - User not authenticated'),
            new OA\Response(response: 403, description: 'Forbidden - Access denied to API client'),
            new OA\Response(response: 404, description: 'Not found - API client not found'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to retrieve API client'),
        ]
    )]
    public function getApiClient(Request $request, int $id): Response
    {
        $user = AuthMiddleware::getCurrentUser($request);
        if ($user == null) {
            return ApiResponse::error('You are not allowed to access this resource!', 'INVALID_ACCOUNT_TOKEN', 400, []);
        }

        if ($id <= 0) {
            return ApiResponse::error('Invalid API client ID', 'INVALID_API_CLIENT_ID', 400);
        }

        $apiClient = ApiClient::getApiClientById($id);
        if (!$apiClient) {
            return ApiResponse::error('API client not found', 'API_CLIENT_NOT_FOUND', 404);
        }

        // Ensure the user can only access their own API clients
        if ($apiClient['user_uuid'] !== $user['uuid']) {
            return ApiResponse::error('You are not allowed to access this API client', 'UNAUTHORIZED_ACCESS', 403);
        }

        // Remove sensitive data from response
        unset($apiClient['private_key']);

        return ApiResponse::success($this->presentApiClient($apiClient), 'API client fetched successfully', 200);
    }

    #[OA\Post(
        path: '/api/user/api-clients',
        summary: 'Create API client',
        description: 'Create a new API client for the authenticated user with automatically generated public and private keys.',
        tags: ['User - API Clients'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/ApiClientCreateRequest')
        ),
        responses: [
            new OA\Response(
                response: 201,
                description: 'API client created successfully',
                content: new OA\JsonContent(ref: '#/components/schemas/ApiClient')
            ),
            new OA\Response(response: 400, description: 'Bad request - Invalid authentication token, missing required fields, or invalid name length'),
            new OA\Response(response: 401, description: 'Unauthorized - User not authenticated'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to create API client'),
        ]
    )]
    public function createApiClient(Request $request): Response
    {
        $user = AuthMiddleware::getCurrentUser($request);
        if ($user == null) {
            return ApiResponse::error('You are not allowed to access this resource!', 'INVALID_ACCOUNT_TOKEN', 400, []);
        }

        $notAllowed = $this->ensureApiKeyCreationAllowed($user);
        if ($notAllowed !== null) {
            return $notAllowed;
        }

        // Minting a new API key (full access) needs a confirmed browser session.
        $reauth = \App\Helpers\StepUpAuth::require($request, \App\Helpers\StepUpAuth::ACTION_API_KEY);
        if ($reauth !== null) {
            return $reauth;
        }

        $data = RequestValidator::json($request, $this->apiClientRules(true));
        if ($data instanceof Response) {
            return $data;
        }

        // Validate data length (bytes, as before)
        if (strlen($data['name']) > 191) {
            return ApiResponse::error('Name must be between 1 and 191 characters', 'INVALID_NAME_LENGTH', 400);
        }

        $allowedRaw = '';
        if (array_key_exists('allowed_ips', $data) && is_array($data['allowed_ips'])) {
            $joined = $this->allowedIpsListToString($data['allowed_ips']);
            if ($joined === false) {
                return ApiResponse::error('allowed_ips must be a string or a list of strings', 'INVALID_ALLOWED_IPS', 400);
            }
            $data['allowed_ips'] = $joined;
        }
        if (array_key_exists('allowed_ips', $data)) {
            if ($data['allowed_ips'] !== null && !is_string($data['allowed_ips'])) {
                return ApiResponse::error('allowed_ips must be a string', 'INVALID_ALLOWED_IPS', 400);
            }
            $allowedRaw = $data['allowed_ips'] === null ? '' : $data['allowed_ips'];
        }
        $allowedErr = IpAddressMatcher::validateAllowedIpsInput($allowedRaw);
        if ($allowedErr !== null) {
            return ApiResponse::error($allowedErr, 'INVALID_ALLOWED_IPS', 400);
        }
        $normalizedAllowed = IpAddressMatcher::normalizeAllowedIpsInput($allowedRaw);
        $allowedDb = $normalizedAllowed === '' ? null : $normalizedAllowed;
        $notifyStored = $this->normalizeNotifyForeignIpFlag($data['notify_foreign_ip'] ?? false, $allowedDb !== null);

        // API keys v2 (all optional): a scoped permission list and an expiry. Without
        // them the key is a full-access key that never expires, exactly as before.
        $panelPermissionsDb = null;
        $requestedPermissions = $this->requestedPanelPermissions($data);
        if ($requestedPermissions['present'] && $requestedPermissions['value'] !== null) {
            $validated = $this->validatePanelPermissions($requestedPermissions['value'], $user);
            if ($validated instanceof Response) {
                return $validated;
            }
            $panelPermissionsDb = json_encode($validated, JSON_UNESCAPED_SLASHES);
        }
        $expiresAtDb = null;
        if (array_key_exists('expires_at', $data)) {
            $expires = ApiKeyPermissions::parseExpiresAt($data['expires_at']);
            if (!$expires['ok']) {
                return ApiResponse::error($expires['message'], 'INVALID_EXPIRES_AT', 400);
            }
            $expiresAtDb = $expires['value'];
        }
        if (isset($data['description']) && is_string($data['description']) && strlen($data['description']) > 1000) {
            return ApiResponse::error('Description must be at most 1000 characters', 'INVALID_DESCRIPTION', 400);
        }

        // Generate API keys
        $publicKey = $this->generateApiKey();
        $privateKey = $this->generateApiKey();

        $createPayload = [
            'user_uuid' => $user['uuid'],
            'name' => trim($data['name']),
            'public_key' => $publicKey,
            'private_key' => $privateKey,
            'allowed_ips' => $allowedDb,
            'notify_foreign_ip' => $notifyStored,
        ];
        if (isset($data['description']) && is_string($data['description'])) {
            $createPayload['description'] = $data['description'];
        }
        if ($panelPermissionsDb !== null) {
            $createPayload['panel_permissions'] = $panelPermissionsDb;
        }
        if ($expiresAtDb !== null) {
            $createPayload['expires_at'] = $expiresAtDb;
        }

        // Create the API client
        $apiClientId = ApiClient::createApiClient($createPayload);
        if ($apiClientId === false) {
            return ApiResponse::error('Failed to create API client', 'API_CLIENT_CREATION_FAILED', 500);
        }

        // Get the created API client
        $apiClient = ApiClient::getApiClientById($apiClientId);
        if (!$apiClient) {
            return ApiResponse::error('API client created but failed to retrieve', 'API_CLIENT_RETRIEVAL_FAILED', 500);
        }

        // Log the activity
        Activity::createActivity([
            'user_uuid' => $user['uuid'],
            'name' => 'api_client_created',
            'context' => 'Created API client: ' . $data['name'],
            'ip_address' => CloudFlareRealIP::getRealIP(),
        ]);

        // Emit event
        global $eventManager;
        if (isset($eventManager) && $eventManager !== null) {
            $eventManager->emit(
                UserApiClientEvent::onUserApiClientCreated(),
                [
                    'user_uuid' => $user['uuid'],
                    'api_client' => $apiClient,
                ]
            );
        }

        // Return the API client with keys (only on creation)
        return ApiResponse::success($this->presentApiClient($apiClient), 'API client created successfully', 201);
    }

    /**
     * Create a scoped API client for Calagopus VS Code auth and return a callback redirect URL.
     */
    public function calagopusCreate(Request $request): Response
    {
        $user = AuthMiddleware::getCurrentUser($request);
        if ($user == null) {
            return ApiResponse::error('You are not allowed to access this resource!', 'INVALID_ACCOUNT_TOKEN', 400, []);
        }

        $notAllowed = $this->ensureApiKeyCreationAllowed($user);
        if ($notAllowed !== null) {
            return $notAllowed;
        }

        // Minting a new API key (full access) needs a confirmed browser session.
        $reauth = \App\Helpers\StepUpAuth::require($request, \App\Helpers\StepUpAuth::ACTION_API_KEY);
        if ($reauth !== null) {
            return $reauth;
        }

        $data = RequestValidator::json($request, [
            'name' => 'sometimes|nullable|string|max:191|single_line',
            'callback_url' => 'sometimes|nullable|string|max:2048|single_line',
        ] + $this->calagopusPermissionRules(), allowEmpty: true);
        if ($data instanceof Response) {
            return $data;
        }

        $name = trim((string) ($data['name'] ?? 'VS Code'));
        if ($name === '' || strlen($name) > 191) {
            return ApiResponse::error('Name must be between 1 and 191 characters', 'INVALID_NAME_LENGTH', 400);
        }

        $callbackUrl = trim((string) ($data['callback_url'] ?? ''));
        if ($callbackUrl === '' || !filter_var($callbackUrl, FILTER_VALIDATE_URL)) {
            return ApiResponse::error('Invalid callback_url', 'INVALID_CALLBACK_URL', 400);
        }

        $permissions = $this->normalizeCalagopusPermissions($data, $request);
        if ($permissions instanceof Response) {
            return $permissions;
        }
        $permissions = $this->intersectCalagopusPermissionsWithUser($permissions, $user);

        $publicKey = $this->generateApiKey();
        $privateKey = $this->generateApiKey();
        $apiClientId = ApiClient::createApiClient([
            'user_uuid' => $user['uuid'],
            'name' => $name,
            'public_key' => $publicKey,
            'private_key' => $privateKey,
            'allowed_ips' => null,
            'permissions' => json_encode($permissions, JSON_UNESCAPED_SLASHES),
            'notify_foreign_ip' => 'false',
        ]);
        if ($apiClientId === false) {
            return ApiResponse::error('Failed to create API client', 'API_CLIENT_CREATION_FAILED', 500);
        }

        $apiClient = ApiClient::getApiClientById($apiClientId);
        Activity::createActivity([
            'user_uuid' => $user['uuid'],
            'name' => 'api_client_created',
            'context' => 'Created Calagopus API client: ' . $name,
            'ip_address' => CloudFlareRealIP::getRealIP(),
        ]);

        $separator = str_contains($callbackUrl, '?') ? '&' : '?';
        $redirectUrl = $callbackUrl . $separator . 'key=' . rawurlencode($publicKey);

        return ApiResponse::success([
            'redirect_url' => $redirectUrl,
            'public_key' => $publicKey,
            'api_client' => $apiClient,
        ], 'API client created successfully', 201);
    }

    /**
     * Find an API client by public/private key prefix (Calagopus key_start).
     */
    public function calagopusFindByKeyStart(Request $request): Response
    {
        $user = AuthMiddleware::getCurrentUser($request);
        if ($user == null) {
            return ApiResponse::error('You are not allowed to access this resource!', 'INVALID_ACCOUNT_TOKEN', 400, []);
        }

        $keyStart = trim((string) $request->query->get('key_start', ''));
        if (strlen($keyStart) < 8) {
            return ApiResponse::error('Invalid key_start', 'INVALID_KEY_START', 400);
        }

        $clients = ApiClient::getApiClientsByUserUuid($user['uuid']);
        foreach ($clients as $client) {
            $public = (string) ($client['public_key'] ?? '');
            $private = (string) ($client['private_key'] ?? '');
            if (str_starts_with($public, $keyStart) || str_starts_with($private, $keyStart)) {
                unset($client['private_key']);

                return ApiResponse::success([
                    'api_client' => $client,
                    'key_start' => substr($public, 0, 16),
                ], 'API client found');
            }
        }

        return ApiResponse::error('API client not found', 'API_CLIENT_NOT_FOUND', 404);
    }

    /**
     * Update scopes for a Calagopus API client selected by its key prefix.
     */
    public function calagopusUpdatePermissions(Request $request): Response
    {
        $user = AuthMiddleware::getCurrentUser($request);
        if ($user === null) {
            return ApiResponse::error('You are not allowed to access this resource!', 'INVALID_ACCOUNT_TOKEN', 400, []);
        }

        $notAllowed = $this->ensureApiKeyCreationAllowed($user);
        if ($notAllowed !== null) {
            return $notAllowed;
        }

        $data = RequestValidator::json($request, [
            'key_start' => 'sometimes|nullable|string|max:255|single_line',
        ] + $this->calagopusPermissionRules(), allowEmpty: true);
        if ($data instanceof Response) {
            return $data;
        }
        $keyStart = trim((string) ($data['key_start'] ?? ''));
        if (strlen($keyStart) < 8) {
            return ApiResponse::error('Invalid key_start', 'INVALID_KEY_START', 400);
        }

        $permissions = $this->normalizeCalagopusPermissions($data, $request);
        if ($permissions instanceof Response) {
            return $permissions;
        }
        $permissions = $this->intersectCalagopusPermissionsWithUser($permissions, $user);

        foreach (ApiClient::getApiClientsByUserUuid($user['uuid']) as $client) {
            $public = (string) ($client['public_key'] ?? '');
            $private = (string) ($client['private_key'] ?? '');
            if (!str_starts_with($public, $keyStart) && !str_starts_with($private, $keyStart)) {
                continue;
            }

            if (
                !ApiClient::updateApiClient((int) $client['id'], [
                    'permissions' => json_encode($permissions, JSON_UNESCAPED_SLASHES),
                ])
            ) {
                return ApiResponse::error('Failed to update API client permissions', 'API_CLIENT_UPDATE_FAILED', 500);
            }

            Activity::createActivity([
                'user_uuid' => $user['uuid'],
                'name' => 'api_client_permissions_updated',
                'context' => 'Updated Calagopus API client permissions: ' . $client['name'],
                'ip_address' => CloudFlareRealIP::getRealIP(),
            ]);

            return ApiResponse::success([
                'key_start' => substr($public, 0, 16),
                'permissions' => $permissions,
            ], 'API client permissions updated');
        }

        return ApiResponse::error('API client not found', 'API_CLIENT_NOT_FOUND', 404);
    }

    #[OA\Put(
        path: '/api/user/api-clients/{id}',
        summary: 'Update API client',
        description: 'Update an existing API client for the authenticated user (name, allowed IPs/CIDR list, email alert for off-list IPs).',
        tags: ['User - API Clients'],
        parameters: [
            new OA\Parameter(
                name: 'id',
                in: 'path',
                description: 'API client ID',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/ApiClientUpdateRequest')
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'API client updated successfully',
                content: new OA\JsonContent(ref: '#/components/schemas/ApiClient')
            ),
            new OA\Response(response: 400, description: 'Bad request - Invalid authentication token, API client ID, request data, or invalid name length'),
            new OA\Response(response: 401, description: 'Unauthorized - User not authenticated'),
            new OA\Response(response: 403, description: 'Forbidden - Access denied to API client'),
            new OA\Response(response: 404, description: 'Not found - API client not found'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to update API client'),
        ]
    )]
    public function updateApiClient(Request $request, int $id): Response
    {
        $user = AuthMiddleware::getCurrentUser($request);
        if ($user == null) {
            return ApiResponse::error('You are not allowed to access this resource!', 'INVALID_ACCOUNT_TOKEN', 400, []);
        }

        if ($id <= 0) {
            return ApiResponse::error('Invalid API client ID', 'INVALID_API_CLIENT_ID', 400);
        }

        // Check if the API client exists and belongs to the user
        $existingApiClient = ApiClient::getApiClientById($id);
        if (!$existingApiClient) {
            return ApiResponse::error('API client not found', 'API_CLIENT_NOT_FOUND', 404);
        }

        if ($existingApiClient['user_uuid'] !== $user['uuid']) {
            return ApiResponse::error('You are not allowed to access this API client', 'UNAUTHORIZED_ACCESS', 403);
        }

        $data = RequestValidator::json($request, $this->apiClientRules(false));
        if ($data instanceof Response) {
            return $data;
        }

        $allowedFields = ['name', 'allowed_ips', 'notify_foreign_ip', 'public_key_auth', 'description', 'expires_at'];
        $validData = [];
        foreach ($data as $key => $value) {
            if (in_array($key, $allowedFields, true)) {
                $validData[$key] = $value;
            }
        }
        if (isset($validData['allowed_ips']) && is_array($validData['allowed_ips'])) {
            $joined = $this->allowedIpsListToString($validData['allowed_ips']);
            if ($joined === false) {
                return ApiResponse::error('allowed_ips must be a string or a list of strings', 'INVALID_ALLOWED_IPS', 400);
            }
            $validData['allowed_ips'] = $joined;
        }

        // API keys v2: permission list and expiry can change without rotating the secret.
        $requestedPermissions = $this->requestedPanelPermissions($data);
        $widensAccess = false;
        if ($requestedPermissions['present']) {
            $currentPermissions = ApiKeyPermissions::decode($existingApiClient['panel_permissions'] ?? null);
            if ($requestedPermissions['value'] === null) {
                $validData['panel_permissions'] = null;
                $widensAccess = $currentPermissions !== null;
            } else {
                $validated = $this->validatePanelPermissions($requestedPermissions['value'], $user);
                if ($validated instanceof Response) {
                    return $validated;
                }
                $validData['panel_permissions'] = json_encode($validated, JSON_UNESCAPED_SLASHES);
                $widensAccess = $currentPermissions !== null && array_diff($validated, $currentPermissions) !== [];
            }
        }
        if (array_key_exists('expires_at', $validData)) {
            $expires = ApiKeyPermissions::parseExpiresAt($validData['expires_at']);
            if (!$expires['ok']) {
                return ApiResponse::error($expires['message'], 'INVALID_EXPIRES_AT', 400);
            }
            $validData['expires_at'] = $expires['value'];
            $currentExpiry = $existingApiClient['expires_at'] ?? null;
            if ($currentExpiry !== null && $currentExpiry !== '') {
                $widensAccess = $widensAccess || $expires['value'] === null
                    || strtotime($expires['value'] . ' UTC') > strtotime((string) $currentExpiry . ' UTC');
            }
        }
        if (array_key_exists('description', $validData)) {
            if (is_string($validData['description']) && strlen($validData['description']) > 1000) {
                return ApiResponse::error('Description must be at most 1000 characters', 'INVALID_DESCRIPTION', 400);
            }
            $validData['description'] = $validData['description'] === null || trim($validData['description']) === '' ? null : $validData['description'];
        }

        if (empty($validData)) {
            return ApiResponse::error('No valid fields to update', 'NO_VALID_FIELDS', 400);
        }

        // Giving a key more access (more permissions, full access, a later or no expiry)
        // is like minting a new key: it needs a confirmed browser session. Narrowing a key
        // never does.
        if ($widensAccess) {
            $reauth = \App\Helpers\StepUpAuth::require($request, \App\Helpers\StepUpAuth::ACTION_API_KEY);
            if ($reauth !== null) {
                return $reauth;
            }
        }

        // Public-key sign-in can only be turned off here; new keys never get it.
        if (array_key_exists('public_key_auth', $validData)) {
            if (!in_array($validData['public_key_auth'], [false, 0, '0', 'false'], true)) {
                return ApiResponse::error('Public key sign-in can only be turned off', 'PUBLIC_KEY_AUTH_ENABLE_NOT_ALLOWED', 400);
            }
            $validData['public_key_auth'] = 0;
        }

        if (isset($validData['name']) && (strlen($validData['name']) < 1 || strlen($validData['name']) > 191)) {
            return ApiResponse::error('Name must be between 1 and 191 characters', 'INVALID_NAME_LENGTH', 400);
        }

        $nextAllowed = $existingApiClient['allowed_ips'] ?? null;
        if (array_key_exists('allowed_ips', $validData)) {
            $raw = $validData['allowed_ips'];
            if ($raw !== null && !is_string($raw)) {
                return ApiResponse::error('allowed_ips must be a string', 'INVALID_ALLOWED_IPS', 400);
            }
            $allowedRaw = $raw === null ? '' : $raw;
            $allowedErr = IpAddressMatcher::validateAllowedIpsInput($allowedRaw);
            if ($allowedErr !== null) {
                return ApiResponse::error($allowedErr, 'INVALID_ALLOWED_IPS', 400);
            }
            $norm = IpAddressMatcher::normalizeAllowedIpsInput($allowedRaw);
            $nextAllowed = $norm === '' ? null : $norm;
            unset($validData['allowed_ips']);
        }

        $hasRestriction = $nextAllowed !== null && trim((string) $nextAllowed) !== '';
        $nextNotify = $existingApiClient['notify_foreign_ip'] ?? 'false';
        if (array_key_exists('notify_foreign_ip', $validData)) {
            $nextNotify = $this->normalizeNotifyForeignIpFlag($validData['notify_foreign_ip'], $hasRestriction);
            unset($validData['notify_foreign_ip']);
        }
        if (!$hasRestriction) {
            $nextNotify = 'false';
        }

        $validData['allowed_ips'] = $nextAllowed;
        $validData['notify_foreign_ip'] = $nextNotify;

        // Update the API client
        $success = ApiClient::updateApiClient($id, $validData);
        if (!$success) {
            return ApiResponse::error('Failed to update API client', 'API_CLIENT_UPDATE_FAILED', 500);
        }

        // Get the updated API client
        $updatedApiClient = ApiClient::getApiClientById($id);
        if (!$updatedApiClient) {
            return ApiResponse::error('API client updated but failed to retrieve', 'API_CLIENT_RETRIEVAL_FAILED', 500);
        }

        // Remove sensitive data from response
        unset($updatedApiClient['private_key']);
        $updatedApiClient = $this->presentApiClient($updatedApiClient);

        // Log the activity
        Activity::createActivity([
            'user_uuid' => $user['uuid'],
            'name' => 'api_client_updated',
            'context' => 'Updated API client: ' . $existingApiClient['name'],
            'ip_address' => CloudFlareRealIP::getRealIP(),
        ]);

        // Emit event
        global $eventManager;
        if (isset($eventManager) && $eventManager !== null) {
            $eventManager->emit(
                UserApiClientEvent::onUserApiClientUpdated(),
                [
                    'user_uuid' => $user['uuid'],
                    'api_client' => $updatedApiClient,
                    'updated_data' => $data,
                ]
            );
        }

        return ApiResponse::success($updatedApiClient, 'API client updated successfully', 200);
    }

    #[OA\Delete(
        path: '/api/user/api-clients/{id}',
        summary: 'Delete API client',
        description: 'Delete an API client for the authenticated user. This is a hard delete operation.',
        tags: ['User - API Clients'],
        parameters: [
            new OA\Parameter(
                name: 'id',
                in: 'path',
                description: 'API client ID',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'API client deleted successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'message', type: 'string', description: 'Success message'),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Invalid authentication token or API client ID'),
            new OA\Response(response: 401, description: 'Unauthorized - User not authenticated'),
            new OA\Response(response: 403, description: 'Forbidden - Access denied to API client'),
            new OA\Response(response: 404, description: 'Not found - API client not found'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to delete API client'),
        ]
    )]
    public function deleteApiClient(Request $request, int $id): Response
    {
        $user = AuthMiddleware::getCurrentUser($request);
        if ($user == null) {
            return ApiResponse::error('You are not allowed to access this resource!', 'INVALID_ACCOUNT_TOKEN', 400, []);
        }

        if ($id <= 0) {
            return ApiResponse::error('Invalid API client ID', 'INVALID_API_CLIENT_ID', 400);
        }

        // Check if the API client exists and belongs to the user
        $existingApiClient = ApiClient::getApiClientById($id);
        if (!$existingApiClient) {
            return ApiResponse::error('API client not found', 'API_CLIENT_NOT_FOUND', 404);
        }

        if ($existingApiClient['user_uuid'] !== $user['uuid']) {
            return ApiResponse::error('You are not allowed to access this API client', 'UNAUTHORIZED_ACCESS', 403);
        }

        // Delete the API client
        $success = ApiClient::deleteApiClient($id);
        if (!$success) {
            return ApiResponse::error('Failed to delete API client', 'API_CLIENT_DELETION_FAILED', 500);
        }

        // Log the activity
        Activity::createActivity([
            'user_uuid' => $user['uuid'],
            'name' => 'api_client_deleted',
            'context' => 'Deleted API client: ' . $existingApiClient['name'],
            'ip_address' => CloudFlareRealIP::getRealIP(),
        ]);

        // Emit event
        global $eventManager;
        if (isset($eventManager) && $eventManager !== null) {
            $eventManager->emit(
                UserApiClientEvent::onUserApiClientDeleted(),
                [
                    'user_uuid' => $user['uuid'],
                    'api_client' => $existingApiClient,
                ]
            );
        }

        return ApiResponse::success(null, 'API client deleted successfully', 200);
    }

    #[OA\Post(
        path: '/api/user/api-clients/{id}/regenerate',
        summary: 'Regenerate API keys',
        description: 'Regenerate both public and private API keys for an existing API client.',
        tags: ['User - API Clients'],
        parameters: [
            new OA\Parameter(
                name: 'id',
                in: 'path',
                description: 'API client ID',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'API keys regenerated successfully',
                content: new OA\JsonContent(ref: '#/components/schemas/ApiClient')
            ),
            new OA\Response(response: 400, description: 'Bad request - Invalid authentication token or API client ID'),
            new OA\Response(response: 401, description: 'Unauthorized - User not authenticated'),
            new OA\Response(response: 403, description: 'Forbidden - Access denied to API client'),
            new OA\Response(response: 404, description: 'Not found - API client not found'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to regenerate API keys'),
        ]
    )]
    public function regenerateApiKeys(Request $request, int $id): Response
    {
        $user = AuthMiddleware::getCurrentUser($request);
        if ($user == null) {
            return ApiResponse::error('You are not allowed to access this resource!', 'INVALID_ACCOUNT_TOKEN', 400, []);
        }

        if ($id <= 0) {
            return ApiResponse::error('Invalid API client ID', 'INVALID_API_CLIENT_ID', 400);
        }

        // Check if the API client exists and belongs to the user
        $existingApiClient = ApiClient::getApiClientById($id);
        if (!$existingApiClient) {
            return ApiResponse::error('API client not found', 'API_CLIENT_NOT_FOUND', 404);
        }

        if ($existingApiClient['user_uuid'] !== $user['uuid']) {
            return ApiResponse::error('You are not allowed to access this API client', 'UNAUTHORIZED_ACCESS', 403);
        }

        // New key material is a new API key: it needs a confirmed browser session.
        $reauth = \App\Helpers\StepUpAuth::require($request, \App\Helpers\StepUpAuth::ACTION_API_KEY);
        if ($reauth !== null) {
            return $reauth;
        }

        // Generate new API keys
        $newPublicKey = $this->generateApiKey();
        $newPrivateKey = $this->generateApiKey();

        // Update the API client with new keys
        // New key material only signs in with the private key.
        $success = ApiClient::updateApiClient($id, [
            'public_key' => $newPublicKey,
            'private_key' => $newPrivateKey,
            'public_key_auth' => 0,
        ]);

        if (!$success) {
            return ApiResponse::error('Failed to regenerate API keys', 'API_KEYS_REGENERATION_FAILED', 500);
        }

        // Get the updated API client
        $updatedApiClient = ApiClient::getApiClientById($id);
        if (!$updatedApiClient) {
            return ApiResponse::error('API keys regenerated but failed to retrieve API client', 'API_CLIENT_RETRIEVAL_FAILED', 500);
        }

        // Log the activity
        Activity::createActivity([
            'user_uuid' => $user['uuid'],
            'name' => 'api_keys_regenerated',
            'context' => 'Regenerated API keys for: ' . $existingApiClient['name'],
            'ip_address' => CloudFlareRealIP::getRealIP(),
        ]);

        // Emit event
        global $eventManager;
        if (isset($eventManager) && $eventManager !== null) {
            $eventManager->emit(
                UserApiClientEvent::onUserApiClientUpdated(),
                [
                    'user_uuid' => $user['uuid'],
                    'api_client' => $updatedApiClient,
                    'action' => 'keys_regenerated',
                ]
            );
        }

        return ApiResponse::success($updatedApiClient, 'API keys regenerated successfully', 200);
    }

    #[OA\Get(
        path: '/api/user/api-clients/activities',
        summary: 'Get API client activities',
        description: 'Retrieve API client related activities for the authenticated user with pagination.',
        tags: ['User - API Clients'],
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
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'API client activities retrieved successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'activities', type: 'array', items: new OA\Items(ref: '#/components/schemas/ApiClientActivity')),
                        new OA\Property(property: 'pagination', ref: '#/components/schemas/ApiClientPagination'),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Invalid authentication token'),
            new OA\Response(response: 401, description: 'Unauthorized - User not authenticated'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to retrieve activities'),
        ]
    )]
    public function getApiClientActivities(Request $request): Response
    {
        $app = App::getInstance(true);
        $user = AuthMiddleware::getCurrentUser($request);
        if ($user == null) {
            return ApiResponse::error('You are not allowed to access this resource!', 'INVALID_ACCOUNT_TOKEN', 400, []);
        }

        $page = (int) $request->query->get('page', 1);
        $limit = (int) $request->query->get('limit', 10);

        if ($page < 1) {
            $page = 1;
        }
        if ($limit < 1) {
            $limit = 10;
        }
        if ($limit > 100) {
            $limit = 100;
        }

        // Get user's API client related activities
        $activities = Activity::getActivitiesByUser($user['uuid']);
        $apiClientActivities = array_filter($activities, function ($activity) use ($app) {
            if ($app->isDemoMode()) {
                $activity['ip_address'] = $app->getIPIntoFBIFormat();
            }

            return str_starts_with($activity['name'], 'api_client_') || str_starts_with($activity['name'], 'api_keys_');
        });

        // Apply pagination
        $total = count($apiClientActivities);
        $totalPages = ceil($total / $limit);
        $from = ($page - 1) * $limit;
        $to = min($from + $limit, $total);
        $paginatedActivities = array_slice($apiClientActivities, $from, $limit);

        return ApiResponse::success([
            'activities' => $paginatedActivities,
            'pagination' => [
                'current_page' => $page,
                'per_page' => $limit,
                'total_records' => $total,
                'total_pages' => $totalPages,
                'has_next' => $page < $totalPages,
                'has_prev' => $page > 1,
                'from' => $from + 1,
                'to' => $to,
            ],
        ], 'API client activities fetched successfully', 200);
    }

    #[OA\Post(
        path: '/api/user/api-clients/validate',
        summary: 'Validate API client',
        description: 'Validate an API client by public key. This endpoint does not require authentication and only reports whether the key belongs to a valid API client (`valid`); no owner data is returned (FP-19).',
        tags: ['User - API Clients'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/ApiClientValidationRequest')
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'API client validated successfully',
                content: new OA\JsonContent(ref: '#/components/schemas/ApiClientValidationResponse')
            ),
            new OA\Response(response: 400, description: 'Bad request - Missing or empty public key'),
            new OA\Response(response: 404, description: 'Not found - Invalid API client or user not found'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to validate API client'),
        ]
    )]
    public function validateApiClient(Request $request): Response
    {
        $data = json_decode($request->getContent(), true);
        if ($data == null || !isset($data['public_key']) || !is_string($data['public_key'])) {
            return ApiResponse::error('Public key is required', 'PUBLIC_KEY_REQUIRED', 400);
        }

        $publicKey = trim($data['public_key']);
        if (empty($publicKey)) {
            return ApiResponse::error('Public key cannot be empty', 'PUBLIC_KEY_EMPTY', 400);
        }

        // Find the API client by public key
        $apiClient = ApiClient::getApiClientByPublicKey($publicKey);
        if (!$apiClient) {
            // FP-19: this endpoint is reachable without authentication, so the
            // answer is reduced to a boolean. The status code (404) stays as it
            // was to not break external apps that only look at it.
            return ApiResponse::error('Invalid API client', 'INVALID_API_CLIENT', 404, [
                'valid' => false,
            ]);
        }

        // Get user information
        $user = User::getUserByUuid($apiClient['user_uuid']);
        if (!$user) {
            return ApiResponse::error('API client user not found', 'USER_NOT_FOUND', 404, [
                'valid' => false,
            ]);
        }

        // FP-19: no owner data (id/name/uuid/username/email) is returned any more.
        return ApiResponse::success([
            'valid' => true,
        ], 'API client validated successfully', 200);
    }

    #[OA\Post(
        path: '/api/user/api-clients/oauth2/device',
        summary: 'Start OAuth2 device authorization',
        description: 'Starts a serverless/device-code OAuth2 API consent grant that does not require a callback URL. The client polls /oauth2/device/token while the user visits the verification URI.',
        tags: ['User - API Clients'],
        responses: [
            new OA\Response(response: 200, description: 'Device authorization started'),
            new OA\Response(response: 400, description: 'Invalid request data'),
        ]
    )]
    public function oauth2DeviceStart(Request $request): Response
    {
        $data = RequestValidator::json($request, [
            'name' => 'required|string|max:191|single_line',
            'allowedips' => 'sometimes|nullable|string|max:' . IpAddressMatcher::MAX_ALLOWED_IPS_LENGTH,
            'alertCors' => ['sometimes', 'nullable', self::booleanLikeRule()],
            'appName' => 'sometimes|nullable|string|max:191|single_line',
            'appLogo' => 'sometimes|nullable|string|max:2048|single_line',
            'description' => 'sometimes|nullable|string|max:1000|no_control_chars',
        ], allowEmpty: true);
        if ($data instanceof Response) {
            return $data;
        }

        $normalized = $this->normalizeOAuth2DeviceRequest($data);
        if ($normalized instanceof Response) {
            return $normalized;
        }

        $requestToken = $this->generateOpaqueToken('fpoauthreq_');
        $deviceCode = $this->generateOpaqueToken('fpdev_');
        $userCode = $this->generateDeviceUserCode();
        if ($userCode === null) {
            return ApiResponse::error(
                'Failed to generate a unique user code',
                'OAUTH2_USER_CODE_GENERATION_FAILED',
                500
            );
        }

        $expiresAt = gmdate('Y-m-d H:i:s', time() + self::OAUTH2_DEVICE_EXPIRES_IN);
        $authorizationId = OAuth2ApiAuthorization::createAuthorization([
            'user_uuid' => null,
            'request_token' => $requestToken,
            'device_code' => $deviceCode,
            'user_code' => $userCode,
            'status' => 'pending',
            'request_name' => $normalized['name'],
            'request_description' => $normalized['description'],
            'app_name' => $normalized['app_name'],
            'app_logo' => $normalized['app_logo'],
            'callback_url' => null,
            'allowed_ips' => $normalized['allowed_ips'],
            'notify_foreign_ip' => $normalized['notify_foreign_ip'],
            'request_state' => null,
            'request_nonce' => 'device',
            'expires_at' => $expiresAt,
        ]);

        if ($authorizationId === false) {
            return ApiResponse::error(
                'Failed to initialize OAuth2 device authorization',
                'OAUTH2_DEVICE_INIT_FAILED',
                500
            );
        }

        $verificationUri = AppUrlHelper::baseUrl() . '/dashboard/account/oauth2/api/device';
        $verificationUriComplete = $verificationUri . '?user_code=' . rawurlencode($userCode);

        return ApiResponse::success([
            'device_code' => $deviceCode,
            'user_code' => $userCode,
            'verification_uri' => $verificationUri,
            'verification_uri_complete' => $verificationUriComplete,
            'expires_in' => self::OAUTH2_DEVICE_EXPIRES_IN,
            'interval' => self::OAUTH2_DEVICE_POLL_INTERVAL,
        ], 'OAuth2 device authorization started', 200);
    }

    #[OA\Post(
        path: '/api/user/api-clients/oauth2/device/token',
        summary: 'Poll OAuth2 device authorization',
        description: 'Polls a device authorization grant until the user approves or denies, or the grant expires.',
        tags: ['User - API Clients'],
        responses: [
            new OA\Response(response: 200, description: 'Credentials issued or pending status'),
            new OA\Response(response: 400, description: 'Invalid or denied device code'),
        ]
    )]
    public function oauth2DeviceToken(Request $request): Response
    {
        OAuth2ApiAuthorization::markExpiredPending();

        $data = json_decode($request->getContent(), true);
        if (!is_array($data) || !isset($data['device_code']) || !is_string($data['device_code'])) {
            return ApiResponse::error('device_code is required', 'DEVICE_CODE_REQUIRED', 400);
        }

        $deviceCode = trim($data['device_code']);
        if ($deviceCode === '') {
            return ApiResponse::error('device_code is required', 'DEVICE_CODE_REQUIRED', 400);
        }

        $authorization = OAuth2ApiAuthorization::getByDeviceCode($deviceCode);
        if ($authorization === null || ($authorization['request_nonce'] ?? '') !== 'device') {
            return ApiResponse::error('Invalid device code', 'INVALID_DEVICE_CODE', 400);
        }

        $pollKey = 'oauth2_device_last_poll:' . hash('sha256', $deviceCode);
        $lastPoll = Cache::get($pollKey);
        $now = time();
        if (is_numeric($lastPoll) && ($now - (int) $lastPoll) < self::OAUTH2_DEVICE_POLL_INTERVAL) {
            Cache::put($pollKey, $now, 1);

            return ApiResponse::error(
                'Polling too frequently',
                'slow_down',
                400,
                [
                    'error' => 'slow_down',
                    'interval' => self::OAUTH2_DEVICE_POLL_INTERVAL,
                ]
            );
        }
        Cache::put($pollKey, $now, 1);

        if ($authorization['status'] === 'expired' || ($authorization['status'] === 'pending' && strtotime((string) $authorization['expires_at']) < $now)) {
            if ($authorization['status'] === 'pending') {
                OAuth2ApiAuthorization::updateAuthorization((int) $authorization['id'], [
                    'status' => 'expired',
                ]);
            }

            return ApiResponse::error(
                'Device code has expired',
                'expired_token',
                400,
                ['error' => 'expired_token']
            );
        }

        if ($authorization['status'] === 'denied') {
            return ApiResponse::error(
                'The resource owner denied the request',
                'access_denied',
                400,
                ['error' => 'access_denied']
            );
        }

        if ($authorization['status'] === 'pending') {
            return ApiResponse::error(
                'Authorization pending',
                'authorization_pending',
                400,
                ['error' => 'authorization_pending']
            );
        }

        if ($authorization['status'] !== 'approved') {
            return ApiResponse::error('Invalid device authorization state', 'INVALID_DEVICE_STATE', 400);
        }

        if (!empty($authorization['used_at'])) {
            return ApiResponse::error(
                'Device code already used',
                'expired_token',
                400,
                ['error' => 'expired_token']
            );
        }

        $apiClient = ApiClient::getApiClientById((int) $authorization['api_client_id']);
        if ($apiClient === null) {
            return ApiResponse::error('Associated API client not found', 'API_CLIENT_NOT_FOUND', 404);
        }

        OAuth2ApiAuthorization::updateAuthorization((int) $authorization['id'], [
            'used_at' => gmdate('Y-m-d H:i:s'),
        ]);
        Cache::forget($pollKey);

        $issuedAt = $authorization['approved_at']
            ? gmdate('c', strtotime((string) $authorization['approved_at']))
            : gmdate('c');

        return ApiResponse::success([
            'token_type' => 'featherpanel_api_key',
            'public_key' => $apiClient['public_key'],
            'private_key' => $apiClient['private_key'],
            'authorization_code' => $authorization['auth_code'] ?: null,
            'issued_at' => $issuedAt,
        ], 'Device authorization completed', 200);
    }

    #[OA\Get(
        path: '/api/user/api-clients/oauth2/device/claim',
        summary: 'Claim OAuth2 device authorization',
        description: 'Binds a pending device authorization to the logged-in user and returns the consent payload.',
        tags: ['User - API Clients'],
        responses: [
            new OA\Response(response: 200, description: 'Device authorization claimed'),
            new OA\Response(response: 400, description: 'Invalid user code'),
            new OA\Response(response: 403, description: 'Feature disabled for account'),
        ]
    )]
    public function oauth2DeviceClaim(Request $request): Response
    {
        OAuth2ApiAuthorization::markExpiredPending();

        $user = AuthMiddleware::getCurrentUser($request);
        if ($user === null) {
            return ApiResponse::error('You are not allowed to access this resource!', 'INVALID_ACCOUNT_TOKEN', 400, []);
        }

        $allowCheck = $this->ensureApiKeyCreationAllowed($user);
        if ($allowCheck !== null) {
            return $allowCheck;
        }

        // Minting a new API key (full access) needs a confirmed browser session.
        $reauth = \App\Helpers\StepUpAuth::require($request, \App\Helpers\StepUpAuth::ACTION_API_KEY);
        if ($reauth !== null) {
            return $reauth;
        }

        $userCode = trim((string) $request->query->get('user_code', ''));
        if ($userCode === '') {
            return ApiResponse::error('user_code is required', 'USER_CODE_REQUIRED', 400);
        }

        $authorization = OAuth2ApiAuthorization::getByUserCode($userCode);
        if ($authorization === null || ($authorization['request_nonce'] ?? '') !== 'device') {
            return ApiResponse::error('Invalid user code', 'INVALID_USER_CODE', 400);
        }

        if ($authorization['status'] === 'expired' || ($authorization['status'] === 'pending' && strtotime((string) $authorization['expires_at']) < time())) {
            if ($authorization['status'] === 'pending') {
                OAuth2ApiAuthorization::updateAuthorization((int) $authorization['id'], [
                    'status' => 'expired',
                ]);
            }

            return ApiResponse::error('This device code has expired', 'expired_token', 400);
        }

        if ($authorization['status'] !== 'pending') {
            return ApiResponse::error('Authorization request is no longer pending', 'AUTHORIZATION_NOT_PENDING', 400);
        }

        if (!empty($authorization['user_uuid']) && $authorization['user_uuid'] !== $user['uuid']) {
            return ApiResponse::error(
                'This device code is already claimed by another account',
                'DEVICE_CODE_CLAIMED',
                403
            );
        }

        if (empty($authorization['user_uuid'])) {
            $claimed = OAuth2ApiAuthorization::updateAuthorization((int) $authorization['id'], [
                'user_uuid' => $user['uuid'],
            ]);
            if (!$claimed) {
                return ApiResponse::error('Failed to claim device authorization', 'DEVICE_CLAIM_FAILED', 500);
            }
            $authorization['user_uuid'] = $user['uuid'];
        }

        return ApiResponse::success([
            'request_token' => $authorization['request_token'],
            'request' => [
                'name' => $authorization['request_name'],
                'description' => $authorization['request_description'],
                'callbackurl' => null,
                'callback_origin' => null,
                'allowedips' => $authorization['allowed_ips'],
                'alertCors' => ($authorization['notify_foreign_ip'] ?? 'false') === 'true',
                'appName' => $authorization['app_name'],
                'appLogo' => $authorization['app_logo'],
                'mode' => 'device',
                'user_code' => OAuth2ApiAuthorization::formatUserCode((string) $authorization['user_code']),
            ],
        ], 'OAuth2 device authorization claimed', 200);
    }

    #[OA\Get(
        path: '/api/user/api-clients/oauth2/metadata',
        summary: 'Validate OAuth2 API consent request metadata',
        description: 'Validates OAuth2 request query parameters and returns normalized request metadata without creating a pending grant.',
        tags: ['User - API Clients'],
        responses: [
            new OA\Response(response: 200, description: 'Metadata validated successfully'),
            new OA\Response(response: 400, description: 'Invalid request data'),
            new OA\Response(response: 403, description: 'Feature disabled for account'),
        ]
    )]
    public function oauth2Metadata(Request $request): Response
    {
        $user = AuthMiddleware::getCurrentUser($request);
        if ($user === null) {
            return ApiResponse::error('You are not allowed to access this resource!', 'INVALID_ACCOUNT_TOKEN', 400, []);
        }

        $allowCheck = $this->ensureApiKeyCreationAllowed($user);
        if ($allowCheck !== null) {
            return $allowCheck;
        }

        $normalized = $this->normalizeOAuth2RequestQuery($request);
        if ($normalized instanceof Response) {
            return $normalized;
        }

        return ApiResponse::success([
            'request' => [
                'name' => $normalized['name'],
                'description' => $normalized['description'],
                'callbackurl' => $normalized['callback_url'],
                'callback_origin' => (string) parse_url($normalized['callback_url'], PHP_URL_HOST),
                'allowedips' => $normalized['allowed_ips'],
                'alertCors' => $normalized['notify_foreign_ip'] === 'true',
                'appName' => $normalized['app_name'],
                'appLogo' => $normalized['app_logo'],
                'mode' => $normalized['mode'],
            ],
        ], 'OAuth2 API metadata prepared', 200);
    }

    #[OA\Get(
        path: '/api/user/api-clients/oauth2/authorize',
        summary: 'Prepare OAuth2 API consent payload',
        description: 'Validates an OAuth2-style API key authorization request and returns a normalized payload for consent UI.',
        tags: ['User - API Clients'],
        responses: [
            new OA\Response(response: 200, description: 'Authorization payload prepared successfully'),
            new OA\Response(response: 400, description: 'Invalid request data'),
            new OA\Response(response: 403, description: 'Feature disabled for account'),
        ]
    )]
    public function oauth2Authorize(Request $request): Response
    {
        $user = AuthMiddleware::getCurrentUser($request);
        if ($user === null) {
            return ApiResponse::error('You are not allowed to access this resource!', 'INVALID_ACCOUNT_TOKEN', 400, []);
        }

        $allowCheck = $this->ensureApiKeyCreationAllowed($user);
        if ($allowCheck !== null) {
            return $allowCheck;
        }

        $normalized = $this->normalizeOAuth2RequestQuery($request);
        if ($normalized instanceof Response) {
            return $normalized;
        }

        $requestToken = $this->generateOpaqueToken('fpoauthreq_');
        $authorizationId = OAuth2ApiAuthorization::createAuthorization([
            'user_uuid' => $user['uuid'],
            'request_token' => $requestToken,
            'status' => 'pending',
            'request_name' => $normalized['name'],
            'request_description' => $normalized['description'],
            'app_name' => $normalized['app_name'],
            'app_logo' => $normalized['app_logo'],
            'callback_url' => $normalized['callback_url'],
            'allowed_ips' => $normalized['allowed_ips'],
            'notify_foreign_ip' => $normalized['notify_foreign_ip'],
            'request_state' => null,
            'request_nonce' => $normalized['mode'],
            'expires_at' => gmdate('Y-m-d H:i:s', time() + self::OAUTH2_REQUEST_EXPIRES_IN),
        ]);

        if ($authorizationId === false) {
            return ApiResponse::error(
                'Failed to initialize OAuth2 API authorization request',
                'OAUTH2_AUTHORIZATION_INIT_FAILED',
                500
            );
        }

        return ApiResponse::success([
            'request_token' => $requestToken,
            'request' => [
                'name' => $normalized['name'],
                'description' => $normalized['description'],
                'callbackurl' => $normalized['callback_url'],
                'callback_origin' => (string) parse_url($normalized['callback_url'], PHP_URL_HOST),
                'allowedips' => $normalized['allowed_ips'],
                'alertCors' => $normalized['notify_foreign_ip'] === 'true',
                'appName' => $normalized['app_name'],
                'appLogo' => $normalized['app_logo'],
                'mode' => $normalized['mode'],
            ],
        ], 'OAuth2 API authorization request prepared', 200);
    }

    #[OA\Post(
        path: '/api/user/api-clients/oauth2/authorize/approve',
        summary: 'Approve OAuth2 API authorization request',
        description: 'Approves a pending OAuth2 API authorization request, creates API credentials, and returns callback redirect URL.',
        tags: ['User - API Clients'],
        responses: [
            new OA\Response(response: 200, description: 'Authorization approved'),
            new OA\Response(response: 400, description: 'Invalid request token'),
            new OA\Response(response: 403, description: 'Unauthorized request'),
        ]
    )]
    public function oauth2Approve(Request $request): Response
    {
        $user = AuthMiddleware::getCurrentUser($request);
        if ($user === null) {
            return ApiResponse::error('You are not allowed to access this resource!', 'INVALID_ACCOUNT_TOKEN', 400, []);
        }
        $allowCheck = $this->ensureApiKeyCreationAllowed($user);
        if ($allowCheck !== null) {
            return $allowCheck;
        }

        // Minting a new API key (full access) needs a confirmed browser session.
        $reauth = \App\Helpers\StepUpAuth::require($request, \App\Helpers\StepUpAuth::ACTION_API_KEY);
        if ($reauth !== null) {
            return $reauth;
        }

        $data = json_decode($request->getContent(), true);
        if (!is_array($data) || !isset($data['request_token']) || !is_string($data['request_token'])) {
            return ApiResponse::error('request_token is required', 'REQUEST_TOKEN_REQUIRED', 400);
        }

        $authorization = OAuth2ApiAuthorization::getByRequestToken(trim($data['request_token']));
        if ($authorization === null) {
            return ApiResponse::error('Authorization request not found', 'AUTHORIZATION_REQUEST_NOT_FOUND', 404);
        }
        if ($authorization['user_uuid'] !== $user['uuid']) {
            return ApiResponse::error('You are not allowed to approve this request', 'UNAUTHORIZED_ACCESS', 403);
        }
        // Expiry only blocks pending requests; approved/denied results stay replayable.
        if ($authorization['status'] !== 'pending') {
            if ($authorization['status'] === 'approved') {
                $approvedApiClient = ApiClient::getApiClientById((int) $authorization['api_client_id']);
                if ($approvedApiClient !== null) {
                    $mode = $this->resolveOAuth2Mode($authorization);

                    return $this->buildApprovedResponse($mode, $authorization, $approvedApiClient);
                }
            }
            if ($authorization['status'] === 'denied') {
                $mode = $this->resolveOAuth2Mode($authorization);

                return $this->buildDeniedResponse($mode, $authorization, false);
            }

            return ApiResponse::error('Authorization request is no longer pending', 'AUTHORIZATION_NOT_PENDING', 400);
        }
        if ($this->oauth2RequestExpired($authorization)) {
            return ApiResponse::error('Authorization request has expired', 'AUTHORIZATION_REQUEST_EXPIRED', 400);
        }

        $publicKey = $this->generateApiKey();
        $privateKey = $this->generateApiKey();
        $clientId = ApiClient::createApiClient([
            'user_uuid' => $user['uuid'],
            'name' => (string) $authorization['request_name'],
            'public_key' => $publicKey,
            'private_key' => $privateKey,
            'description' => $authorization['request_description'] ?: null,
            'allowed_ips' => $authorization['allowed_ips'] ?: null,
            'notify_foreign_ip' => $authorization['notify_foreign_ip'] ?: 'false',
        ]);
        if ($clientId === false) {
            return ApiResponse::error('Failed to create API credentials', 'API_CLIENT_CREATION_FAILED', 500);
        }

        // Daemon clients approved through the OAuth2 device flow (e.g. the
        // FeatherWings setup wizard) sign in with the public key as Bearer
        // token, so mark the freshly minted key as public-key capable.
        if (ApiClient::updateApiClient($clientId, ['public_key_auth' => 1]) === false) {
            return ApiResponse::error('Failed to configure API credentials', 'API_CLIENT_CONFIG_FAILED', 500);
        }

        $authCode = $this->generateOpaqueToken('fpoauthcode_');
        OAuth2ApiAuthorization::updateAuthorization((int) $authorization['id'], [
            'status' => 'approved',
            'auth_code' => $authCode,
            'api_client_id' => $clientId,
            'approved_at' => gmdate('Y-m-d H:i:s'),
        ]);

        Activity::createActivity([
            'user_uuid' => $user['uuid'],
            'name' => 'api_client_oauth2_approved',
            'context' => 'Approved OAuth2 API authorization for app: ' . ($authorization['app_name'] ?: 'Unknown App'),
            'ip_address' => CloudFlareRealIP::getRealIP(),
        ]);

        $mode = $this->resolveOAuth2Mode($authorization);

        return $this->buildApprovedResponse($mode, $authorization, [
            'public_key' => $publicKey,
            'private_key' => $privateKey,
            'name' => (string) $authorization['request_name'],
            'app_name' => $authorization['app_name'],
            'api_client_id' => $clientId,
        ], $authCode);
    }

    #[OA\Post(
        path: '/api/user/api-clients/oauth2/authorize/deny',
        summary: 'Deny OAuth2 API authorization request',
        description: 'Denies a pending OAuth2 API authorization request and returns callback redirect URL with access_denied error.',
        tags: ['User - API Clients'],
        responses: [
            new OA\Response(response: 200, description: 'Authorization denied'),
            new OA\Response(response: 400, description: 'Invalid request token'),
            new OA\Response(response: 403, description: 'Unauthorized request'),
        ]
    )]
    public function oauth2Deny(Request $request): Response
    {
        $user = AuthMiddleware::getCurrentUser($request);
        if ($user === null) {
            return ApiResponse::error('You are not allowed to access this resource!', 'INVALID_ACCOUNT_TOKEN', 400, []);
        }

        $data = json_decode($request->getContent(), true);
        if (!is_array($data) || !isset($data['request_token']) || !is_string($data['request_token'])) {
            return ApiResponse::error('request_token is required', 'REQUEST_TOKEN_REQUIRED', 400);
        }

        $authorization = OAuth2ApiAuthorization::getByRequestToken(trim($data['request_token']));
        if ($authorization === null) {
            return ApiResponse::error('Authorization request not found', 'AUTHORIZATION_REQUEST_NOT_FOUND', 404);
        }
        if ($authorization['user_uuid'] !== $user['uuid']) {
            return ApiResponse::error('You are not allowed to deny this request', 'UNAUTHORIZED_ACCESS', 403);
        }
        // Expiry only blocks pending requests; approved/denied results stay replayable.
        if ($authorization['status'] !== 'pending') {
            $mode = $this->resolveOAuth2Mode($authorization);
            if ($authorization['status'] === 'denied') {
                return $this->buildDeniedResponse($mode, $authorization, false);
            }
            if ($authorization['status'] === 'approved') {
                $approvedApiClient = ApiClient::getApiClientById((int) $authorization['api_client_id']);
                if ($approvedApiClient !== null) {
                    // Replaying an approved result hands out the key again.
                    $reauth = \App\Helpers\StepUpAuth::require($request, \App\Helpers\StepUpAuth::ACTION_API_KEY);
                    if ($reauth !== null) {
                        return $reauth;
                    }

                    return $this->buildApprovedResponse($mode, $authorization, $approvedApiClient);
                }
            }

            return ApiResponse::error('Authorization request is no longer pending', 'AUTHORIZATION_NOT_PENDING', 400);
        }
        if ($this->oauth2RequestExpired($authorization)) {
            return ApiResponse::error('Authorization request has expired', 'AUTHORIZATION_REQUEST_EXPIRED', 400);
        }

        OAuth2ApiAuthorization::updateAuthorization((int) $authorization['id'], [
            'status' => 'denied',
            'used_at' => gmdate('Y-m-d H:i:s'),
        ]);

        Activity::createActivity([
            'user_uuid' => $user['uuid'],
            'name' => 'api_client_oauth2_denied',
            'context' => 'Denied OAuth2 API authorization for app: ' . ($authorization['app_name'] ?: 'Unknown App'),
            'ip_address' => CloudFlareRealIP::getRealIP(),
        ]);

        $mode = $this->resolveOAuth2Mode($authorization);

        return $this->buildDeniedResponse($mode, $authorization);
    }

    #[OA\Post(
        path: '/api/user/api-clients/oauth2/token',
        summary: 'Exchange OAuth2 authorization code',
        description: 'Returns stored OAuth2 authorization metadata for approved requests. Use only for server-to-server integrations.',
        tags: ['User - API Clients'],
        responses: [
            new OA\Response(response: 200, description: 'Token exchanged'),
            new OA\Response(response: 400, description: 'Invalid code'),
        ]
    )]
    public function oauth2Token(Request $request): Response
    {
        $data = json_decode($request->getContent(), true);
        if (!is_array($data) || !isset($data['code']) || !is_string($data['code'])) {
            return ApiResponse::error('code is required', 'AUTHORIZATION_CODE_REQUIRED', 400);
        }
        $authorization = OAuth2ApiAuthorization::getByAuthCode(trim($data['code']));
        if ($authorization === null || $authorization['status'] !== 'approved') {
            return ApiResponse::error('Invalid or expired authorization code', 'INVALID_AUTHORIZATION_CODE', 400);
        }
        if (!empty($authorization['used_at'])) {
            return ApiResponse::error('Authorization code already used', 'AUTHORIZATION_CODE_USED', 400);
        }

        $apiClient = ApiClient::getApiClientById((int) $authorization['api_client_id']);
        if ($apiClient === null) {
            return ApiResponse::error('Associated API client not found', 'API_CLIENT_NOT_FOUND', 404);
        }

        OAuth2ApiAuthorization::updateAuthorization((int) $authorization['id'], [
            'used_at' => gmdate('Y-m-d H:i:s'),
        ]);

        return ApiResponse::success([
            'token_type' => 'featherpanel_api_key',
            'public_key' => $apiClient['public_key'],
            'private_key' => $apiClient['private_key'],
        ], 'Authorization code exchanged', 200);
    }

    #[OA\Get(
        path: '/api/user/api-clients/permissions',
        summary: 'Permissions grantable to an API key',
        description: 'Categorized list of the permission nodes the current user may put on a scoped API key (API keys v2). Area permissions (apikey.*) open the user\'s own account and server APIs; panel nodes are limited to what the user\'s role holds.',
        tags: ['User - API Clients'],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Grantable permissions',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'categories', type: 'array', items: new OA\Items(type: 'object')),
                        new OA\Property(property: 'area_permissions', type: 'array', items: new OA\Items(type: 'string')),
                        new OA\Property(property: 'read_only_preset', type: 'array', items: new OA\Items(type: 'string')),
                        new OA\Property(property: 'is_root', type: 'boolean'),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Invalid authentication token'),
        ]
    )]
    public function getGrantablePermissions(Request $request): Response
    {
        $user = AuthMiddleware::getCurrentUser($request);
        if ($user == null) {
            return ApiResponse::error('You are not allowed to access this resource!', 'INVALID_ACCOUNT_TOKEN', 400, []);
        }

        $roleNodes = PermissionHelper::getPermissionNodesForRole((int) ($user['role_id'] ?? 0));
        $grantable = ApiKeyPermissions::grantable($roleNodes, $this->callerKeyPermissions($user));
        $readOnly = [];
        foreach (array_keys($grantable) as $node) {
            if (
                $node === ApiKeyPermissions::AREA_ACCOUNT_READ || $node === ApiKeyPermissions::AREA_SERVERS_READ
                || preg_match('/\.(view|list|read)$/', $node) === 1
            ) {
                $readOnly[] = $node;
            }
        }

        return ApiResponse::success([
            'categories' => ApiKeyPermissions::categorize($grantable),
            'area_permissions' => array_values(array_filter(
                ApiKeyPermissions::areaPermissions(),
                static fn (string $node): bool => isset($grantable[$node])
            )),
            'read_only_preset' => $readOnly,
            'is_root' => in_array(Permissions::ADMIN_ROOT, $roleNodes, true),
        ], 'Grantable API key permissions fetched successfully', 200);
    }

    /** Overridable in tests. */
    protected function createCallbackClient(): Client
    {
        return new Client();
    }

    /**
     * Personal API keys (including the ones used for MCP) follow the panel-wide
     * `user_allow_api_keys_create` setting. When an admin turns that off, the
     * dedicated `user.api_keys.create` permission still allows it for a role.
     * `admin.api.bypass_restrictions` only lifts rate limits and is not used here;
     * what a key can do on admin routes is still limited by the owner's permissions.
     */
    private function ensureApiKeyCreationAllowed(array $user): ?Response
    {
        $app = App::getInstance(true);
        $config = $app->getConfig();
        $allowApiKeysCreate = $config->getSetting(ConfigInterface::USER_ALLOW_API_KEYS_CREATE, 'true') === 'true';
        if (!$allowApiKeysCreate && !PermissionHelper::hasPermission($user['uuid'], Permissions::USER_API_KEYS_CREATE, $user)) {
            return ApiResponse::error('You are not allowed to create API keys!', 'API_KEY_CREATION_NOT_ALLOWED', 403, []);
        }

        return null;
    }

    private function normalizeOAuth2RequestQuery(Request $request): array | Response
    {
        $name = trim((string) $request->query->get('name', ''));
        $callbackUrl = trim((string) $request->query->get('callbackurl', ''));
        $allowedIpsInput = (string) $request->query->get('allowedips', '');
        $alertCorsInput = (string) $request->query->get('alertCors', 'false');
        $appName = trim((string) $request->query->get('appName', ''));
        $appLogo = trim((string) $request->query->get('appLogo', ''));
        $description = trim((string) $request->query->get('description', ''));
        $mode = trim((string) $request->query->get('mode', 'user'));

        if ($name === '' || $callbackUrl === '') {
            return ApiResponse::error('Missing required query parameters: name and callbackurl', 'MISSING_REQUIRED_FIELDS', 400);
        }
        if (strlen($name) > self::OAUTH2_MAX_NAME_LENGTH) {
            return ApiResponse::error('name is too long', 'INVALID_NAME_LENGTH', 400);
        }
        if ($appName !== '' && strlen($appName) > self::OAUTH2_MAX_APP_NAME_LENGTH) {
            return ApiResponse::error('appName is too long', 'INVALID_APP_NAME_LENGTH', 400);
        }
        if ($mode === 'device') {
            return ApiResponse::error(
                'Use POST /api/user/api-clients/oauth2/device for serverless/device authorization',
                'USE_DEVICE_ENDPOINT',
                400
            );
        }
        if (!in_array($mode, ['user', 'server'], true)) {
            return ApiResponse::error('mode must be user or server', 'INVALID_MODE', 400);
        }

        $validatedCallbackUrl = $this->validateCallbackUrl($callbackUrl, $mode);
        if ($validatedCallbackUrl === null) {
            return ApiResponse::error('Invalid callbackurl', 'INVALID_CALLBACK_URL', 400);
        }
        if ($appLogo !== '' && filter_var($appLogo, FILTER_VALIDATE_URL) === false) {
            return ApiResponse::error('appLogo must be a valid URL', 'INVALID_APP_LOGO_URL', 400);
        }

        $allowedErr = IpAddressMatcher::validateAllowedIpsInput($allowedIpsInput);
        if ($allowedErr !== null) {
            return ApiResponse::error($allowedErr, 'INVALID_ALLOWED_IPS', 400);
        }
        $normalizedAllowedIps = IpAddressMatcher::normalizeAllowedIpsInput($allowedIpsInput);
        $allowedIps = $normalizedAllowedIps === '' ? null : $normalizedAllowedIps;
        $notifyForeignIp = $this->normalizeNotifyForeignIpFlag($alertCorsInput === 'true', $allowedIps !== null);

        return [
            'name' => $name,
            'callback_url' => $validatedCallbackUrl,
            'allowed_ips' => $allowedIps,
            'notify_foreign_ip' => $notifyForeignIp,
            'app_name' => $appName !== '' ? $appName : null,
            'app_logo' => $appLogo !== '' ? $appLogo : null,
            'description' => $description !== '' ? $description : null,
            'mode' => $mode,
        ];
    }

    private function validateCallbackUrl(string $url, string $mode = 'user'): ?string
    {
        if ($url === '' || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return null;
        }
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($scheme === '') {
            return null;
        }

        // Explicitly reject dangerous URI schemes.
        if (in_array($scheme, ['javascript', 'data', 'file', 'vbscript'], true)) {
            return null;
        }

        // Ensure scheme looks like a valid URI scheme token.
        if (!preg_match('/^[a-z][a-z0-9+.-]*$/', $scheme)) {
            return null;
        }

        // Server mode makes the panel itself POST the freshly issued credentials
        // to this URL, so it must not become an SSRF primitive: https only (no
        // custom app schemes) and the host has to resolve to public addresses.
        if ($mode === 'server' && ($scheme !== 'https' || !\App\Helpers\SafeUrlFetcher::isAllowedUrl($url))) {
            return null;
        }

        // For web callbacks, keep strict safety checks.
        if (in_array($scheme, ['https', 'http'], true)) {
            if ($host === '') {
                return null;
            }
            if ($scheme === 'http' && !in_array($host, ['localhost', '127.0.0.1'], true)) {
                // User/browser mode keeps strict web redirect protections.
                return null;
            }
        } else {
            // Custom app schemes (e.g. client://, myapp://) are allowed for desktop/mobile apps.
            if (trim((string) ($parts['path'] ?? '')) === '' && $host === '') {
                return null;
            }
        }

        if (($parts['user'] ?? '') !== '' || ($parts['pass'] ?? '') !== '') {
            return null;
        }

        return $url;
    }

    private function buildCallbackFragmentRedirect(string $callbackUrl, array $params): string
    {
        $fragmentData = [];
        foreach ($params as $key => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            $fragmentData[$key] = (string) $value;
        }
        $fragment = http_build_query($fragmentData);
        $base = explode('#', $callbackUrl, 2)[0];

        return $base . '#' . $fragment;
    }

    private function generateOpaqueToken(string $prefix): string
    {
        return $prefix . bin2hex(random_bytes(32));
    }

    /**
     * Whether a stored OAuth2 authorization request has passed its expiry.
     */
    private function oauth2RequestExpired(array $authorization): bool
    {
        $expiresAt = $authorization['expires_at'] ?? null;
        if (!is_string($expiresAt) || $expiresAt === '') {
            return false;
        }

        $timestamp = strtotime($expiresAt);

        return $timestamp !== false && $timestamp < time();
    }

    private function resolveOAuth2Mode(array $authorization): string
    {
        $mode = (string) ($authorization['request_nonce'] ?? 'user');
        if (in_array($mode, ['user', 'server', 'device'], true)) {
            return $mode;
        }

        return 'user';
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array{name: string, allowed_ips: ?string, notify_foreign_ip: string, app_name: ?string, app_logo: ?string, description: ?string}|Response
     */
    private function normalizeOAuth2DeviceRequest(array $data): array | Response
    {
        foreach (['name', 'allowedips', 'alertCors', 'appName', 'appLogo', 'description'] as $field) {
            if (isset($data[$field]) && !is_scalar($data[$field])) {
                return ApiResponse::error("Field {$field} must be a string", 'INVALID_DATA_TYPE', 400);
            }
        }

        $name = trim((string) ($data['name'] ?? ''));
        $allowedIpsInput = (string) ($data['allowedips'] ?? '');
        $alertCorsInput = (string) ($data['alertCors'] ?? 'false');
        $appName = trim((string) ($data['appName'] ?? ''));
        $appLogo = trim((string) ($data['appLogo'] ?? ''));
        $description = trim((string) ($data['description'] ?? ''));

        if ($name === '') {
            return ApiResponse::error('Missing required field: name', 'MISSING_REQUIRED_FIELDS', 400);
        }
        if (strlen($name) > self::OAUTH2_MAX_NAME_LENGTH) {
            return ApiResponse::error('name is too long', 'INVALID_NAME_LENGTH', 400);
        }
        if ($appName !== '' && strlen($appName) > self::OAUTH2_MAX_APP_NAME_LENGTH) {
            return ApiResponse::error('appName is too long', 'INVALID_APP_NAME_LENGTH', 400);
        }
        if ($appLogo !== '' && filter_var($appLogo, FILTER_VALIDATE_URL) === false) {
            return ApiResponse::error('appLogo must be a valid URL', 'INVALID_APP_LOGO_URL', 400);
        }

        $allowedErr = IpAddressMatcher::validateAllowedIpsInput($allowedIpsInput);
        if ($allowedErr !== null) {
            return ApiResponse::error($allowedErr, 'INVALID_ALLOWED_IPS', 400);
        }
        $normalizedAllowedIps = IpAddressMatcher::normalizeAllowedIpsInput($allowedIpsInput);
        $allowedIps = $normalizedAllowedIps === '' ? null : $normalizedAllowedIps;
        $notifyForeignIp = $this->normalizeNotifyForeignIpFlag($alertCorsInput === 'true', $allowedIps !== null);

        return [
            'name' => $name,
            'allowed_ips' => $allowedIps,
            'notify_foreign_ip' => $notifyForeignIp,
            'app_name' => $appName !== '' ? $appName : null,
            'app_logo' => $appLogo !== '' ? $appLogo : null,
            'description' => $description !== '' ? $description : null,
        ];
    }

    private function generateDeviceUserCode(): ?string
    {
        $alphabet = self::OAUTH2_DEVICE_USER_CODE_ALPHABET;
        $alphabetLength = strlen($alphabet);

        for ($attempt = 0; $attempt < 20; ++$attempt) {
            $raw = '';
            for ($i = 0; $i < 8; ++$i) {
                $raw .= $alphabet[random_int(0, $alphabetLength - 1)];
            }
            $formatted = OAuth2ApiAuthorization::formatUserCode($raw);
            if (OAuth2ApiAuthorization::getByUserCode($formatted) === null) {
                return $formatted;
            }
        }

        return null;
    }

    private function buildApprovedResponse(
        string $mode,
        array $authorization,
        array $apiClientData,
        ?string $authCode = null,
    ): Response {
        $publicKey = (string) ($apiClientData['public_key'] ?? '');
        $privateKey = (string) ($apiClientData['private_key'] ?? '');
        $issuedAt = $authorization['approved_at'] ? gmdate('c', strtotime((string) $authorization['approved_at'])) : gmdate('c');
        $code = $authCode ?? ($authorization['auth_code'] ?: null);

        if ($mode === 'server') {
            $callbackDelivery = $this->deliverServerModeCallback((string) $authorization['callback_url'], [
                'success' => true,
                'token_type' => 'featherpanel_api_key',
                'public_key' => $publicKey,
                'private_key' => $privateKey,
                'authorization_code' => $code,
                'issued_at' => $issuedAt,
                'app_name' => $authorization['app_name'] ?: null,
                'request_name' => $authorization['request_name'] ?: null,
            ]);

            if (!$callbackDelivery['ok']) {
                return ApiResponse::error(
                    'Authorized but failed to deliver credentials to callback endpoint',
                    'SERVER_CALLBACK_DELIVERY_FAILED',
                    502,
                    [
                        'mode' => 'server',
                        'delivery' => $callbackDelivery,
                    ],
                );
            }

            return ApiResponse::success([
                'mode' => 'server',
                'authorized' => true,
                'delivery' => $callbackDelivery,
            ], 'App authorized and credentials delivered to callback endpoint', 200);
        }

        if ($mode === 'device') {
            return ApiResponse::success([
                'mode' => 'device',
                'authorized' => true,
                'token_type' => 'featherpanel_api_key',
                'public_key' => $publicKey,
                'private_key' => $privateKey,
                'authorization_code' => $code,
                'issued_at' => $issuedAt,
            ], 'OAuth2 device authorization approved', 200);
        }

        $redirectUrl = $this->buildCallbackFragmentRedirect((string) $authorization['callback_url'], [
            'public_key' => $publicKey,
            'private_key' => $privateKey,
            'token_type' => 'featherpanel_api_key',
            'issued_at' => $issuedAt,
            'authorization_code' => $code,
        ]);

        return ApiResponse::success([
            'mode' => 'user',
            'redirect_url' => $redirectUrl,
        ], 'OAuth2 API authorization approved', 200);
    }

    /**
     * @param bool $notifyCallback false when replaying an already denied request, so the
     *                             server-mode callback is not sent again
     */
    private function buildDeniedResponse(string $mode, array $authorization, bool $notifyCallback = true): Response
    {
        if ($mode === 'server') {
            if (!$notifyCallback) {
                return ApiResponse::success([
                    'mode' => 'server',
                    'authorized' => false,
                ], 'Request was already denied', 200);
            }

            $callbackDelivery = $this->deliverServerModeCallback((string) $authorization['callback_url'], [
                'success' => false,
                'error' => 'access_denied',
                'error_description' => 'The resource owner denied the request',
                'app_name' => $authorization['app_name'] ?: null,
                'request_name' => $authorization['request_name'] ?: null,
            ]);
            if (!$callbackDelivery['ok']) {
                return ApiResponse::error(
                    'Denied request but failed to notify callback endpoint',
                    'SERVER_CALLBACK_DELIVERY_FAILED',
                    502,
                    [
                        'mode' => 'server',
                        'delivery' => $callbackDelivery,
                    ],
                );
            }

            return ApiResponse::success([
                'mode' => 'server',
                'authorized' => false,
                'delivery' => $callbackDelivery,
            ], 'Request denied and callback notified', 200);
        }

        if ($mode === 'device') {
            return ApiResponse::success([
                'mode' => 'device',
                'authorized' => false,
                'error' => 'access_denied',
                'error_description' => 'The resource owner denied the request',
            ], 'OAuth2 device authorization denied', 200);
        }

        $redirectUrl = $this->buildCallbackFragmentRedirect((string) $authorization['callback_url'], [
            'error' => 'access_denied',
            'error_description' => 'The resource owner denied the request',
        ]);

        return ApiResponse::success([
            'mode' => 'user',
            'redirect_url' => $redirectUrl,
        ], 'OAuth2 API authorization denied', 200);
    }

    /**
     * POST a server-mode result to the callback URL. The host is checked again here and the
     * connection is pinned to the checked addresses, redirects are not followed, and the
     * response body is discarded: the caller only learns the status code.
     *
     * @return array{ok: bool, status_code: int|null, body: null, error: string|null}
     */
    private function deliverServerModeCallback(string $callbackUrl, array $payload): array
    {
        $failed = static fn (?int $statusCode, string $error): array => [
            'ok' => false,
            'status_code' => $statusCode,
            'body' => null,
            'error' => $error,
        ];

        if (strtolower((string) parse_url($callbackUrl, PHP_URL_SCHEME)) !== 'https') {
            return $failed(null, 'Callback URL must use HTTPS');
        }
        // Never allow private targets here, whatever the admin webhook setting says.
        [$pin] = WebhookSender::pin($callbackUrl, false);
        if ($pin === null) {
            return $failed(null, 'Callback URL is not allowed');
        }

        try {
            // Do not set 'stream' here: Guzzle then uses the PHP stream handler, which
            // ignores the cURL options and with them the pinned addresses.
            $response = $this->createCallbackClient()->request('POST', $callbackUrl, $pin + [
                'timeout' => 15,
                'connect_timeout' => 5,
                'http_errors' => false,
                'allow_redirects' => false,
                'protocols' => ['https'],
                'verify' => true,
                'sink' => FnStream::decorate(Utils::streamFor(''), [
                    'write' => static fn (string $chunk): int => strlen($chunk),
                ]),
                'headers' => [
                    'Content-Type' => 'application/json',
                    'Accept' => 'application/json, text/plain, */*',
                ],
                'json' => $payload,
            ]);
        } catch (GuzzleException $e) {
            App::getInstance(true)->getLogger()->warning('OAuth2 server callback failed: ' . $e->getMessage());

            return $failed(null, 'Failed to contact callback endpoint');
        }

        $statusCode = $response->getStatusCode();
        if ($statusCode < 200 || $statusCode >= 300) {
            return $failed($statusCode, 'Callback endpoint responded with non-2xx status');
        }

        return ['ok' => true, 'status_code' => $statusCode, 'body' => null, 'error' => null];
    }

    /**
     * Generate a secure API key.
     */
    private function generateApiKey(): string
    {
        return 'fp_' . bin2hex(random_bytes(32));
    }

    /**
     * Body rules shared by API key create (POST) and update (PUT/PATCH).
     *
     * allowed_ips may be a string or a list of strings and public_key_auth may be any
     * "off" value, so their exact checks stay in the controller (with their own codes).
     *
     * @return array<string, mixed>
     */
    private function apiClientRules(bool $creating): array
    {
        return [
            'name' => ($creating ? 'required' : 'sometimes|filled') . '|string|max:191|single_line',
            'description' => 'sometimes|nullable|string|max:1000|no_control_chars',
            'allowed_ips' => 'sometimes|nullable|max:' . IpAddressMatcher::MAX_ALLOWED_IPS_LENGTH,
            'allowed_ips.*' => 'string|max:255',
            'notify_foreign_ip' => ['sometimes', 'nullable', self::booleanLikeRule()],
            'public_key_auth' => 'sometimes',
            'panel_permissions' => 'sometimes|nullable|array|max:' . (ApiKeyPermissions::MAX_PERMISSIONS * 2),
            'panel_permissions.*' => 'string|max:191',
            'permissions' => 'sometimes|nullable',
            'expires_at' => 'sometimes|nullable|string|max:64',
        ];
    }

    /**
     * Calagopus permission buckets: a list of nodes or a CSV string each.
     *
     * @return array<string, mixed>
     */
    private function calagopusPermissionRules(): array
    {
        $rules = [];
        foreach (['admin', 'user', 'server'] as $bucket) {
            $rules[$bucket . '_permissions'] = 'sometimes|nullable|max:20000';
            $rules[$bucket . '_permissions.*'] = 'string|max:191';
        }

        return $rules;
    }

    /**
     * Accepts true/false, 1/0 and their string forms (the flags below read them leniently).
     */
    private static function booleanLikeRule(): \Closure
    {
        return static function (string $attribute, mixed $value, \Closure $fail): void {
            if (!in_array($value, [true, false, 1, 0, '1', '0', 'true', 'false'], true)) {
                $fail("The {$attribute} field must be true or false.");
            }
        };
    }

    private function normalizeNotifyForeignIpFlag(mixed $value, bool $hasAllowedIps): string
    {
        if (!$hasAllowedIps) {
            return 'false';
        }
        if ($value === true || $value === 1 || $value === '1' || $value === 'true') {
            return 'true';
        }

        return 'false';
    }

    /**
     * @return array{admin:list<string>,user:list<string>,server:list<string>}|Response
     */
    private function normalizeCalagopusPermissions(array $data, Request $request): array | Response
    {
        $result = [];
        foreach (['admin', 'user', 'server'] as $bucket) {
            $field = $bucket . '_permissions';
            $value = $data[$field] ?? $request->query->all()[$field] ?? [];
            if (is_string($value)) {
                $value = $value === '' ? [] : explode(',', $value);
            }
            if (!is_array($value)) {
                return ApiResponse::error($field . ' must be an array or CSV string', 'INVALID_PERMISSIONS', 400);
            }

            $normalized = [];
            foreach ($value as $permission) {
                if (!is_string($permission)) {
                    return ApiResponse::error($field . ' contains an invalid permission', 'INVALID_PERMISSIONS', 400);
                }
                $permission = trim($permission);
                if ($permission === '') {
                    continue;
                }
                if (strlen($permission) > 191 || preg_match('/^[a-z0-9*._-]+$/i', $permission) !== 1) {
                    return ApiResponse::error('Invalid permission: ' . $permission, 'INVALID_PERMISSIONS', 400);
                }
                $normalized[] = $permission;
            }
            $result[$bucket] = array_values(array_unique($normalized));
        }

        return $result;
    }

    /**
     * Restrict persisted Calagopus scopes to permissions the authenticated user can actually exercise.
     *
     * @param array{admin:list<string>,user:list<string>,server:list<string>} $permissions
     * @param array<string, mixed> $user
     *
     * @return array{admin:list<string>,user:list<string>,server:list<string>}
     */
    private function intersectCalagopusPermissionsWithUser(array $permissions, array $user): array
    {
        $nodes = PermissionHelper::getPermissionNodesForRole((int) ($user['role_id'] ?? 0));
        $isRoot = in_array(Permissions::ADMIN_ROOT, $nodes, true);

        $permissions['admin'] = array_values(array_filter(
            $permissions['admin'],
            fn (string $scope): bool => $this->userMayGrantCalagopusAdminScope($user, $scope, $isRoot)
        ));

        // Authenticated users may grant user/server scopes for their own resources; wildcards
        // still require root so a key cannot outrank the caller's panel role.
        if (!$isRoot) {
            foreach (['user', 'server'] as $bucket) {
                $permissions[$bucket] = array_values(array_filter(
                    $permissions[$bucket],
                    static fn (string $scope): bool => $scope !== '*'
                ));
            }
        }

        return $permissions;
    }

    private function userMayGrantCalagopusAdminScope(array $user, string $scope, bool $isRoot): bool
    {
        if ($isRoot) {
            return true;
        }
        if ($scope === '*') {
            return false;
        }

        $mapped = match ($scope) {
            'servers.read' => Permissions::ADMIN_SERVERS_VIEW,
            default => null,
        };
        if ($mapped === null) {
            return false;
        }

        return PermissionHelper::hasPermission($user['uuid'], $mapped, $user);
    }

    /**
     * Add the API keys v2 view fields to a stored row (additive; existing fields stay).
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function presentApiClient(array $row): array
    {
        $permissions = ApiKeyPermissions::decode($row['panel_permissions'] ?? null);
        $row['panel_permissions'] = $permissions;
        $row['key_mode'] = $permissions === null ? 'full' : 'scoped';
        $row['permission_count'] = $permissions === null ? null : count($permissions);
        $public = (string) ($row['public_key'] ?? '');
        $row['public_key_preview'] = $public === '' ? '' : substr($public, 0, 11);
        $row['expires_at'] = $row['expires_at'] ?? null;
        $row['is_expired'] = ApiKeyPermissions::isExpired($row['expires_at']);
        $row['last_used_at'] = $row['last_used_at'] ?? null;
        $row['last_used_ip'] = $row['last_used_ip'] ?? null;
        unset($row['private_key_hash']);

        return $row;
    }

    /**
     * The v2 permission list of a request body: "panel_permissions" (list or null), or
     * "permissions" when it is a list. "permissions" as a string/object is the stored
     * Calagopus scope column echoed back by older clients and is ignored, as before.
     *
     * @param array<string, mixed> $data
     *
     * @return array{present: bool, value: mixed}
     */
    private function requestedPanelPermissions(array $data): array
    {
        if (array_key_exists('panel_permissions', $data)) {
            return ['present' => true, 'value' => $data['panel_permissions']];
        }
        if (isset($data['permissions']) && is_array($data['permissions']) && array_is_list($data['permissions'])) {
            return ['present' => true, 'value' => $data['permissions']];
        }

        return ['present' => false, 'value' => null];
    }

    /**
     * Validate a requested list against the known nodes and what the caller may grant.
     *
     * @param array<string, mixed> $user
     *
     * @return list<string>|Response
     */
    private function validatePanelPermissions(mixed $requested, array $user): array | Response
    {
        $roleNodes = PermissionHelper::getPermissionNodesForRole((int) ($user['role_id'] ?? 0));
        $result = ApiKeyPermissions::validateRequested(
            $requested,
            ApiKeyPermissions::grantable($roleNodes, $this->callerKeyPermissions($user)),
            ApiKeyPermissions::catalog($roleNodes)
        );
        if (!$result['ok']) {
            return ApiResponse::error($result['message'], $result['code'], $result['status'], ['invalid_permissions' => $result['invalid']]);
        }

        return $result['permissions'];
    }

    /**
     * The permission list of the scoped key making this request, if any: such a key can
     * never hand out more than it holds itself.
     *
     * @param array<string, mixed> $user
     *
     * @return list<string>|null
     */
    private function callerKeyPermissions(array $user): ?array
    {
        $restriction = PermissionHelper::apiKeyRestriction();
        if ($restriction === null || $restriction['uuid'] !== (string) ($user['uuid'] ?? '')) {
            return null;
        }

        return $restriction['permissions'];
    }

    /**
     * allowed_ips may also be sent as a list of IPs/CIDRs (API keys v2). Returns false
     * when the list holds anything but strings.
     */
    private function allowedIpsListToString(array $list): string | false
    {
        $items = [];
        foreach ($list as $item) {
            if (!is_string($item)) {
                return false;
            }
            $item = trim($item);
            if ($item !== '') {
                $items[] = $item;
            }
        }

        return implode("\n", $items);
    }
}
