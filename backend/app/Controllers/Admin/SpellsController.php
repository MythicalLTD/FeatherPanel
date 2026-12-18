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

use App\App;
use App\Chat\Realm;
use App\Chat\Spell;
use App\Chat\Activity;
use App\Chat\SpellVariable;
use App\Helpers\ApiResponse;
use OpenApi\Attributes as OA;
use App\Config\ConfigInterface;
use App\Helpers\SafeUrlFetcher;
use App\CloudFlare\CloudFlareRealIP;
use App\Services\Server\CrashPolicy;
use App\Services\Spells\EggImportParser;
use App\Plugins\Events\Events\SpellsEvent;
use App\Services\Spells\EggImportException;
use App\Services\Spells\SpellVersionService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

#[OA\Schema(
    schema: 'Spell',
    type: 'object',
    properties: [
        new OA\Property(property: 'id', type: 'integer', description: 'Spell ID'),
        new OA\Property(property: 'uuid', type: 'string', description: 'Spell UUID'),
        new OA\Property(property: 'realm_id', type: 'integer', description: 'Realm ID'),
        new OA\Property(property: 'author', type: 'string', description: 'Spell author'),
        new OA\Property(property: 'name', type: 'string', description: 'Spell name'),
        new OA\Property(property: 'description', type: 'string', nullable: true, description: 'Spell description'),
        new OA\Property(property: 'features', type: 'string', nullable: true, description: 'Spell features (JSON)'),
        new OA\Property(property: 'docker_images', type: 'string', nullable: true, description: 'Docker images (JSON)'),
        new OA\Property(property: 'default_docker_image', type: 'string', nullable: true, description: 'Default Docker image used on new server installs'),
        new OA\Property(property: 'file_denylist', type: 'string', nullable: true, description: 'File denylist (JSON)'),
        new OA\Property(property: 'update_url', type: 'string', nullable: true, description: 'Update URL'),
        new OA\Property(property: 'config_files', type: 'string', nullable: true, description: 'Config files'),
        new OA\Property(property: 'config_startup', type: 'string', nullable: true, description: 'Config startup'),
        new OA\Property(property: 'config_logs', type: 'string', nullable: true, description: 'Config logs'),
        new OA\Property(property: 'config_stop', type: 'string', nullable: true, description: 'Config stop'),
        new OA\Property(property: 'startup', type: 'string', nullable: true, description: 'Startup command'),
        new OA\Property(property: 'script_container', type: 'string', nullable: true, description: 'Script container'),
        new OA\Property(property: 'script_entry', type: 'string', nullable: true, description: 'Script entry point'),
        new OA\Property(property: 'script_is_privileged', type: 'boolean', description: 'Script is privileged'),
        new OA\Property(property: 'script_install', type: 'string', nullable: true, description: 'Installation script'),
        new OA\Property(property: 'force_outgoing_ip', type: 'boolean', description: 'Force outgoing IP'),
        new OA\Property(property: 'config_from', type: 'integer', nullable: true, description: 'Config from spell ID'),
        new OA\Property(property: 'copy_script_from', type: 'integer', nullable: true, description: 'Copy script from spell ID'),
        new OA\Property(property: 'created_at', type: 'string', format: 'date-time', description: 'Creation timestamp'),
        new OA\Property(property: 'updated_at', type: 'string', format: 'date-time', description: 'Last update timestamp'),
    ]
)]
#[OA\Schema(
    schema: 'SpellPagination',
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
    schema: 'SpellCreate',
    type: 'object',
    required: ['realm_id', 'author', 'name'],
    properties: [
        new OA\Property(property: 'realm_id', type: 'integer', description: 'Realm ID', minimum: 1),
        new OA\Property(property: 'author', type: 'string', description: 'Spell author', minLength: 1),
        new OA\Property(property: 'name', type: 'string', description: 'Spell name', minLength: 1),
        new OA\Property(property: 'description', type: 'string', nullable: true, description: 'Spell description'),
        new OA\Property(property: 'features', type: 'string', nullable: true, description: 'Spell features (JSON)'),
        new OA\Property(property: 'docker_images', type: 'string', nullable: true, description: 'Docker images (JSON)'),
        new OA\Property(property: 'default_docker_image', type: 'string', nullable: true, description: 'Default Docker image used on new server installs'),
        new OA\Property(property: 'file_denylist', type: 'string', nullable: true, description: 'File denylist (JSON)'),
        new OA\Property(property: 'update_url', type: 'string', nullable: true, description: 'Update URL'),
        new OA\Property(property: 'config_files', type: 'string', nullable: true, description: 'Config files'),
        new OA\Property(property: 'config_startup', type: 'string', nullable: true, description: 'Config startup'),
        new OA\Property(property: 'config_logs', type: 'string', nullable: true, description: 'Config logs'),
        new OA\Property(property: 'config_stop', type: 'string', nullable: true, description: 'Config stop'),
        new OA\Property(property: 'startup', type: 'string', nullable: true, description: 'Startup command'),
        new OA\Property(property: 'script_container', type: 'string', nullable: true, description: 'Script container'),
        new OA\Property(property: 'script_entry', type: 'string', nullable: true, description: 'Script entry point'),
        new OA\Property(property: 'script_is_privileged', type: 'boolean', description: 'Script is privileged'),
        new OA\Property(property: 'script_install', type: 'string', nullable: true, description: 'Installation script'),
        new OA\Property(property: 'force_outgoing_ip', type: 'boolean', description: 'Force outgoing IP'),
        new OA\Property(property: 'config_from', type: 'integer', nullable: true, description: 'Config from spell ID'),
        new OA\Property(property: 'copy_script_from', type: 'integer', nullable: true, description: 'Copy script from spell ID'),
        new OA\Property(property: 'uuid', type: 'string', nullable: true, description: 'Spell UUID (auto-generated if not provided)'),
        new OA\Property(property: 'id', type: 'integer', nullable: true, description: 'Optional spell ID (useful for migrations from other platforms)'),
    ]
)]
#[OA\Schema(
    schema: 'SpellUpdate',
    type: 'object',
    properties: [
        new OA\Property(property: 'realm_id', type: 'integer', description: 'Realm ID', minimum: 1),
        new OA\Property(property: 'author', type: 'string', description: 'Spell author'),
        new OA\Property(property: 'name', type: 'string', description: 'Spell name'),
        new OA\Property(property: 'description', type: 'string', nullable: true, description: 'Spell description'),
        new OA\Property(property: 'features', type: 'string', nullable: true, description: 'Spell features (JSON)'),
        new OA\Property(property: 'docker_images', type: 'string', nullable: true, description: 'Docker images (JSON)'),
        new OA\Property(property: 'default_docker_image', type: 'string', nullable: true, description: 'Default Docker image used on new server installs'),
        new OA\Property(property: 'file_denylist', type: 'string', nullable: true, description: 'File denylist (JSON)'),
        new OA\Property(property: 'update_url', type: 'string', nullable: true, description: 'Update URL'),
        new OA\Property(property: 'config_files', type: 'string', nullable: true, description: 'Config files'),
        new OA\Property(property: 'config_startup', type: 'string', nullable: true, description: 'Config startup'),
        new OA\Property(property: 'config_logs', type: 'string', nullable: true, description: 'Config logs'),
        new OA\Property(property: 'config_stop', type: 'string', nullable: true, description: 'Config stop'),
        new OA\Property(property: 'startup', type: 'string', nullable: true, description: 'Startup command'),
        new OA\Property(property: 'script_container', type: 'string', nullable: true, description: 'Script container'),
        new OA\Property(property: 'script_entry', type: 'string', nullable: true, description: 'Script entry point'),
        new OA\Property(property: 'script_is_privileged', type: 'boolean', description: 'Script is privileged'),
        new OA\Property(property: 'script_install', type: 'string', nullable: true, description: 'Installation script'),
        new OA\Property(property: 'force_outgoing_ip', type: 'boolean', description: 'Force outgoing IP'),
        new OA\Property(property: 'config_from', type: 'integer', nullable: true, description: 'Config from spell ID'),
        new OA\Property(property: 'copy_script_from', type: 'integer', nullable: true, description: 'Copy script from spell ID'),
        new OA\Property(property: 'uuid', type: 'string', nullable: true, description: 'Spell UUID'),
    ]
)]
#[OA\Schema(
    schema: 'SpellVariable',
    type: 'object',
    properties: [
        new OA\Property(property: 'id', type: 'integer', description: 'Variable ID'),
        new OA\Property(property: 'spell_id', type: 'integer', description: 'Spell ID'),
        new OA\Property(property: 'name', type: 'string', description: 'Variable name'),
        new OA\Property(property: 'description', type: 'string', description: 'Variable description'),
        new OA\Property(property: 'env_variable', type: 'string', description: 'Environment variable name'),
        new OA\Property(property: 'default_value', type: 'string', description: 'Default value'),
        new OA\Property(property: 'user_viewable', type: 'boolean', description: 'User viewable flag'),
        new OA\Property(property: 'user_editable', type: 'boolean', description: 'User editable flag'),
        new OA\Property(property: 'rules', type: 'string', description: 'Validation rules'),
        new OA\Property(property: 'field_type', type: 'string', description: 'Field type'),
        new OA\Property(property: 'created_at', type: 'string', format: 'date-time', description: 'Creation timestamp'),
        new OA\Property(property: 'updated_at', type: 'string', format: 'date-time', description: 'Last update timestamp'),
    ]
)]
#[OA\Schema(
    schema: 'SpellVariableCreate',
    type: 'object',
    required: ['name', 'env_variable', 'description', 'default_value'],
    properties: [
        new OA\Property(property: 'name', type: 'string', description: 'Variable name', minLength: 1),
        new OA\Property(property: 'env_variable', type: 'string', description: 'Environment variable name', minLength: 1),
        new OA\Property(property: 'description', type: 'string', description: 'Variable description', minLength: 1),
        new OA\Property(property: 'default_value', type: 'string', description: 'Default value', minLength: 1),
        new OA\Property(property: 'user_viewable', type: 'boolean', description: 'User viewable flag'),
        new OA\Property(property: 'user_editable', type: 'boolean', description: 'User editable flag'),
        new OA\Property(property: 'rules', type: 'string', nullable: true, description: 'Validation rules'),
        new OA\Property(property: 'field_type', type: 'string', nullable: true, description: 'Field type'),
    ]
)]
#[OA\Schema(
    schema: 'SpellVariableUpdate',
    type: 'object',
    properties: [
        new OA\Property(property: 'name', type: 'string', description: 'Variable name'),
        new OA\Property(property: 'env_variable', type: 'string', description: 'Environment variable name'),
        new OA\Property(property: 'description', type: 'string', description: 'Variable description'),
        new OA\Property(property: 'default_value', type: 'string', description: 'Default value'),
        new OA\Property(property: 'user_viewable', type: 'boolean', description: 'User viewable flag'),
        new OA\Property(property: 'user_editable', type: 'boolean', description: 'User editable flag'),
        new OA\Property(property: 'rules', type: 'string', nullable: true, description: 'Validation rules'),
        new OA\Property(property: 'field_type', type: 'string', nullable: true, description: 'Field type'),
    ]
)]
#[OA\Schema(
    schema: 'SpellImport',
    type: 'object',
    required: ['realm_id'],
    properties: [
        new OA\Property(property: 'realm_id', type: 'integer', description: 'Realm ID', minimum: 1),
        new OA\Property(property: 'file', type: 'string', format: 'binary', description: 'Egg file: PTDL_v1/PTDL_v2 or Pelican PLCN_v1/PLCN_v2/PLCN_v3, JSON or YAML'),
    ]
)]
#[OA\Schema(
    schema: 'SpellImportUrl',
    type: 'object',
    required: ['realm_id', 'url'],
    properties: [
        new OA\Property(property: 'realm_id', type: 'integer', description: 'Realm ID', minimum: 1),
        new OA\Property(property: 'url', type: 'string', description: 'Public http(s) URL of a JSON or YAML egg (GitHub page links are rewritten to the raw file). Max 2 MiB, 10 s timeout.'),
    ]
)]
#[OA\Schema(
    schema: 'OnlineSpell',
    type: 'object',
    properties: [
        new OA\Property(property: 'id', type: 'integer', nullable: true, description: 'Spell ID'),
        new OA\Property(property: 'identifier', type: 'string', description: 'Spell identifier'),
        new OA\Property(property: 'name', type: 'string', description: 'Spell display name'),
        new OA\Property(property: 'description', type: 'string', nullable: true, description: 'Spell description'),
        new OA\Property(property: 'icon', type: 'string', nullable: true, description: 'Spell icon URL'),
        new OA\Property(property: 'website', type: 'string', nullable: true, description: 'Spell website'),
        new OA\Property(property: 'author', type: 'string', nullable: true, description: 'Spell author'),
        new OA\Property(property: 'author_email', type: 'string', nullable: true, description: 'Author email'),
        new OA\Property(property: 'maintainers', type: 'array', items: new OA\Items(type: 'string'), description: 'Maintainers'),
        new OA\Property(property: 'tags', type: 'array', items: new OA\Items(type: 'string'), description: 'Spell tags'),
        new OA\Property(property: 'verified', type: 'boolean', description: 'Verified status'),
        new OA\Property(property: 'downloads', type: 'integer', description: 'Download count'),
        new OA\Property(property: 'created_at', type: 'string', nullable: true, description: 'Creation timestamp'),
        new OA\Property(property: 'updated_at', type: 'string', nullable: true, description: 'Last update timestamp'),
        new OA\Property(property: 'latest_version', type: 'object', properties: [
            new OA\Property(property: 'version', type: 'string', nullable: true, description: 'Version number'),
            new OA\Property(property: 'download_url', type: 'string', nullable: true, description: 'Download URL'),
            new OA\Property(property: 'file_size', type: 'integer', nullable: true, description: 'File size'),
            new OA\Property(property: 'created_at', type: 'string', nullable: true, description: 'Version creation timestamp'),
        ], description: 'Latest version information'),
    ]
)]
#[OA\Schema(
    schema: 'OnlineSpellInstall',
    type: 'object',
    required: ['identifier', 'realm_id'],
    properties: [
        new OA\Property(property: 'identifier', type: 'string', description: 'Spell identifier', pattern: '^[a-zA-Z0-9_\\-]+$'),
        new OA\Property(property: 'realm_id', type: 'integer', description: 'Realm ID', minimum: 1),
    ]
)]
class SpellsController
{
    #[OA\Get(
        path: '/api/admin/spells',
        summary: 'Get all spells',
        description: 'Retrieve a paginated list of all spells with optional filtering by realm and search functionality.',
        tags: ['Admin - Spells'],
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
                description: 'Search term to filter spells by name, author, or description',
                required: false,
                schema: new OA\Schema(type: 'string')
            ),
            new OA\Parameter(
                name: 'realm_id',
                in: 'query',
                description: 'Filter spells by realm ID',
                required: false,
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Spells retrieved successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'spells', type: 'array', items: new OA\Items(ref: '#/components/schemas/Spell')),
                        new OA\Property(property: 'pagination', ref: '#/components/schemas/SpellPagination'),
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
    public function index(Request $request): Response
    {
        $page = (int) $request->query->get('page', 1);
        $limit = (int) $request->query->get('limit', 10);
        $search = $request->query->get('search', '');
        $realmId = $request->query->get('realm_id');
        $realmId = $realmId ? (int) $realmId : null;

        if ($page < 1) {
            $page = 1;
        }
        if ($limit < 1) {
            $limit = 10;
        }
        if ($limit > 100) {
            $limit = 100;
        }

        $offset = ($page - 1) * $limit;
        $spells = Spell::searchSpells(
            page: $page,
            limit: $limit,
            search: $search,
            realmId: $realmId
        );
        $total = Spell::getSpellsCount($search, $realmId);

        $totalPages = ceil($total / $limit);
        $from = ($page - 1) * $limit + 1;
        $to = min($from + $limit - 1, $total);

        return ApiResponse::success([
            'spells' => $spells,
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
                'has_results' => count($spells) > 0,
            ],
        ], 'Spells fetched successfully', 200);
    }

    #[OA\Get(
        path: '/api/admin/spells/{id}',
        summary: 'Get spell by ID',
        description: 'Retrieve a specific spell by its ID with realm information.',
        tags: ['Admin - Spells'],
        parameters: [
            new OA\Parameter(
                name: 'id',
                in: 'path',
                description: 'Spell ID',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Spell retrieved successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'spell', ref: '#/components/schemas/Spell'),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Invalid spell ID'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden - Insufficient permissions'),
            new OA\Response(response: 404, description: 'Spell not found'),
        ]
    )]
    public function show(Request $request, int $id): Response
    {
        $spell = Spell::getSpellWithRealm($id);
        if (!$spell) {
            return ApiResponse::error('Spell not found', 'SPELL_NOT_FOUND', 404);
        }

        return ApiResponse::success(['spell' => $spell], 'Spell fetched successfully', 200);
    }

    #[OA\Put(
        path: '/api/admin/spells',
        summary: 'Create new spell',
        description: 'Create a new spell with comprehensive validation including JSON field validation, UUID generation, and activity logging.',
        tags: ['Admin - Spells'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/SpellCreate')
        ),
        responses: [
            new OA\Response(
                response: 201,
                description: 'Spell created successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'spell', ref: '#/components/schemas/Spell'),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Invalid JSON, missing required fields, invalid data types, validation errors, invalid realm, invalid UUID format, or UUID already exists'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden - Insufficient permissions'),
            new OA\Response(response: 404, description: 'Realm not found'),
        ]
    )]
    public function create(Request $request): Response
    {
        $data = json_decode($request->getContent(), true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($data)) {
            return ApiResponse::error('Invalid JSON in request body', 'INVALID_JSON', 400);
        }

        $requiredFields = ['realm_id', 'author', 'name'];
        $missingFields = [];
        foreach ($requiredFields as $field) {
            if (!isset($data[$field]) || !is_scalar($data[$field]) || trim((string) $data[$field]) === '') {
                $missingFields[] = $field;
            }
        }
        if (!empty($missingFields)) {
            return ApiResponse::error('Missing required fields: ' . implode(', ', $missingFields), 'MISSING_REQUIRED_FIELDS');
        }

        // Validate realm_id exists
        if (!is_numeric($data['realm_id'])) {
            return ApiResponse::error('realm_id must be an integer', 'INVALID_DATA_TYPE', 400);
        }
        if (!Realm::getById((int) $data['realm_id'])) {
            return ApiResponse::error('Realm not found', 'REALM_NOT_FOUND', 404);
        }

        // Validate string fields
        $stringFields = ['author', 'name', 'description', 'update_url', 'config_stop', 'startup', 'script_container', 'script_entry', 'script_install', 'default_docker_image'];
        foreach ($stringFields as $field) {
            if (isset($data[$field]) && !is_string($data[$field])) {
                return ApiResponse::error("$field must be a string", 'INVALID_DATA_TYPE');
            }
        }

        try {
            $data = self::normalizeEditorConfig($data);
        } catch (\InvalidArgumentException | \JsonException $e) {
            return ApiResponse::error($e->getMessage(), 'INVALID_JSON_FIELD', 400);
        }

        // Validate JSON fields
        $jsonFields = ['features', 'docker_images', 'file_denylist'];
        foreach ($jsonFields as $field) {
            if (isset($data[$field]) && !empty($data[$field])) {
                if (!is_string($data[$field]) || !Spell::isValidJson($data[$field])) {
                    return ApiResponse::error("$field must be valid JSON", 'INVALID_JSON_FIELD');
                }
            }
        }

        if (isset($data['default_docker_image']) && $data['default_docker_image'] !== null && !is_string($data['default_docker_image'])) {
            return ApiResponse::error('default_docker_image must be a string', 'INVALID_DATA_TYPE', 400);
        }

        $dockerImagesJson = $data['docker_images'] ?? null;
        if (array_key_exists('default_docker_image', $data) || !empty($dockerImagesJson)) {
            $data['default_docker_image'] = Spell::sanitizeDefaultDockerImage(
                $data['default_docker_image'] ?? null,
                $dockerImagesJson
            );
        }

        // Validate boolean fields
        $booleanFields = ['script_is_privileged', 'force_outgoing_ip'];
        foreach ($booleanFields as $field) {
            if (isset($data[$field]) && !is_bool($data[$field]) && !in_array($data[$field], [0, 1, '0', '1'])) {
                return ApiResponse::error("$field must be a boolean", 'INVALID_DATA_TYPE');
            }
        }

        // Crash policy: null inherits the default
        try {
            $data = array_merge($data, CrashPolicy::normalize($data));
        } catch (\InvalidArgumentException $e) {
            return ApiResponse::error($e->getMessage(), 'INVALID_CRASH_POLICY', 400);
        }

        // Validate integer fields
        $integerFields = ['config_from', 'copy_script_from'];
        foreach ($integerFields as $field) {
            if (isset($data[$field]) && (!is_numeric($data[$field]) || (int) $data[$field] < 0)) {
                return ApiResponse::error("$field must be a positive integer", 'INVALID_DATA_TYPE');
            }
        }

        // Generate UUID if not provided
        if ($error = self::validateInheritance($data)) {
            return ApiResponse::error($error, 'INVALID_INHERITANCE', 400);
        }
        if (!isset($data['uuid'])) {
            $data['uuid'] = Spell::generateUuid();
        } else {
            // Validate UUID format
            if (!is_string($data['uuid']) || !preg_match('/^[a-f0-9\-]{36}$/i', $data['uuid'])) {
                return ApiResponse::error('Invalid UUID format', 'INVALID_UUID');
            }
        }

        // Check if UUID already exists
        if (Spell::getSpellByUuid($data['uuid'])) {
            return ApiResponse::error('Spell with this UUID already exists', 'UUID_ALREADY_EXISTS');
        }

        // Handle optional ID for migrations
        if (isset($data['id'])) {
            if (!is_int($data['id']) && !ctype_digit((string) $data['id'])) {
                return ApiResponse::error('ID must be an integer', 'INVALID_DATA_TYPE');
            }
            $data['id'] = (int) $data['id'];
            if ($data['id'] < 1) {
                return ApiResponse::error('ID must be a positive integer', 'INVALID_DATA_LENGTH');
            }
            // Check if spell with this ID already exists
            if (Spell::getSpellById($data['id'])) {
                return ApiResponse::error('Spell with this ID already exists', 'DUPLICATE_ID', 400);
            }
        }

        $data = array_diff_key($data, array_flip(SpellVersionService::TRACKING_COLUMNS));
        $spellId = Spell::createSpell($data);
        if (!$spellId) {
            return ApiResponse::error('Failed to create spell', 'SPELL_CREATE_FAILED', 400);
        }

        $spell = Spell::getSpellById($spellId);

        // Log activity
        $admin = $request->attributes->get('user');
        SpellVersionService::record((int) $spellId, 'create', 'Created', null, $admin['uuid'] ?? null);
        Activity::createActivity([
            'user_uuid' => $admin['uuid'] ?? null,
            'name' => 'create_spell',
            'context' => 'Created spell: ' . $spell['name'],
            'ip_address' => CloudFlareRealIP::getRealIP(),
        ]);

        // Emit event
        global $eventManager;
        if (isset($eventManager) && $eventManager !== null) {
            $eventManager->emit(
                SpellsEvent::onSpellCreated(),
                [
                    'spell' => $spell,
                    'created_by' => $admin,
                ]
            );
        }

        return ApiResponse::success(['spell' => $spell], 'Spell created successfully', 201);
    }

    #[OA\Patch(
        path: '/api/admin/spells/{id}',
        summary: 'Update spell',
        description: 'Update an existing spell with comprehensive validation including JSON field validation, UUID validation, and activity logging.',
        tags: ['Admin - Spells'],
        parameters: [
            new OA\Parameter(
                name: 'id',
                in: 'path',
                description: 'Spell ID',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/SpellUpdate')
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'Spell updated successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'spell', ref: '#/components/schemas/Spell'),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Invalid JSON, no data provided, invalid data types, validation errors, invalid realm, invalid UUID format, or UUID already exists'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden - Insufficient permissions'),
            new OA\Response(response: 404, description: 'Spell or realm not found'),
        ]
    )]
    public function update(Request $request, int $id): Response
    {
        $spell = Spell::getSpellById($id);
        if (!$spell) {
            return ApiResponse::error('Spell not found', 'SPELL_NOT_FOUND', 404);
        }

        $data = json_decode($request->getContent(), true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($data)) {
            return ApiResponse::error('Invalid JSON in request body', 'INVALID_JSON', 400);
        }

        if (empty($data)) {
            return ApiResponse::error('No data provided', 'NO_DATA_PROVIDED', 400);
        }

        if (isset($data['id'])) {
            unset($data['id']);
        }

        // Validate realm_id if provided
        if (isset($data['realm_id'])) {
            if (!is_numeric($data['realm_id'])) {
                return ApiResponse::error('realm_id must be an integer', 'INVALID_DATA_TYPE', 400);
            }
            if (!Realm::getById((int) $data['realm_id'])) {
                return ApiResponse::error('Realm not found', 'REALM_NOT_FOUND', 404);
            }
        }

        // Validate string fields
        $stringFields = ['author', 'name', 'description', 'update_url', 'config_stop', 'startup', 'script_container', 'script_entry', 'script_install', 'default_docker_image'];
        foreach ($stringFields as $field) {
            if (isset($data[$field]) && !is_string($data[$field])) {
                return ApiResponse::error("$field must be a string", 'INVALID_DATA_TYPE');
            }
        }

        try {
            $data = self::normalizeEditorConfig($data);
        } catch (\InvalidArgumentException | \JsonException $e) {
            return ApiResponse::error($e->getMessage(), 'INVALID_JSON_FIELD', 400);
        }

        // Validate JSON fields
        $jsonFields = ['features', 'docker_images', 'file_denylist'];
        foreach ($jsonFields as $field) {
            if (isset($data[$field]) && !empty($data[$field])) {
                if (!is_string($data[$field]) || !Spell::isValidJson($data[$field])) {
                    return ApiResponse::error("$field must be valid JSON", 'INVALID_JSON_FIELD');
                }
            }
        }

        if (isset($data['default_docker_image']) && $data['default_docker_image'] !== null && !is_string($data['default_docker_image'])) {
            return ApiResponse::error('default_docker_image must be a string', 'INVALID_DATA_TYPE', 400);
        }

        $dockerImagesJson = $data['docker_images'] ?? $spell['docker_images'] ?? null;
        if (array_key_exists('default_docker_image', $data) || array_key_exists('docker_images', $data)) {
            $data['default_docker_image'] = Spell::sanitizeDefaultDockerImage(
                $data['default_docker_image'] ?? $spell['default_docker_image'] ?? null,
                $dockerImagesJson
            );
        }

        // Validate boolean fields
        $booleanFields = ['script_is_privileged', 'force_outgoing_ip'];
        foreach ($booleanFields as $field) {
            if (isset($data[$field]) && !is_bool($data[$field]) && !in_array($data[$field], [0, 1, '0', '1'])) {
                return ApiResponse::error("$field must be a boolean", 'INVALID_DATA_TYPE');
            }
        }

        // Crash policy: null inherits the default
        try {
            $data = array_merge($data, CrashPolicy::normalize($data));
        } catch (\InvalidArgumentException $e) {
            return ApiResponse::error($e->getMessage(), 'INVALID_CRASH_POLICY', 400);
        }

        // Validate integer fields
        $integerFields = ['config_from', 'copy_script_from'];
        foreach ($integerFields as $field) {
            if (isset($data[$field]) && (!is_numeric($data[$field]) || (int) $data[$field] < 0)) {
                return ApiResponse::error("$field must be a positive integer", 'INVALID_DATA_TYPE');
            }
        }

        // Validate UUID if provided
        if ($error = self::validateInheritance(array_replace($spell, $data), $id)) {
            return ApiResponse::error($error, 'INVALID_INHERITANCE', 400);
        }
        if (isset($data['uuid'])) {
            if (!is_string($data['uuid']) || !preg_match('/^[a-f0-9\-]{36}$/i', $data['uuid'])) {
                return ApiResponse::error('Invalid UUID format', 'INVALID_UUID');
            }
            // Check if UUID already exists (excluding current spell)
            $existingSpell = Spell::getSpellByUuid($data['uuid']);
            if ($existingSpell && $existingSpell['id'] !== $id) {
                return ApiResponse::error('Spell with this UUID already exists', 'UUID_ALREADY_EXISTS');
            }
        }

        // Update source, pin and known versions change only through the version endpoints.
        $data = array_diff_key($data, array_flip(SpellVersionService::TRACKING_COLUMNS));
        if ($data === []) {
            return ApiResponse::error('No data provided', 'NO_DATA_PROVIDED', 400);
        }

        $admin = $request->attributes->get('user');
        $versionLock = SpellVersionService::lockSpell($id);
        SpellVersionService::ensureBaseline($id, $admin['uuid'] ?? null);
        $success = Spell::updateSpellById($id, $data);
        if (!$success) {
            return ApiResponse::error('Failed to update spell', 'SPELL_UPDATE_FAILED', 400);
        }

        $spell = Spell::getSpellById($id);
        SpellVersionService::record($id, 'edit', null, null, $admin['uuid'] ?? null);

        // Log activity
        Activity::createActivity([
            'user_uuid' => $admin['uuid'] ?? null,
            'name' => 'update_spell',
            'context' => 'Updated spell: ' . $spell['name'],
            'ip_address' => CloudFlareRealIP::getRealIP(),
        ]);

        // Emit event
        global $eventManager;
        if (isset($eventManager) && $eventManager !== null) {
            $eventManager->emit(
                SpellsEvent::onSpellUpdated(),
                [
                    'spell' => $spell,
                    'updated_data' => $data,
                    'updated_by' => $admin,
                ]
            );
        }

        return ApiResponse::success(['spell' => $spell], 'Spell updated successfully', 200);
    }

    #[OA\Delete(
        path: '/api/admin/spells/{id}',
        summary: 'Delete spell',
        description: 'Permanently delete a spell. Checks for references from other spells before deletion.',
        tags: ['Admin - Spells'],
        parameters: [
            new OA\Parameter(
                name: 'id',
                in: 'path',
                description: 'Spell ID',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Spell deleted successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'message', type: 'string', description: 'Success message'),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Spell is referenced by other spells or failed to delete'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden - Insufficient permissions'),
            new OA\Response(response: 404, description: 'Spell not found'),
        ]
    )]
    public function delete(Request $request, int $id): Response
    {
        $spell = Spell::getSpellById($id);
        if (!$spell) {
            return ApiResponse::error('Spell not found', 'SPELL_NOT_FOUND', 404);
        }

        // Check if the spell is assigned to any servers
        $serversCount = \App\Chat\Server::count(['spell_id' => $id]);
        if ($serversCount > 0) {
            return ApiResponse::error('Cannot delete spell: it is assigned to servers', 'SPELL_ASSIGNED_TO_SERVERS', 400);
        }

        // Check if spell is referenced by other spells
        $referencingSpells = Spell::getSpellsByConfigFrom($id);
        $referencingSpells = array_merge($referencingSpells, Spell::getSpellsByCopyScriptFrom($id));

        if (!empty($referencingSpells)) {
            return ApiResponse::error('Cannot delete spell: it is referenced by other spells', 'SPELL_REFERENCED', 400);
        }

        $success = Spell::hardDeleteSpell($id);
        if (!$success) {
            return ApiResponse::error('Failed to delete spell', 'SPELL_DELETE_FAILED', 400);
        }

        // Log activity
        $admin = $request->attributes->get('user');
        Activity::createActivity([
            'user_uuid' => $admin['uuid'] ?? null,
            'name' => 'delete_spell',
            'context' => 'Deleted spell: ' . $spell['name'],
            'ip_address' => CloudFlareRealIP::getRealIP(),
        ]);

        // Emit event
        global $eventManager;
        if (isset($eventManager) && $eventManager !== null) {
            $eventManager->emit(
                SpellsEvent::onSpellDeleted(),
                [
                    'spell' => $spell,
                    'deleted_by' => $admin,
                ]
            );
        }

        return ApiResponse::success([], 'Spell deleted successfully', 200);
    }

    #[OA\Get(
        path: '/api/admin/spells/realm/{realmId}',
        summary: 'Get spells by realm',
        description: 'Retrieve all spells belonging to a specific realm with pagination and search functionality.',
        tags: ['Admin - Spells'],
        parameters: [
            new OA\Parameter(
                name: 'realmId',
                in: 'path',
                description: 'Realm ID',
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
                description: 'Search term to filter spells',
                required: false,
                schema: new OA\Schema(type: 'string')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Spells for realm retrieved successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'spells', type: 'array', items: new OA\Items(ref: '#/components/schemas/Spell')),
                        new OA\Property(property: 'realm', type: 'object', description: 'Realm information'),
                        new OA\Property(property: 'pagination', type: 'object', properties: [
                            new OA\Property(property: 'page', type: 'integer'),
                            new OA\Property(property: 'limit', type: 'integer'),
                            new OA\Property(property: 'total', type: 'integer'),
                        ]),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Invalid realm ID'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden - Insufficient permissions'),
            new OA\Response(response: 404, description: 'Realm not found'),
        ]
    )]
    public function getByRealm(Request $request, int $realmId): Response
    {
        // Validate realm exists
        $realm = Realm::getById($realmId);
        if (!$realm) {
            return ApiResponse::error('Realm not found', 'REALM_NOT_FOUND', 404);
        }

        // Validate and sanitize pagination parameters
        $page = (int) $request->query->get('page', 1);
        $limit = (int) $request->query->get('limit', 10);

        if ($page < 1) {
            $page = 1;
        }

        $maxLimit = 100;
        if ($limit < 1) {
            $limit = 10;
        }
        if ($limit > $maxLimit) {
            $limit = $maxLimit;
        }

        $search = $request->query->get('search', '');

        $spells = Spell::searchSpells(
            page: $page,
            limit: $limit,
            search: $search,
            realmId: $realmId
        );
        $total = Spell::getSpellsCount($search, $realmId);

        return ApiResponse::success([
            'spells' => $spells,
            'realm' => $realm,
            'pagination' => [
                'page' => $page,
                'limit' => $limit,
                'total' => $total,
            ],
        ], 'Spells for realm fetched successfully', 200);
    }

    #[OA\Post(
        path: '/api/admin/spells/reorder',
        summary: 'Reorder spells within a realm',
        description: 'Update the display sort order of spells in a realm (e.g. Node.js first, then Python, then Java).',
        tags: ['Admin - Spells'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['realm_id', 'spells'],
                properties: [
                    new OA\Property(property: 'realm_id', type: 'integer', minimum: 1),
                    new OA\Property(
                        property: 'spells',
                        type: 'array',
                        items: new OA\Items(
                            properties: [
                                new OA\Property(property: 'id', type: 'integer'),
                                new OA\Property(property: 'sort_order', type: 'integer'),
                            ]
                        )
                    ),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Spells reordered successfully'),
            new OA\Response(response: 400, description: 'Bad request'),
            new OA\Response(response: 404, description: 'Realm not found'),
            new OA\Response(response: 500, description: 'Internal server error'),
        ]
    )]
    public function reorder(Request $request): Response
    {
        $data = json_decode($request->getContent(), true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($data)) {
            return ApiResponse::error('Invalid JSON in request body', 'INVALID_JSON', 400);
        }

        if (!isset($data['realm_id']) || !is_numeric($data['realm_id'])) {
            return ApiResponse::error('realm_id is required', 'INVALID_REALM_ID', 400);
        }

        $realmId = (int) $data['realm_id'];
        if ($realmId <= 0) {
            return ApiResponse::error('Invalid realm_id', 'INVALID_REALM_ID', 400);
        }

        if (!Realm::getById($realmId)) {
            return ApiResponse::error('Realm not found', 'REALM_NOT_FOUND', 404);
        }

        if (!isset($data['spells']) || !is_array($data['spells']) || empty($data['spells'])) {
            return ApiResponse::error('Spells array is required', 'INVALID_REQUEST', 400);
        }

        $spells = [];
        foreach ($data['spells'] as $spell) {
            if (!isset($spell['id']) || !is_numeric($spell['id'])) {
                continue;
            }
            if (!isset($spell['sort_order']) || !is_numeric($spell['sort_order'])) {
                continue;
            }

            $spells[] = [
                'id' => (int) $spell['id'],
                'sort_order' => (int) $spell['sort_order'],
            ];
        }

        if (empty($spells)) {
            return ApiResponse::error('No valid spell order data provided', 'INVALID_SPELLS', 400);
        }

        if (!Spell::updateSortOrders($spells, $realmId)) {
            return ApiResponse::error('Failed to reorder spells', 'REORDER_FAILED', 500);
        }

        $admin = $request->attributes->get('user');
        Activity::createActivity([
            'user_uuid' => $admin['uuid'] ?? null,
            'name' => 'reorder_spells',
            'context' => 'Reordered ' . count($spells) . ' spells in realm ' . $realmId,
            'ip_address' => CloudFlareRealIP::getRealIP(),
        ]);

        global $eventManager;
        if (isset($eventManager) && $eventManager !== null) {
            $eventManager->emit(
                SpellsEvent::onSpellsReordered(),
                [
                    'realm_id' => $realmId,
                    'spells' => $spells,
                    'reordered_by' => $admin,
                ]
            );
        }

        return ApiResponse::success([], 'Spells reordered successfully', 200);
    }

    #[OA\Post(
        path: '/api/admin/spells/import',
        summary: 'Import spell from file',
        description: 'Import a spell from an egg file. Accepts Pterodactyl (PTDL_v1, PTDL_v2) and Pelican (PLCN_v1, PLCN_v2, PLCN_v3) eggs as JSON or YAML. Fields a spell cannot hold are skipped and listed in `warnings`.',
        tags: ['Admin - Spells'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType(
                mediaType: 'multipart/form-data',
                schema: new OA\Schema(ref: '#/components/schemas/SpellImport')
            )
        ),
        responses: [
            new OA\Response(
                response: 201,
                description: 'Spell imported successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'spell', ref: '#/components/schemas/Spell'),
                        new OA\Property(property: 'format', type: 'string', description: 'Detected egg format, e.g. PLCN_v3'),
                        new OA\Property(property: 'warnings', type: 'array', items: new OA\Items(type: 'string')),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Invalid realm ID, no file uploaded, file upload error, file read error, invalid JSON/YAML, unsupported egg format, or failed to create spell'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden - Insufficient permissions'),
            new OA\Response(response: 404, description: 'Realm not found'),
        ]
    )]
    public function import(Request $request): Response
    {
        // Get realm_id from POST data
        $realmId = $request->request->get('realm_id');
        if (!$realmId || !is_numeric($realmId)) {
            return ApiResponse::error('Missing or invalid realm ID', 'INVALID_REALM_ID', 400);
        }

        // Validate realm exists
        $realm = Realm::getById((int) $realmId);
        if (!$realm) {
            return ApiResponse::error('Realm not found', 'REALM_NOT_FOUND', 404);
        }

        // Get uploaded file
        $files = $request->files->all();
        if (empty($files) || !isset($files['file'])) {
            return ApiResponse::error('No file uploaded', 'NO_FILE_UPLOADED', 400);
        }

        $file = $files['file'];
        if ($file->getError() !== UPLOAD_ERR_OK) {
            return ApiResponse::error('File upload error', 'FILE_UPLOAD_ERROR', 400);
        }

        $content = file_get_contents($file->getPathname());
        if (!$content) {
            return ApiResponse::error('Could not read file', 'FILE_READ_ERROR', 400);
        }

        return $this->importFromContent($request, (int) $realmId, $content);
    }

    #[OA\Post(
        path: '/api/admin/spells/import/url',
        summary: 'Import spell from URL',
        description: 'Download an egg (PTDL_v1, PTDL_v2, PLCN_v1, PLCN_v2 or PLCN_v3; JSON or YAML) from a public http(s) URL and import it as a spell. Private and internal addresses are refused, downloads are capped at 2 MiB and 10 seconds.',
        tags: ['Admin - Spells'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/SpellImportUrl')
        ),
        responses: [
            new OA\Response(
                response: 201,
                description: 'Spell imported successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'spell', ref: '#/components/schemas/Spell'),
                        new OA\Property(property: 'format', type: 'string', description: 'Detected egg format, e.g. PLCN_v3'),
                        new OA\Property(property: 'warnings', type: 'array', items: new OA\Items(type: 'string')),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Invalid realm ID, invalid or non-public URL, download failed, invalid JSON/YAML, or unsupported egg format'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden - Insufficient permissions'),
            new OA\Response(response: 404, description: 'Realm not found'),
        ]
    )]
    public function importFromUrl(Request $request): Response
    {
        $data = json_decode($request->getContent(), true);
        if (!is_array($data)) {
            return ApiResponse::error('Invalid JSON in request body', 'INVALID_JSON', 400);
        }

        $realmId = $data['realm_id'] ?? null;
        if (!is_numeric($realmId) || (int) $realmId <= 0) {
            return ApiResponse::error('Missing or invalid realm ID', 'INVALID_REALM_ID', 400);
        }
        if (!Realm::getById((int) $realmId)) {
            return ApiResponse::error('Realm not found', 'REALM_NOT_FOUND', 404);
        }

        try {
            $url = EggImportParser::normalizeUrl($data['url'] ?? null);
        } catch (EggImportException $e) {
            return ApiResponse::error($e->getMessage(), $e->getErrorCode(), 400);
        }

        if (!SafeUrlFetcher::isAllowedUrl($url)) {
            return ApiResponse::error('This URL points to a private or unreachable address and cannot be imported.', 'EGG_URL_NOT_ALLOWED', 400);
        }

        $content = SafeUrlFetcher::fetch($url, EggImportParser::MAX_URL_BYTES, EggImportParser::URL_TIMEOUT);
        if ($content === false || $content === '') {
            return ApiResponse::error('Could not download the egg. Check that the URL is reachable and the file is smaller than 2 MB.', 'EGG_URL_FETCH_FAILED', 400);
        }

        return $this->importFromContent($request, (int) $realmId, $content, $url);
    }

    #[OA\Get(
        path: '/api/admin/spells/{id}/export',
        summary: 'Export spell to file',
        description: 'Export a spell to a JSON file with complete metadata, variables, and FeatherPanel-specific information.',
        tags: ['Admin - Spells'],
        parameters: [
            new OA\Parameter(
                name: 'id',
                in: 'path',
                description: 'Spell ID',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Spell exported successfully',
                content: new OA\MediaType(
                    mediaType: 'application/json',
                    schema: new OA\Schema(
                        type: 'object',
                        description: 'Complete spell export data with metadata and variables'
                    )
                ),
                headers: [
                    new OA\Header(
                        header: 'Content-Disposition',
                        description: 'Attachment filename',
                        schema: new OA\Schema(type: 'string')
                    ),
                ]
            ),
            new OA\Response(response: 400, description: 'Bad request - Invalid spell ID'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden - Insufficient permissions'),
            new OA\Response(response: 404, description: 'Spell not found'),
        ]
    )]
    public function export(Request $request, int $id): Response
    {
        $admin = $request->attributes->get('user');

        // Get spell with realm information
        $spell = Spell::getSpellWithRealm($id);
        if (!$spell) {
            return ApiResponse::error('Spell not found', 'SPELL_NOT_FOUND', 404);
        }

        // Get spell variables
        $variables = SpellVariable::getVariablesBySpellId($id);

        $spell = Spell::resolveConfiguration($spell);

        $exportData = self::buildExportData($spell, $variables, $admin ?? []);

        // Generate filename
        $filename = strtolower(str_replace(' ', '-', $spell['name'])) . '.json';

        Activity::createActivity([
            'user_uuid' => $admin['uuid'] ?? null,
            'name' => 'export_spell',
            'context' => 'Exported spell: ' . $spell['name'],
            'ip_address' => CloudFlareRealIP::getRealIP(),
        ]);

        // Return JSON file as download
        $response = new Response(
            json_encode($exportData, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
            200,
            [
                'Content-Type' => 'application/json',
                'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            ]
        );

        return $response;
    }

    // Spell variables crud
    #[OA\Get(
        path: '/api/admin/spells/{spellId}/variables',
        summary: 'List spell variables',
        description: 'Retrieve all variables for a specific spell.',
        tags: ['Admin - Spells'],
        parameters: [
            new OA\Parameter(
                name: 'spellId',
                in: 'path',
                description: 'Spell ID',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Variables retrieved successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'variables', type: 'array', items: new OA\Items(ref: '#/components/schemas/SpellVariable')),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Invalid spell ID'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden - Insufficient permissions'),
            new OA\Response(response: 404, description: 'Spell not found'),
        ]
    )]
    public function listVariables(Request $request, int $spellId): Response
    {
        $spell = Spell::getSpellById($spellId);
        if (!$spell) {
            return ApiResponse::error('Spell not found', 'SPELL_NOT_FOUND', 404);
        }
        $vars = SpellVariable::getVariablesBySpellId($spellId);

        return ApiResponse::success(['variables' => $vars], 'Variables fetched', 200);
    }

    #[OA\Post(
        path: '/api/admin/spells/{spellId}/variables',
        summary: 'Create spell variable',
        description: 'Create a new variable for a specific spell with validation.',
        tags: ['Admin - Spells'],
        parameters: [
            new OA\Parameter(
                name: 'spellId',
                in: 'path',
                description: 'Spell ID',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/SpellVariableCreate')
        ),
        responses: [
            new OA\Response(
                response: 201,
                description: 'Variable created successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'variable', ref: '#/components/schemas/SpellVariable'),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Invalid JSON, missing required fields, or failed to create variable'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden - Insufficient permissions'),
            new OA\Response(response: 404, description: 'Spell not found'),
        ]
    )]
    public function createVariable(Request $request, int $spellId): Response
    {
        $spell = Spell::getSpellById($spellId);
        if (!$spell) {
            return ApiResponse::error('Spell not found', 'SPELL_NOT_FOUND', 404);
        }
        $data = json_decode($request->getContent(), true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($data)) {
            return ApiResponse::error('Invalid JSON in request body', 'INVALID_JSON', 400);
        }
        $data['spell_id'] = $spellId;
        $required = ['name', 'env_variable', 'description', 'default_value'];
        foreach ($required as $field) {
            if (
                !isset($data[$field]) || !is_scalar($data[$field])
                || (in_array($field, ['name', 'env_variable'], true) && trim((string) $data[$field]) === '')
            ) {
                return ApiResponse::error("$field is required", 'MISSING_REQUIRED_FIELD', 400);
            }
        }
        // Optional: user_viewable/user_editable/rules
        if (!isset($data['user_viewable'])) {
            $data['user_viewable'] = 1;
        }
        if (!isset($data['user_editable'])) {
            $data['user_editable'] = 1;
        }
        $admin = $request->attributes->get('user');
        $versionLock = SpellVersionService::lockSpell($spellId);
        SpellVersionService::ensureBaseline($spellId, $admin['uuid'] ?? null);
        $varId = SpellVariable::createVariable($data);
        if (!$varId) {
            return ApiResponse::error('Failed to create variable', 'VARIABLE_CREATE_FAILED', 400);
        }
        $var = SpellVariable::getVariableById($varId);
        SpellVersionService::record($spellId, 'edit', null, null, $admin['uuid'] ?? null);

        // Emit event
        global $eventManager;
        if (isset($eventManager) && $eventManager !== null) {
            $eventManager->emit(
                SpellsEvent::onSpellVariableCreated(),
                [
                    'spell_id' => $spellId,
                    'variable' => $var,
                ]
            );
        }

        return ApiResponse::success(['variable' => $var], 'Variable created', 201);
    }

    #[OA\Patch(
        path: '/api/admin/spell-variables/{id}',
        summary: 'Update spell variable',
        description: 'Update an existing spell variable.',
        tags: ['Admin - Spells'],
        parameters: [
            new OA\Parameter(
                name: 'id',
                in: 'path',
                description: 'Variable ID',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/SpellVariableUpdate')
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'Variable updated successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'variable', ref: '#/components/schemas/SpellVariable'),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Invalid JSON or failed to update variable'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden - Insufficient permissions'),
            new OA\Response(response: 404, description: 'Variable not found'),
        ]
    )]
    public function updateVariable(Request $request, int $id): Response
    {
        $var = SpellVariable::getVariableById($id);
        if (!$var) {
            return ApiResponse::error('Variable not found', 'VARIABLE_NOT_FOUND', 404);
        }
        $data = json_decode($request->getContent(), true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($data)) {
            return ApiResponse::error('Invalid JSON in request body', 'INVALID_JSON', 400);
        }
        unset($data['id'], $data['spell_id']);
        $admin = $request->attributes->get('user');
        $versionLock = SpellVersionService::lockSpell((int) $var['spell_id']);
        SpellVersionService::ensureBaseline((int) $var['spell_id'], $admin['uuid'] ?? null);
        $success = SpellVariable::updateVariable($id, $data);
        if (!$success) {
            return ApiResponse::error('Failed to update variable', 'VARIABLE_UPDATE_FAILED', 400);
        }
        $var = SpellVariable::getVariableById($id);
        SpellVersionService::record((int) $var['spell_id'], 'edit', null, null, $admin['uuid'] ?? null);

        // Emit event
        global $eventManager;
        if (isset($eventManager) && $eventManager !== null) {
            $eventManager->emit(
                SpellsEvent::onSpellVariableUpdated(),
                [
                    'variable' => $var,
                    'updated_data' => $data,
                ]
            );
        }

        return ApiResponse::success(['variable' => $var], 'Variable updated', 200);
    }

    #[OA\Delete(
        path: '/api/admin/spell-variables/{id}',
        summary: 'Delete spell variable',
        description: 'Delete an existing spell variable.',
        tags: ['Admin - Spells'],
        parameters: [
            new OA\Parameter(
                name: 'id',
                in: 'path',
                description: 'Variable ID',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Variable deleted successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'message', type: 'string', description: 'Success message'),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Failed to delete variable'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden - Insufficient permissions'),
            new OA\Response(response: 404, description: 'Variable not found'),
        ]
    )]
    public function deleteVariable(Request $request, int $id): Response
    {
        $var = SpellVariable::getVariableById($id);
        if (!$var) {
            return ApiResponse::error('Variable not found', 'VARIABLE_NOT_FOUND', 404);
        }
        $admin = $request->attributes->get('user');
        $versionLock = SpellVersionService::lockSpell((int) $var['spell_id']);
        SpellVersionService::ensureBaseline((int) $var['spell_id'], $admin['uuid'] ?? null);
        $success = SpellVariable::deleteVariable($id);
        if (!$success) {
            return ApiResponse::error('Failed to delete variable', 'VARIABLE_DELETE_FAILED', 400);
        }
        SpellVersionService::record((int) $var['spell_id'], 'edit', null, null, $admin['uuid'] ?? null);

        // Emit event
        global $eventManager;
        if (isset($eventManager) && $eventManager !== null) {
            $eventManager->emit(
                SpellsEvent::onSpellVariableDeleted(),
                [
                    'variable' => $var,
                ]
            );
        }

        return ApiResponse::success([], 'Variable deleted', 200);
    }

    #[OA\Get(
        path: '/api/admin/spells/online/list',
        summary: 'List online spells',
        description: 'Retrieve spells from the online FeatherPanel spell registry with search and pagination.',
        tags: ['Admin - Spells'],
        parameters: [
            new OA\Parameter(
                name: 'q',
                in: 'query',
                description: 'Search query',
                required: false,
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
                schema: new OA\Schema(type: 'integer', minimum: 1, default: 20)
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Online spells retrieved successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'spells', type: 'array', items: new OA\Items(ref: '#/components/schemas/OnlineSpell')),
                        new OA\Property(property: 'pagination', type: 'object', description: 'Pagination information'),
                    ]
                )
            ),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden - Insufficient permissions'),
            new OA\Response(response: 500, description: 'Failed to fetch online spell list or invalid response'),
        ]
    )]
    public function onlineList(Request $request): Response
    {
        try {
            $q = trim((string) (self::scalarQuery($request, 'q') ?? ''));
            $page = (int) (self::scalarQuery($request, 'page') ?? 1);
            $perPage = (int) (self::scalarQuery($request, 'per_page') ?? 20);
            $category = trim((string) (self::scalarQuery($request, 'category') ?? ''));
            $channel = trim((string) (self::scalarQuery($request, 'channel') ?? ''));
            $sort = trim((string) (self::scalarQuery($request, 'sort') ?? ''));

            $mythicResult = $this->tryMythicEggsList($q, $page, $perPage, $category, $channel, $sort);
            if ($mythicResult !== null) {
                return $mythicResult;
            }

            // Fallback: Pterodactyl eggs API
            $cacheKey = 'pterodactyl_eggs_list';
            $allEggs = \App\Cache\Cache::get($cacheKey);

            if ($allEggs === null) {
                $url = 'https://eggs.pterodactyl.io/api/eggs.json';

                $context = stream_context_create([
                    'http' => [
                        'timeout' => 10,
                        'ignore_errors' => true,
                        'user_agent' => 'FeatherPanel/1.0',
                    ],
                ]);

                $response = @file_get_contents($url, false, $context);
                if ($response === false) {
                    return ApiResponse::error('Failed to fetch Pterodactyl eggs store', 'ONLINE_LIST_FETCH_FAILED', 500);
                }

                $allEggs = json_decode($response, true);
                if (!is_array($allEggs)) {
                    return ApiResponse::error('Invalid response from eggs store', 'ONLINE_LIST_INVALID', 500);
                }

                \App\Cache\Cache::put($cacheKey, $allEggs, 60);
            }

            $filteredEggs = $allEggs;
            if ($category !== '') {
                $filteredEggs = array_filter($filteredEggs, function ($egg) use ($category) {
                    return strcasecmp($egg['category'] ?? '', $category) === 0;
                });
                $filteredEggs = array_values($filteredEggs);
            }

            if ($q !== '') {
                $filteredEggs = array_filter($filteredEggs, function ($egg) use ($q) {
                    return stripos($egg['name'] ?? '', $q) !== false
                        || stripos($egg['description'] ?? '', $q) !== false
                        || stripos($egg['category'] ?? '', $q) !== false
                        || stripos($egg['id'] ?? '', $q) !== false;
                });
                $filteredEggs = array_values($filteredEggs);
            }

            $total = count($filteredEggs);
            $totalPages = (int) ceil($total / max(1, $perPage));
            $offset = ($page - 1) * $perPage;
            $paginatedEggs = array_slice($filteredEggs, $offset, $perPage);

            $onlineSpells = array_map(static function (array $egg): array {
                $author = 'Pterodactyl';
                if (isset($egg['repo']) && preg_match('/github\.com\/([^\/]+)/', $egg['repo'], $matches)) {
                    $author = $matches[1];
                }

                return [
                    'id' => null,
                    'identifier' => $egg['id'] ?? '',
                    'name' => $egg['name'] ?? '',
                    'description' => $egg['description'] ?? null,
                    'icon' => null,
                    'website' => $egg['repo'] ?? null,
                    'author' => $author,
                    'author_email' => null,
                    'maintainers' => [],
                    'tags' => [$egg['category'] ?? 'unknown'],
                    'verified' => true,
                    'downloads' => 0,
                    'created_at' => $egg['lastUpdated'] ?? null,
                    'updated_at' => $egg['lastUpdated'] ?? null,
                    'latest_version' => [
                        'version' => null,
                        'download_url' => $egg['downloadUrl'] ?? null,
                        'file_size' => null,
                        'created_at' => $egg['lastUpdated'] ?? null,
                    ],
                ];
            }, $paginatedEggs);

            $pagination = [
                'current_page' => $page,
                'total_pages' => $totalPages,
                'total_records' => $total,
                'per_page' => $perPage,
                'has_next' => $page < $totalPages,
                'has_prev' => $page > 1,
            ];

            return ApiResponse::success([
                'spells' => $onlineSpells,
                'pagination' => $pagination,
                'source' => 'pterodactyl',
            ], 'Online spells fetched', 200);
        } catch (\Exception $e) {
            return ApiResponse::error('Failed to fetch online spells: ' . $e->getMessage(), 'INTERNAL_SERVER_ERROR', 500);
        }
    }

    #[OA\Post(
        path: '/api/admin/spells/online/install',
        summary: 'Install spell from online registry',
        description: 'Install a spell from the online FeatherPanel spell registry with comprehensive validation, variable import, and metadata preservation.',
        tags: ['Admin - Spells'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/OnlineSpellInstall')
        ),
        responses: [
            new OA\Response(
                response: 201,
                description: 'Spell installed successfully from online repository',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'spell', ref: '#/components/schemas/Spell'),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Invalid identifier, invalid realm ID, invalid JSON format, or failed to create spell'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden - Insufficient permissions'),
            new OA\Response(response: 404, description: 'Realm not found or spell not found in registry'),
            new OA\Response(response: 500, description: 'Failed to download spell JSON'),
        ]
    )]
    public function onlineInstall(Request $request): Response
    {
        try {
            $body = json_decode($request->getContent(), true);
            $identifier = $body['identifier'] ?? null;
            $realmId = $body['realm_id'] ?? null;

            if (!$identifier) {
                return ApiResponse::error('Invalid identifier', 'INVALID_IDENTIFIER', 400);
            }

            if (!$realmId || !is_numeric($realmId)) {
                return ApiResponse::error('Missing or invalid realm ID', 'INVALID_REALM_ID', 400);
            }

            // Validate realm exists
            $realm = Realm::getById((int) $realmId);
            if (!$realm) {
                return ApiResponse::error('Realm not found', 'REALM_NOT_FOUND', 404);
            }

            $fileContent = null;
            $match = null;
            $installedFromCloud = false;

            // Prefer Mythic Eggs API download when available
            try {
                $config = App::getInstance(true)->getConfig();
                if (($config->getSetting(ConfigInterface::FEATHERCLOUD_EGGS_ENABLED, 'true') ?? 'true') === 'true') {
                    $client = new \App\Services\FeatherCloud\MythicEggsClient();
                    $fileContent = $client->downloadEgg($identifier);
                    $installedFromCloud = true;
                    $match = [
                        'id' => $identifier,
                        'display_name' => $identifier,
                        'author' => 'Mythic',
                        'description' => '',
                    ];
                }
            } catch (\Throwable $e) {
                App::getInstance(true)->getLogger()->debug('Mythic egg download unavailable, falling back: ' . $e->getMessage());
            }

            if ($fileContent === null) {
                $storeUrl = 'https://eggs.pterodactyl.io/api/eggs.json';
                $context = stream_context_create([
                    'http' => [
                        'timeout' => 15,
                        'ignore_errors' => true,
                        'user_agent' => 'FeatherPanel/1.0',
                    ],
                ]);

                $storeResp = @file_get_contents($storeUrl, false, $context);
                if ($storeResp === false) {
                    return ApiResponse::error('Failed to fetch Pterodactyl eggs store', 'EGGS_STORE_FETCH_FAILED', 500);
                }

                $allEggs = json_decode($storeResp, true);
                if (!is_array($allEggs)) {
                    return ApiResponse::error('Invalid eggs store format', 'INVALID_EGGS_STORE', 500);
                }

                foreach ($allEggs as $egg) {
                    if (($egg['id'] ?? '') === $identifier) {
                        $match = $egg;
                        break;
                    }
                }

                if (!$match || !isset($match['downloadUrl'])) {
                    App::getInstance(true)->getLogger()->error('Egg installation failed for identifier: ' . $identifier);

                    return ApiResponse::error("Egg '$identifier' not found in Pterodactyl store", 'EGG_NOT_FOUND', 404);
                }

                $downloadUrl = $match['downloadUrl'];
                $fileContent = @file_get_contents($downloadUrl, false, $context);
                if ($fileContent === false) {
                    return ApiResponse::error('Failed to download egg JSON', 'EGG_DOWNLOAD_FAILED', 500);
                }
            }

            // Parse the downloaded egg (PTDL or Pelican, JSON or YAML)
            try {
                $jsonData = EggImportParser::parse($fileContent)['data'];
                $jsonData = self::normalizeSpellImportJson($jsonData);
            } catch (EggImportException $e) {
                return ApiResponse::error($e->getMessage(), $e->getErrorCode(), 400);
            } catch (\InvalidArgumentException $e) {
                return ApiResponse::error($e->getMessage(), 'INVALID_EGG', 400);
            }

            // Map JSON data to spell format
            $spellData = self::mapImportJsonToSpellData($jsonData, (int) $realmId, [
                'name' => $jsonData['name'] ?? $match['display_name'] ?? $match['name'] ?? 'Imported Spell',
                'author' => $jsonData['author'] ?? $match['author'] ?? 'Unknown',
                'description' => $jsonData['description'] ?? $match['description'] ?? '',
            ]);

            // Preserve original UUID if it exists in FeatherPanel metadata or legacy raw exports
            $originalUuid = $jsonData['_featherpanel']['spell_metadata']['uuid'] ?? $jsonData['uuid'] ?? null;
            if (is_string($originalUuid) && $originalUuid !== '') {
                $existingSpell = Spell::getSpellByUuid($originalUuid);
                if (!$existingSpell) {
                    $spellData['uuid'] = $originalUuid;
                }
            }

            // Create spell
            $spellId = Spell::createSpell($spellData);
            if (!$spellId) {
                return ApiResponse::error('Failed to create spell from online installation', 'ONLINE_INSTALL_CREATE_FAILED', 400);
            }

            // Import variables if present
            $importedVariablesCount = 0;
            $skippedVariablesCount = 0;
            if (isset($jsonData['variables']) && is_array($jsonData['variables'])) {
                foreach ($jsonData['variables'] as $var) {
                    // Validate required fields exist and name/env_variable are not empty
                    // Note: description and default_value can be empty strings (valid in Pterodactyl)
                    $missingFields = [];

                    if (!isset($var['name']) || trim((string) $var['name']) === '') {
                        $missingFields[] = 'name';
                    }
                    if (!isset($var['env_variable']) || trim((string) $var['env_variable']) === '') {
                        $missingFields[] = 'env_variable';
                    }
                    if (!isset($var['description'])) {
                        $missingFields[] = 'description';
                    }
                    if (!isset($var['default_value'])) {
                        $missingFields[] = 'default_value';
                    }

                    if (!empty($missingFields)) {
                        App::getInstance(true)->getLogger()->warning(
                            'Skipping variable during online install: missing required fields (' . implode(', ', $missingFields) . '). Variable data: ' . json_encode($var)
                        );
                        ++$skippedVariablesCount;
                        continue;
                    }

                    $variableData = [
                        'spell_id' => $spellId,
                        'name' => trim($var['name']),
                        'description' => $var['description'], // Allow empty string
                        'env_variable' => trim($var['env_variable']),
                        'default_value' => $var['default_value'], // Allow empty string
                        'user_viewable' => isset($var['user_viewable']) ? ($var['user_viewable'] ? 'true' : 'false') : 'true',
                        'user_editable' => isset($var['user_editable']) ? ($var['user_editable'] ? 'true' : 'false') : 'true',
                        'rules' => $var['rules'] ?? '',
                        'field_type' => $var['field_type'] ?? 'text',
                    ];

                    $varId = SpellVariable::createVariable($variableData);
                    if ($varId) {
                        ++$importedVariablesCount;
                    } else {
                        App::getInstance(true)->getLogger()->error(
                            'Failed to create variable during online install: ' . ($var['env_variable'] ?? 'unknown') . '. Variable data: ' . json_encode($var)
                        );
                        ++$skippedVariablesCount;
                    }
                }
            }

            $admin = $request->attributes->get('user');
            SpellVersionService::markInstalled((int) $spellId, $installedFromCloud ? (string) $identifier : null, null);
            SpellVersionService::record((int) $spellId, 'install', 'Installed from ' . ($installedFromCloud ? 'FeatherCloud' : 'the online catalog'), null, $admin['uuid'] ?? null);
            $spell = Spell::getSpellById($spellId);

            if ($skippedVariablesCount > 0) {
                App::getInstance(true)->getLogger()->warning(
                    "Online spell install completed with warnings: {$importedVariablesCount} variables imported, {$skippedVariablesCount} variables skipped. Spell: " . $spell['name']
                );
            }

            // Log activity
            $admin = $request->attributes->get('user');
            Activity::createActivity([
                'user_uuid' => $admin['uuid'] ?? null,
                'name' => 'online_install_spell',
                'context' => 'Installed spell from online repository: ' . $spell['name'],
                'ip_address' => CloudFlareRealIP::getRealIP(),
            ]);

            return ApiResponse::success(['spell' => $spell], 'Spell installed successfully from online repository', 201);
        } catch (\Exception $e) {
            return ApiResponse::error('Failed to install spell from online repository: ' . $e->getMessage(), 'INTERNAL_SERVER_ERROR', 500);
        }
    }

    /**
     * Spell columns and variables for egg file content, the same way an import maps them.
     * Used by version checks to compare and apply upstream versions.
     *
     * @return array{spell: array<string, mixed>, variables: list<array<string, mixed>>}
     */
    public static function mapEggToSpellData(array $parsedEgg, int $realmId): array
    {
        $json = self::normalizeSpellImportJson($parsedEgg);

        return [
            'spell' => self::mapImportJsonToSpellData($json, $realmId),
            'variables' => is_array($json['variables'] ?? null) ? array_values($json['variables']) : [],
        ];
    }

    /**
     * Create a spell (and its variables) from egg file content.
     */
    private function importFromContent(Request $request, int $realmId, string $content, ?string $sourceUrl = null): Response
    {
        try {
            $parsed = EggImportParser::parse($content);
            $jsonData = $parsed['data'];
            if ($sourceUrl !== null && empty($jsonData['meta']['update_url'])) {
                $jsonData['meta']['update_url'] = $sourceUrl;
            }
            $jsonData = self::normalizeSpellImportJson($jsonData);
        } catch (EggImportException $e) {
            return ApiResponse::error($e->getMessage(), $e->getErrorCode(), 400);
        } catch (\InvalidArgumentException $e) {
            return ApiResponse::error($e->getMessage(), 'INVALID_EGG', 400);
        }
        $warnings = $parsed['warnings'];

        $admin = $request->attributes->get('user');

        // Map JSON data to spell format
        $spellData = self::mapImportJsonToSpellData($jsonData, $realmId);

        // Preserve original UUID if it exists in FeatherPanel metadata or legacy raw exports
        $originalUuid = $jsonData['_featherpanel']['spell_metadata']['uuid'] ?? $jsonData['uuid'] ?? null;
        if (is_string($originalUuid) && $originalUuid !== '') {
            $existingSpell = Spell::getSpellByUuid($originalUuid);
            if (!$existingSpell) {
                $spellData['uuid'] = $originalUuid;
            }
        }

        // Preserve original metadata if available
        $importMetadata = null;
        if (isset($jsonData['_featherpanel'])) {
            $importMetadata = [
                'original_export_info' => $jsonData['_featherpanel']['export_info'] ?? null,
                'original_spell_metadata' => $jsonData['_featherpanel']['spell_metadata'] ?? null,
                'import_info' => [
                    'imported_by' => $admin['username'] ?? 'Unknown',
                    'imported_at' => date('Y-m-d H:i:s'),
                    'panel_version' => '1.0.0',
                    'import_format_version' => '1.0',
                ],
            ];
        }

        // Create spell
        $spellId = Spell::createSpell($spellData);
        if (!$spellId) {
            return ApiResponse::error('Failed to create spell from import', 'IMPORT_CREATE_FAILED', 400);
        }

        // Import variables if present
        $importedVariablesCount = 0;
        $skippedVariablesCount = 0;
        if (isset($jsonData['variables']) && is_array($jsonData['variables'])) {
            foreach ($jsonData['variables'] as $var) {
                // Validate required fields exist and name/env_variable are not empty
                // Note: description and default_value can be empty strings (valid in Pterodactyl)
                $missingFields = [];

                if (!isset($var['name']) || trim((string) $var['name']) === '') {
                    $missingFields[] = 'name';
                }
                if (!isset($var['env_variable']) || trim((string) $var['env_variable']) === '') {
                    $missingFields[] = 'env_variable';
                }
                if (!isset($var['description'])) {
                    $missingFields[] = 'description';
                }
                if (!isset($var['default_value'])) {
                    $missingFields[] = 'default_value';
                }

                if (!empty($missingFields)) {
                    App::getInstance(true)->getLogger()->warning(
                        'Skipping variable during import: missing required fields (' . implode(', ', $missingFields) . '). Variable data: ' . json_encode($var)
                    );
                    ++$skippedVariablesCount;
                    continue;
                }

                $variableData = [
                    'spell_id' => $spellId,
                    'name' => trim($var['name']),
                    'description' => $var['description'], // Allow empty string
                    'env_variable' => trim($var['env_variable']),
                    'default_value' => $var['default_value'], // Allow empty string
                    'user_viewable' => isset($var['user_viewable']) ? ($var['user_viewable'] ? 'true' : 'false') : 'true',
                    'user_editable' => isset($var['user_editable']) ? ($var['user_editable'] ? 'true' : 'false') : 'true',
                    'rules' => $var['rules'] ?? '',
                    'field_type' => $var['field_type'] ?? 'text',
                ];

                $varId = SpellVariable::createVariable($variableData);
                if ($varId) {
                    ++$importedVariablesCount;
                } else {
                    App::getInstance(true)->getLogger()->error(
                        'Failed to create variable during import: ' . ($var['env_variable'] ?? 'unknown') . '. Variable data: ' . json_encode($var)
                    );
                    ++$skippedVariablesCount;
                }
            }
        }

        // A URL import is the version its update URL serves right now.
        SpellVersionService::markInstalled((int) $spellId, null, $sourceUrl !== null && ($spellData['update_url'] ?? null) === $sourceUrl ? $content : null);
        SpellVersionService::record((int) $spellId, 'import', 'Imported' . ($sourceUrl !== null ? ' from ' . $sourceUrl : ' from file'), null, $admin['uuid'] ?? null);
        $spell = Spell::getSpellById($spellId);

        if ($skippedVariablesCount > 0) {
            App::getInstance(true)->getLogger()->warning(
                "Spell import completed with warnings: {$importedVariablesCount} variables imported, {$skippedVariablesCount} variables skipped. Spell: " . $spell['name']
            );
        }

        // Log activity with metadata information
        $logContext = 'Imported spell: ' . $spell['name'];
        if ($importMetadata && isset($importMetadata['original_export_info']['exported_by'])) {
            $logContext .= ' (originally exported by: ' . $importMetadata['original_export_info']['exported_by'] . ')';
        }

        Activity::createActivity([
            'user_uuid' => $admin['uuid'] ?? null,
            'name' => 'import_spell',
            'context' => $logContext . ' [' . $parsed['format'] . ($sourceUrl !== null ? ' from ' . $sourceUrl : '') . ']',
            'ip_address' => CloudFlareRealIP::getRealIP(),
        ]);

        return ApiResponse::success(['spell' => $spell, 'format' => $parsed['format'], 'warnings' => $warnings], 'Spell imported successfully', 201);
    }

    /**
     * Prefer Mythic Panel API /eggs when the eggs module is enabled.
     */
    private function tryMythicEggsList(string $q, int $page, int $perPage, string $category, string $channel, string $sort = ''): ?Response
    {
        try {
            $config = App::getInstance(true)->getConfig();
            if (($config->getSetting(ConfigInterface::FEATHERCLOUD_EGGS_ENABLED, 'true') ?? 'true') !== 'true') {
                return null;
            }

            $query = array_filter([
                'q' => $q !== '' ? $q : null,
                'page' => $page,
                'per_page' => $perPage,
                'category' => $category !== '' ? $category : null,
                'channel' => $channel !== '' ? $channel : null,
                'sort' => $sort !== '' ? $sort : null,
            ], static fn ($v) => $v !== null && $v !== '');

            $client = new \App\Services\FeatherCloud\MythicEggsClient();
            $payload = $client->listEggs($query);
            $eggs = is_array($payload['data'] ?? null) ? $payload['data'] : [];

            $onlineSpells = array_map(static function (array $egg): array {
                $id = (string) ($egg['id'] ?? '');
                $category = $egg['category'] ?? 'unknown';
                $downloadUrl = $egg['downloadUrl'] ?? null;

                return [
                    'id' => $egg['id'] ?? null,
                    'identifier' => $id,
                    'name' => $egg['name'] ?? $id,
                    'description' => $egg['description'] ?? null,
                    'icon' => $egg['icon'] ?? null,
                    'website' => $egg['webUrl'] ?? ($egg['repo'] ?? null),
                    'author' => $egg['author'] ?? ($egg['channelLabel'] ?? ($egg['channel'] ?? 'Mythic')),
                    'author_email' => null,
                    'maintainers' => [],
                    'tags' => is_string($category) ? [$category] : [],
                    'verified' => (bool) ($egg['isOfficial'] ?? false),
                    'downloads' => (int) ($egg['downloadCount'] ?? 0),
                    'average_rating' => $egg['averageRating'] ?? null,
                    'review_count' => $egg['reviewCount'] ?? null,
                    'channel' => $egg['channel'] ?? null,
                    'category' => is_string($category) ? $category : 'unknown',
                    'created_at' => $egg['approvedAt'] ?? null,
                    'updated_at' => $egg['lastUpdated'] ?? null,
                    'latest_version' => [
                        'version' => null,
                        'download_url' => is_string($downloadUrl) ? $downloadUrl : null,
                        'file_size' => null,
                        'created_at' => $egg['lastUpdated'] ?? null,
                    ],
                    'source' => 'mythic',
                    'hasCatalogContent' => (bool) ($egg['hasCatalogContent'] ?? true),
                ];
            }, $eggs);

            $paginationMeta = is_array($payload['meta'] ?? null) ? $payload['meta'] : [];
            $total = (int) ($paginationMeta['total'] ?? count($onlineSpells));
            $perPageSafe = max(1, $perPage);
            $totalPages = (int) ($paginationMeta['last_page'] ?? max(1, (int) ceil($total / $perPageSafe)));
            $currentPage = (int) ($paginationMeta['page'] ?? $page);

            return ApiResponse::success([
                'spells' => $onlineSpells,
                'pagination' => [
                    'current_page' => $currentPage,
                    'total_pages' => $totalPages,
                    'total_records' => $total,
                    'per_page' => (int) ($paginationMeta['per_page'] ?? $perPage),
                    'has_next' => $currentPage < $totalPages,
                    'has_prev' => $currentPage > 1,
                ],
                'source' => 'mythic',
            ], 'Online spells fetched from Mythic', 200);
        } catch (\Throwable $e) {
            App::getInstance(true)->getLogger()->warning('Mythic eggs list unavailable, falling back: ' . $e->getMessage());

            return null;
        }
    }

    /**
     * Decode a spell config field stored as JSON text for PTDL export.
     */
    private static function decodeSpellConfigField(?string $value, mixed $default): mixed
    {
        if ($value === null || trim($value) === '') {
            return $default;
        }

        $decoded = json_decode($value);
        if (json_last_error() === JSON_ERROR_NONE) {
            return $decoded ?? $default;
        }

        return $value;
    }

    /**
     * Decode a JSON field that may already be decoded or stored as a JSON string.
     */
    private static function decodeJsonField(mixed $value, mixed $default): mixed
    {
        if ($value === null || $value === '') {
            return $default;
        }

        if (is_array($value)) {
            return $value;
        }

        if (!is_string($value)) {
            return $default;
        }

        $decoded = json_decode($value, true);
        if (json_last_error() === JSON_ERROR_NONE) {
            return $decoded ?? $default;
        }

        return $default;
    }

    /**
     * Normalize imported config values for database storage.
     */
    private static function encodeSpellConfigFieldForStorage(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_string($value)) {
            if (trim($value) === '') {
                return null;
            }
            // Accept native objects and legacy JSON text, including accidentally encoded text.
            for ($depth = 0; $depth < 3 && is_string($value); ++$depth) {
                $value = json_decode($value, false, 512, JSON_THROW_ON_ERROR);
            }
        }

        if (is_array($value)) {
            if ($value !== [] && array_is_list($value)) {
                throw new \InvalidArgumentException('Egg config fields must be objects, not lists.');
            }
            $value = (object) $value;
        }
        if (!is_object($value)) {
            throw new \InvalidArgumentException('Egg config files, startup and logs must be JSON objects.');
        }

        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /**
     * Normalize legacy raw API spell exports into PTDL_v2 import format.
     */
    private static function normalizeSpellImportJson(array $jsonData): array
    {
        if (isset($jsonData['meta']['version']) || isset($jsonData['config']) || isset($jsonData['scripts'])) {
            $version = $jsonData['meta']['version'] ?? 'PTDL_v2';
            if (!in_array($version, ['PTDL_v1', 'PTDL_v2'], true)) {
                throw new \InvalidArgumentException('Unsupported egg format version.');
            }
            if ($version === 'PTDL_v1') {
                $jsonData['docker_images'] = $jsonData['images'] ?? [$jsonData['image'] ?? 'nil'];
            }
            foreach (['config', 'scripts', 'meta', '_featherpanel'] as $field) {
                if (isset($jsonData[$field]) && !is_array($jsonData[$field])) {
                    throw new \InvalidArgumentException('Invalid egg ' . $field . ' structure.');
                }
            }
            if (!is_array($jsonData['docker_images'] ?? [])) {
                throw new \InvalidArgumentException('Egg Docker images must be an object or array.');
            }
            $jsonData['docker_images'] = self::normalizeDockerImages($jsonData['docker_images'] ?? []);
            foreach (['features', 'file_denylist'] as $field) {
                if (isset($jsonData[$field]) && !is_array($jsonData[$field])) {
                    throw new \InvalidArgumentException('Egg ' . $field . ' must be an array or null.');
                }
                foreach ($jsonData[$field] ?? [] as $value) {
                    if (!is_string($value)) {
                        throw new \InvalidArgumentException('Egg ' . $field . ' entries must be strings.');
                    }
                }
            }
            foreach (['name', 'author', 'description', 'startup'] as $field) {
                if (isset($jsonData[$field]) && !is_string($jsonData[$field])) {
                    throw new \InvalidArgumentException('Egg ' . $field . ' must be a string.');
                }
            }
            if (isset($jsonData['scripts']['installation']) && !is_array($jsonData['scripts']['installation'])) {
                throw new \InvalidArgumentException('Egg installation must be an object.');
            }
            foreach (['container', 'entrypoint', 'script'] as $field) {
                if (isset($jsonData['scripts']['installation'][$field]) && !is_string($jsonData['scripts']['installation'][$field])) {
                    throw new \InvalidArgumentException('Egg installation ' . $field . ' must be a string.');
                }
            }
            if (isset($jsonData['config']['stop']) && !is_string($jsonData['config']['stop'])) {
                throw new \InvalidArgumentException('Egg config.stop must be a string.');
            }
            foreach (['files', 'startup', 'logs'] as $field) {
                try {
                    $jsonData['config'][$field] = self::encodeSpellConfigFieldForStorage($jsonData['config'][$field] ?? null);
                } catch (\JsonException $e) {
                    throw new \InvalidArgumentException('Invalid JSON in egg config.' . $field, 0, $e);
                }
            }
            if (isset($jsonData['variables']) && !is_array($jsonData['variables'])) {
                throw new \InvalidArgumentException('Egg variables must be an array.');
            }
            foreach ($jsonData['variables'] ?? [] as $index => $variable) {
                if (!is_array($variable)) {
                    throw new \InvalidArgumentException('Each egg variable must be an object.');
                }
                foreach (['name', 'env_variable'] as $field) {
                    if (!is_string($variable[$field] ?? null) || trim($variable[$field]) === '') {
                        throw new \InvalidArgumentException('Egg variable ' . $field . ' is required.');
                    }
                }
                foreach (['description', 'default_value', 'rules', 'field_type'] as $field) {
                    if (isset($variable[$field]) && !is_scalar($variable[$field])) {
                        throw new \InvalidArgumentException('Invalid egg variable ' . $field . '.');
                    }
                }
                $variable['description'] = (string) ($variable['description'] ?? '');
                $variable['default_value'] = (string) ($variable['default_value'] ?? '');
                $variable['field_type'] = $jsonData['_featherpanel']['variable_field_types'][$variable['env_variable']]
                    ?? $variable['field_type'] ?? 'text';
                foreach (['user_viewable', 'user_editable'] as $field) {
                    $variable[$field] = filter_var($variable[$field] ?? false, FILTER_VALIDATE_BOOLEAN);
                }
                $jsonData['variables'][$index] = $variable;
            }

            return $jsonData;
        }

        $metadata = array_filter([
            'uuid' => $jsonData['uuid'] ?? null,
            'script_is_privileged' => isset($jsonData['script_is_privileged']) ? (bool) $jsonData['script_is_privileged'] : null,
            'force_outgoing_ip' => isset($jsonData['force_outgoing_ip']) ? (bool) $jsonData['force_outgoing_ip'] : null,
            'config_from' => $jsonData['config_from'] ?? null,
            'copy_script_from' => $jsonData['copy_script_from'] ?? null,
            'default_docker_image' => $jsonData['default_docker_image'] ?? null,
        ], static fn ($value) => $value !== null);

        return self::normalizeSpellImportJson([
            'meta' => [
                'update_url' => $jsonData['update_url'] ?? null,
                'version' => 'PTDL_v2',
            ],
            'name' => $jsonData['name'] ?? 'Imported Spell',
            'author' => $jsonData['author'] ?? 'Unknown',
            'description' => $jsonData['description'] ?? '',
            'features' => self::decodeJsonField($jsonData['features'] ?? null, []),
            'docker_images' => self::decodeJsonField($jsonData['docker_images'] ?? null, []),
            'file_denylist' => self::decodeJsonField($jsonData['file_denylist'] ?? null, []),
            'startup' => $jsonData['startup'] ?? null,
            'config' => [
                'files' => $jsonData['config_files'] ?? null,
                'startup' => $jsonData['config_startup'] ?? null,
                'logs' => $jsonData['config_logs'] ?? null,
                'stop' => is_string($jsonData['config_stop'] ?? null) && trim($jsonData['config_stop']) !== ''
                    ? $jsonData['config_stop']
                    : 'stop',
            ],
            'scripts' => [
                'installation' => [
                    'container' => $jsonData['script_container'] ?? 'alpine:3.4',
                    'entrypoint' => $jsonData['script_entry'] ?? 'ash',
                    'script' => $jsonData['script_install'] ?? '',
                ],
            ],
            'variables' => is_array($jsonData['variables'] ?? null) ? $jsonData['variables'] : [],
            '_featherpanel' => $metadata === [] ? [] : ['spell_metadata' => $metadata],
        ]);
    }

    private static function normalizeDockerImages(array $images): array
    {
        $result = [];
        foreach ($images as $label => $image) {
            if (!is_string($image) || trim($image) === '') {
                throw new \InvalidArgumentException('Egg Docker images must contain image names.');
            }
            $result[is_int($label) ? $image : $label] = $image;
        }

        return $result;
    }

    private static function buildExportData(array $spell, array $variables, array $admin = []): array
    {
        $features = self::decodeJsonField($spell['features'] ?? null, []);
        $dockerImages = self::decodeJsonField($spell['docker_images'] ?? null, []);
        $fileDenylist = self::decodeJsonField($spell['file_denylist'] ?? null, []);
        $dockerImageMap = self::normalizeDockerImages(is_array($dockerImages) ? $dockerImages : []);
        $defaultImage = Spell::resolveDefaultDockerImage($spell);
        $defaultKey = array_search($defaultImage, $dockerImageMap, true);
        if ($defaultKey !== false) {
            $dockerImageMap = [$defaultKey => $dockerImageMap[$defaultKey]] + $dockerImageMap;
        }

        // Build export data structure matching the import format
        $exportData = [
            '_comment' => 'DO NOT EDIT: FILE GENERATED AUTOMATICALLY BY FEATHERPANEL',
            'meta' => [
                'update_url' => $spell['update_url'],
                'version' => 'PTDL_v2',
            ],
            'exported_at' => date('c'), // ISO 8601 format
            'name' => $spell['name'],
            'author' => $spell['author'],
            'description' => $spell['description'],
            'features' => is_array($features) ? array_values($features) : [],
            'docker_images' => (object) $dockerImageMap,
            'file_denylist' => is_array($fileDenylist) ? array_values($fileDenylist) : [],
            'startup' => $spell['startup'],
            'config' => [
                'files' => self::encodeSpellConfigFieldForStorage($spell['config_files'] ?? '{}') ?? '{}',
                'startup' => self::encodeSpellConfigFieldForStorage($spell['config_startup'] ?? '{}') ?? '{}',
                'logs' => self::encodeSpellConfigFieldForStorage($spell['config_logs'] ?? '{}') ?? '{}',
                'stop' => is_string($spell['config_stop'] ?? null) && trim($spell['config_stop']) !== ''
                    ? $spell['config_stop']
                    : 'stop',
            ],
            'scripts' => [
                'installation' => [
                    'container' => $spell['script_container'] ?? 'alpine:3.4',
                    'entrypoint' => $spell['script_entry'] ?? 'ash',
                    'script' => $spell['script_install'] ?? '',
                ],
            ],
            'variables' => [],
            // FeatherPanel-specific metadata (won't affect import compatibility)
            '_featherpanel' => [
                'export_info' => [
                    'exported_by' => $admin['username'] ?? 'Unknown',
                    'exported_at' => date('Y-m-d H:i:s'),
                    'panel_version' => '1.0.0', // You can make this dynamic
                    'export_format_version' => '1.0',
                ],
                'spell_metadata' => [
                    'uuid' => $spell['uuid'],
                    'realm_id' => $spell['realm_id'],
                    'realm_name' => $spell['realm_name'] ?? 'Unknown',
                    'created_at' => $spell['created_at'],
                    'updated_at' => $spell['updated_at'],
                    'script_is_privileged' => (bool) $spell['script_is_privileged'],
                    'force_outgoing_ip' => (bool) $spell['force_outgoing_ip'],
                    'config_from' => $spell['config_from'],
                    'copy_script_from' => $spell['copy_script_from'],
                    'default_docker_image' => Spell::resolveDefaultDockerImage($spell),
                ],
                'variables_count' => count($variables),
                'features_count' => is_array($features) ? count($features) : 0,
                'docker_images_count' => is_array($dockerImages) ? count($dockerImages) : 0,
            ],
        ];

        // Add variables to export data
        foreach ($variables as $variable) {
            $exportData['variables'][] = [
                'name' => $variable['name'],
                'description' => $variable['description'],
                'env_variable' => $variable['env_variable'],
                'default_value' => $variable['default_value'],
                'user_viewable' => (bool) $variable['user_viewable'],
                'user_editable' => (bool) $variable['user_editable'],
                'rules' => $variable['rules'],
            ];
            $exportData['_featherpanel']['variable_field_types'][$variable['env_variable']] = $variable['field_type'] ?? 'text';
        }

        return $exportData;
    }

    private static function normalizeEditorConfig(array $data): array
    {
        foreach (['config_files', 'config_startup', 'config_logs'] as $field) {
            if (array_key_exists($field, $data)) {
                $data[$field] = self::encodeSpellConfigFieldForStorage($data[$field]);
            }
        }
        foreach (['config_from', 'copy_script_from'] as $field) {
            if (array_key_exists($field, $data) && ($data[$field] === 0 || $data[$field] === '0' || $data[$field] === '')) {
                $data[$field] = null;
            }
        }

        return $data;
    }

    private static function validateInheritance(array $spell, int $id = 0): ?string
    {
        $lookup = [];
        $visit = static function (array $current, array $path) use (&$visit, &$lookup, $spell): ?string {
            foreach (['config_from', 'copy_script_from'] as $field) {
                $parentId = (int) ($current[$field] ?? 0);
                if ($parentId <= 0) {
                    continue;
                }
                if (isset($path[$parentId])) {
                    return 'Spell inheritance must not contain a cycle.';
                }
                if (!array_key_exists($parentId, $lookup)) {
                    $lookup[$parentId] = Spell::getSpellById($parentId);
                }
                $parent = $lookup[$parentId];
                if (!$parent || (int) $parent['realm_id'] !== (int) $spell['realm_id']) {
                    return 'Inherited spells must exist in the same realm.';
                }
                $nextPath = $path;
                $nextPath[$parentId] = true;
                if ($error = $visit($parent, $nextPath)) {
                    return $error;
                }
            }

            return null;
        };

        return $visit($spell, $id > 0 ? [$id => true] : []);
    }

    /**
     * Map imported JSON (PTDL_v2 or legacy raw export) to spell database fields.
     */
    private static function mapImportJsonToSpellData(array $jsonData, int $realmId, array $overrides = []): array
    {
        $jsonData = self::normalizeSpellImportJson($jsonData);
        $metadata = $jsonData['_featherpanel']['spell_metadata'] ?? [];

        $spellData = [
            'realm_id' => $realmId,
            'uuid' => Spell::generateUuid(),
            'name' => $overrides['name'] ?? $jsonData['name'] ?? 'Imported Spell',
            'author' => $overrides['author'] ?? $jsonData['author'] ?? 'Unknown',
            'description' => $overrides['description'] ?? $jsonData['description'] ?? '',
            'features' => isset($jsonData['features']) && $jsonData['features'] !== null ? json_encode($jsonData['features']) : null,
            'docker_images' => isset($jsonData['docker_images']) && $jsonData['docker_images'] !== null ? json_encode($jsonData['docker_images']) : null,
            'file_denylist' => isset($jsonData['file_denylist']) && $jsonData['file_denylist'] !== null ? json_encode($jsonData['file_denylist']) : null,
            'update_url' => $jsonData['meta']['update_url'] ?? null,
            'config_files' => self::encodeSpellConfigFieldForStorage($jsonData['config']['files'] ?? null),
            'config_startup' => self::encodeSpellConfigFieldForStorage($jsonData['config']['startup'] ?? null),
            'config_logs' => self::encodeSpellConfigFieldForStorage($jsonData['config']['logs'] ?? null),
            'config_stop' => is_string($jsonData['config']['stop'] ?? null) && trim($jsonData['config']['stop']) !== ''
                ? $jsonData['config']['stop']
                : 'stop',
            'startup' => $jsonData['startup'] ?? null,
            'script_container' => $jsonData['scripts']['installation']['container'] ?? 'alpine:3.4',
            'script_entry' => $jsonData['scripts']['installation']['entrypoint'] ?? 'ash',
            'script_is_privileged' => $metadata['script_is_privileged'] ?? true,
            'script_install' => $jsonData['scripts']['installation']['script'] ?? null,
            'force_outgoing_ip' => $metadata['force_outgoing_ip'] ?? false,
        ];

        $spellData['default_docker_image'] = Spell::sanitizeDefaultDockerImage(
            is_string($metadata['default_docker_image'] ?? null) ? $metadata['default_docker_image'] : null,
            $spellData['docker_images']
        );

        return $spellData;
    }

    /**
     * Read a query value as a scalar (arrays such as ?x[]=1 count as absent).
     */
    private static function scalarQuery(Request $request, string $key, mixed $default = null): mixed
    {
        $value = $request->query->all()[$key] ?? $default;

        return is_scalar($value) ? $value : $default;
    }
}
