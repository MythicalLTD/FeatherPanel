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
use App\Chat\Role;
use App\Chat\Activity;
use App\Chat\Database;
use App\Helpers\StepUpAuth;
use App\Helpers\ApiResponse;
use OpenApi\Attributes as OA;
use App\Config\ConfigInterface;
use App\Helpers\RoleSafeguards;
use App\Helpers\PermissionHelper;
use App\CloudFlare\CloudFlareRealIP;
use App\Plugins\Events\Events\RolesEvent;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

#[OA\Schema(
    schema: 'Role',
    type: 'object',
    properties: [
        new OA\Property(property: 'id', type: 'integer', description: 'Role ID'),
        new OA\Property(property: 'name', type: 'string', description: 'Role name'),
        new OA\Property(property: 'display_name', type: 'string', description: 'Role display name'),
        new OA\Property(property: 'color', type: 'string', description: 'Role color'),
        new OA\Property(property: 'custom_badge', type: 'string', nullable: true, description: 'Optional short label shown on user badges instead of the display name'),
        new OA\Property(property: 'badge_icon', type: 'string', nullable: true, description: 'Optional icon or image URL shown on role badges'),
        new OA\Property(property: 'created_at', type: 'string', format: 'date-time', description: 'Creation timestamp'),
        new OA\Property(property: 'updated_at', type: 'string', format: 'date-time', description: 'Last update timestamp'),
    ]
)]
#[OA\Schema(
    schema: 'RolePagination',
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
    schema: 'RoleCreate',
    type: 'object',
    required: ['name', 'display_name', 'color'],
    properties: [
        new OA\Property(property: 'name', type: 'string', description: 'Role name', minLength: 2, maxLength: 255),
        new OA\Property(property: 'display_name', type: 'string', description: 'Role display name', minLength: 2, maxLength: 255),
        new OA\Property(property: 'color', type: 'string', description: 'Role color', maxLength: 32),
        new OA\Property(property: 'custom_badge', type: 'string', nullable: true, description: 'Optional short label shown on user badges', maxLength: 64),
        new OA\Property(property: 'badge_icon', type: 'string', nullable: true, description: 'Optional icon or image URL shown on role badges', maxLength: 512),
    ]
)]
#[OA\Schema(
    schema: 'RoleUpdate',
    type: 'object',
    properties: [
        new OA\Property(property: 'name', type: 'string', description: 'Role name', minLength: 2, maxLength: 255),
        new OA\Property(property: 'display_name', type: 'string', description: 'Role display name', minLength: 2, maxLength: 255),
        new OA\Property(property: 'color', type: 'string', description: 'Role color', maxLength: 32),
        new OA\Property(property: 'custom_badge', type: 'string', nullable: true, description: 'Optional short label shown on user badges', maxLength: 64),
        new OA\Property(property: 'badge_icon', type: 'string', nullable: true, description: 'Optional icon or image URL shown on role badges', maxLength: 512),
    ]
)]
class RolesController
{
    #[OA\Get(
        path: '/api/admin/roles',
        summary: 'Get all roles',
        description: 'Retrieve a paginated list of all roles with optional search functionality.',
        tags: ['Admin - Roles'],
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
                description: 'Search term to filter roles by name or display name',
                required: false,
                schema: new OA\Schema(type: 'string')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Roles retrieved successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'roles', type: 'array', items: new OA\Items(ref: '#/components/schemas/Role')),
                        new OA\Property(property: 'pagination', ref: '#/components/schemas/RolePagination'),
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
        $roles = Role::getAll($search, $limit, $offset);
        $total = Role::getCount($search);

        $defaultRoleId = RoleSafeguards::defaultRegistrationRoleId();
        $userCounts = RoleSafeguards::userCountsByRole();
        $rootRoleIds = RoleSafeguards::rootRoleIds();
        foreach ($roles as &$listedRole) {
            $roleId = (int) $listedRole['id'];
            $listedRole['user_count'] = $userCounts[$roleId] ?? 0;
            $listedRole['grants_root'] = in_array($roleId, $rootRoleIds, true);
            $listedRole['is_default_registration'] = $defaultRoleId === $roleId;
        }
        unset($listedRole);

        $totalPages = ceil($total / $limit);
        $from = ($page - 1) * $limit + 1;
        $to = min($from + $limit - 1, $total);

        return ApiResponse::success([
            'roles' => $roles,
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
                'has_results' => count($roles) > 0,
            ],
            'default_registration_role_id' => $defaultRoleId,
        ], 'Roles fetched successfully', 200);
    }

    #[OA\Get(
        path: '/api/admin/roles/{id}',
        summary: 'Get role by ID',
        description: 'Retrieve a specific role by its ID.',
        tags: ['Admin - Roles'],
        parameters: [
            new OA\Parameter(
                name: 'id',
                in: 'path',
                description: 'Role ID',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Role retrieved successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'role', ref: '#/components/schemas/Role'),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Invalid role ID'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden - Insufficient permissions'),
            new OA\Response(response: 404, description: 'Role not found'),
        ]
    )]
    public function show(Request $request, int $id): Response
    {
        $role = Role::getById($id);
        if (!$role) {
            return ApiResponse::error('Role not found', 'ROLE_NOT_FOUND', 404);
        }

        return ApiResponse::success(['role' => $role], 'Role fetched successfully', 200);
    }

    #[OA\Put(
        path: '/api/admin/roles',
        summary: 'Create new role',
        description: 'Create a new role with name, display name, and color. Validates field lengths and data types.',
        tags: ['Admin - Roles'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/RoleCreate')
        ),
        responses: [
            new OA\Response(
                response: 201,
                description: 'Role created successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'role', ref: '#/components/schemas/Role'),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Invalid JSON, missing required fields, invalid data types, or validation errors'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden - Insufficient permissions'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to create role'),
        ]
    )]
    public function create(Request $request): Response
    {
        $data = json_decode($request->getContent(), true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($data)) {
            return ApiResponse::error('Invalid JSON in request body', 'INVALID_JSON', 400);
        }
        $requiredFields = ['name', 'display_name', 'color'];
        $missingFields = [];
        foreach ($requiredFields as $field) {
            if (!isset($data[$field]) || !is_scalar($data[$field]) || trim((string) $data[$field]) === '') {
                $missingFields[] = $field;
            }
        }
        if (!empty($missingFields)) {
            return ApiResponse::error('Missing required fields: ' . implode(', ', $missingFields), 'MISSING_REQUIRED_FIELDS');
        }
        if (!is_string($data['name']) || !is_string($data['display_name']) || !is_string($data['color'])) {
            return ApiResponse::error('Name, display_name, and color must be strings', 'INVALID_DATA_TYPE');
        }
        if (strlen($data['name']) < 2 || strlen($data['name']) > 255) {
            return ApiResponse::error('Name must be between 2 and 255 characters', 'INVALID_DATA_LENGTH');
        }
        if (strlen($data['display_name']) < 2 || strlen($data['display_name']) > 255) {
            return ApiResponse::error('Display name must be between 2 and 255 characters', 'INVALID_DATA_LENGTH');
        }
        if (strlen($data['color']) > 32) {
            return ApiResponse::error('Color must be less than 32 characters', 'INVALID_DATA_LENGTH');
        }
        if (array_key_exists('custom_badge', $data)) {
            $normalizedBadge = $this->normalizeCustomBadge($data['custom_badge']);
            if ($normalizedBadge === false) {
                return ApiResponse::error('Custom badge must be a string', 'INVALID_DATA_TYPE');
            }
            if (is_string($normalizedBadge) && strlen($normalizedBadge) > 64) {
                return ApiResponse::error('Custom badge must be less than 64 characters', 'INVALID_DATA_LENGTH');
            }
            $data['custom_badge'] = $normalizedBadge;
        }
        if (array_key_exists('badge_icon', $data)) {
            $normalizedIcon = $this->normalizeBadgeIcon($data['badge_icon']);
            if ($normalizedIcon === false) {
                return ApiResponse::error('Badge icon must be a string', 'INVALID_DATA_TYPE');
            }
            if (is_string($normalizedIcon) && strlen($normalizedIcon) > 512) {
                return ApiResponse::error('Badge icon URL must be less than 512 characters', 'INVALID_DATA_LENGTH');
            }
            $data['badge_icon'] = $normalizedIcon;
        }
        $unknownFields = Database::unknownColumns(Role::getTableName(), $data);
        if ($unknownFields !== []) {
            return ApiResponse::error('Unknown field(s): ' . implode(', ', $unknownFields), 'UNKNOWN_FIELDS', 400);
        }

        $id = Role::createRole($data);
        if (!$id) {
            return ApiResponse::error('Failed to create role', 'ROLE_CREATE_FAILED', 400);
        }
        $role = Role::getById($id);
        // Log activity
        $admin = $request->attributes->get('user');
        Activity::createActivity([
            'user_uuid' => $admin['uuid'] ?? null,
            'name' => 'create_role',
            'context' => 'Created role: ' . $role['name'],
            'ip_address' => CloudFlareRealIP::getRealIP(),
        ]);

        // Emit event
        global $eventManager;
        if (isset($eventManager) && $eventManager !== null) {
            $eventManager->emit(
                RolesEvent::onRoleCreated(),
                [
                    'role' => $role,
                    'created_by' => $admin,
                ]
            );
        }

        return ApiResponse::success(['role' => $role], 'Role created successfully', 201);
    }

    #[OA\Patch(
        path: '/api/admin/roles/{id}',
        summary: 'Update role',
        description: 'Update an existing role. Only provided fields will be updated. Validates field lengths and data types.',
        tags: ['Admin - Roles'],
        parameters: [
            new OA\Parameter(
                name: 'id',
                in: 'path',
                description: 'Role ID',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/RoleUpdate')
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'Role updated successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'role', ref: '#/components/schemas/Role'),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Invalid JSON, no data provided, invalid data types, or validation errors'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden - Insufficient permissions'),
            new OA\Response(response: 404, description: 'Role not found'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to update role'),
        ]
    )]
    public function update(Request $request, int $id): Response
    {
        $role = Role::getById($id);
        if (!$role) {
            return ApiResponse::error('Role not found', 'ROLE_NOT_FOUND', 404);
        }
        $actor = $request->attributes->get('user');
        if (!RoleSafeguards::actorMayManageRole(is_array($actor) ? $actor : null, $id)) {
            return $this->guardError(RoleSafeguards::ROLE_OUTRANKS_ACTOR);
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
        if (isset($data['name'])) {
            if (!is_string($data['name'])) {
                return ApiResponse::error('Name must be a string', 'INVALID_DATA_TYPE');
            }
            if (strlen($data['name']) < 2 || strlen($data['name']) > 255) {
                return ApiResponse::error('Name must be between 2 and 255 characters', 'INVALID_DATA_LENGTH');
            }
        }
        if (isset($data['display_name'])) {
            if (!is_string($data['display_name'])) {
                return ApiResponse::error('Display name must be a string', 'INVALID_DATA_TYPE');
            }
            if (strlen($data['display_name']) < 2 || strlen($data['display_name']) > 255) {
                return ApiResponse::error('Display name must be between 2 and 255 characters', 'INVALID_DATA_LENGTH');
            }
        }
        if (isset($data['color'])) {
            if (!is_string($data['color'])) {
                return ApiResponse::error('Color must be a string', 'INVALID_DATA_TYPE');
            }
            if (strlen($data['color']) > 32) {
                return ApiResponse::error('Color must be less than 32 characters', 'INVALID_DATA_LENGTH');
            }
        }
        if (array_key_exists('custom_badge', $data)) {
            $normalizedBadge = $this->normalizeCustomBadge($data['custom_badge']);
            if ($normalizedBadge === false) {
                return ApiResponse::error('Custom badge must be a string', 'INVALID_DATA_TYPE');
            }
            if (is_string($normalizedBadge) && strlen($normalizedBadge) > 64) {
                return ApiResponse::error('Custom badge must be less than 64 characters', 'INVALID_DATA_LENGTH');
            }
            $data['custom_badge'] = $normalizedBadge;
        }
        if (array_key_exists('badge_icon', $data)) {
            $normalizedIcon = $this->normalizeBadgeIcon($data['badge_icon']);
            if ($normalizedIcon === false) {
                return ApiResponse::error('Badge icon must be a string', 'INVALID_DATA_TYPE');
            }
            if (is_string($normalizedIcon) && strlen($normalizedIcon) > 512) {
                return ApiResponse::error('Badge icon URL must be less than 512 characters', 'INVALID_DATA_LENGTH');
            }
            $data['badge_icon'] = $normalizedIcon;
        }
        $unknownFields = Database::unknownColumns(Role::getTableName(), $data);
        if ($unknownFields !== []) {
            return ApiResponse::error('Unknown field(s): ' . implode(', ', $unknownFields), 'UNKNOWN_FIELDS', 400);
        }
        if ($data === []) {
            return ApiResponse::error('No data to update', 'NO_DATA', 400);
        }

        $success = Role::updateRole($id, $data);
        if (!$success) {
            return ApiResponse::error('Failed to update role', 'ROLE_UPDATE_FAILED', 400);
        }
        $role = Role::getById($id);
        // Log activity
        $admin = $request->attributes->get('user');
        Activity::createActivity([
            'user_uuid' => $admin['uuid'] ?? null,
            'name' => 'update_role',
            'context' => 'Updated role: ' . $role['name'],
            'ip_address' => CloudFlareRealIP::getRealIP(),
        ]);

        // Emit event
        global $eventManager;
        if (isset($eventManager) && $eventManager !== null) {
            $eventManager->emit(
                RolesEvent::onRoleUpdated(),
                [
                    'role' => $role,
                    'updated_data' => $data,
                    'updated_by' => $admin,
                ]
            );
        }

        return ApiResponse::success(['role' => $role], 'Role updated successfully', 200);
    }

    #[OA\Delete(
        path: '/api/admin/roles/{id}',
        summary: 'Delete role',
        description: 'Permanently delete a role, including the roles shipped with the panel. Anti-lockout safeguards apply: the last role, your own role, the default registration role and the last role with admin.root (for active accounts) cannot be deleted, and staff without admin.root can only delete roles whose permissions they hold. Users still assigned to the role must be moved with reassign_role_id (query or JSON body).',
        tags: ['Admin - Roles'],
        parameters: [
            new OA\Parameter(
                name: 'id',
                in: 'path',
                description: 'Role ID',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
            new OA\Parameter(
                name: 'reassign_role_id',
                in: 'query',
                description: 'Role that users assigned to the deleted role are moved to',
                required: false,
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Role deleted successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'reassigned_users', type: 'integer', description: 'Users moved to the replacement role'),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Invalid role ID or replacement role'),
            new OA\Response(response: 409, description: 'Conflict - Anti-lockout safeguard (last role, own role, default registration role, assigned users or last admin.root role)'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden - Insufficient permissions'),
            new OA\Response(response: 404, description: 'Role not found'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to delete role'),
        ]
    )]
    public function delete(Request $request, int $id): Response
    {
        $role = Role::getById($id);
        if (!$role) {
            return ApiResponse::error('Role not found', 'ROLE_NOT_FOUND', 404);
        }
        $actor = $request->attributes->get('user');
        $actor = is_array($actor) ? $actor : null;

        $reassignRoleId = $this->readReassignRoleId($request);
        if ($reassignRoleId === false) {
            return $this->guardError(RoleSafeguards::INVALID_REASSIGN_ROLE);
        }

        // Report safeguard refusals before asking for a confirmed session, so the
        // admin is never asked to confirm a change that cannot go through.
        $precheck = RoleSafeguards::evaluateDeletion($actor, $id, $reassignRoleId);
        if ($precheck['blockers'] !== []) {
            return $this->guardError($precheck['blockers'][0], [
                'blockers' => $precheck['blockers'],
                'user_count' => $precheck['user_count'],
            ]);
        }

        // Moving accounts onto a role with admin permissions hands out admin
        // access, so it needs a confirmed session just like a direct promotion.
        if (
            $reassignRoleId !== null
            && RoleSafeguards::roleUserCount($id) > 0
            && StepUpAuth::roleGrantsAdmin($reassignRoleId)
        ) {
            $reauth = StepUpAuth::require($request, StepUpAuth::ACTION_ADMIN_ROLE);
            if ($reauth !== null) {
                return $reauth;
            }
        }

        $pdo = Database::getPdoConnection();
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }
        $reassignedUsers = 0;
        try {
            // Lock every role row so two deletions cannot each pass the checks
            // against a state the other one is about to change.
            $pdo->query('SELECT id FROM ' . Role::getTableName() . ' FOR UPDATE')->fetchAll();

            $evaluation = RoleSafeguards::evaluateDeletion($actor, $id, $reassignRoleId);
            if ($evaluation['blockers'] !== []) {
                $this->rollBackOwned($pdo, $ownsTransaction);

                return $this->guardError($evaluation['blockers'][0], [
                    'blockers' => $evaluation['blockers'],
                    'user_count' => $evaluation['user_count'],
                ]);
            }

            if ($evaluation['user_count'] > 0 && $reassignRoleId !== null) {
                $move = $pdo->prepare('UPDATE featherpanel_users SET role_id = :to_role WHERE role_id = :from_role');
                $move->execute(['to_role' => $reassignRoleId, 'from_role' => $id]);
                $reassignedUsers = $move->rowCount();
            }

            // The users foreign key cascades: never delete a role that still has accounts.
            if (RoleSafeguards::roleUserCount($id) !== 0) {
                $this->rollBackOwned($pdo, $ownsTransaction);

                return $this->guardError(RoleSafeguards::ROLE_HAS_USERS);
            }

            if (!Role::deleteRole($id)) {
                $this->rollBackOwned($pdo, $ownsTransaction);

                return ApiResponse::error('Failed to delete role', 'ROLE_DELETE_FAILED', 400);
            }
            if ($ownsTransaction) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            $this->rollBackOwned($pdo, $ownsTransaction);
            App::getInstance(true)->getLogger()->error('Failed to delete role ' . $id . ': ' . $e->getMessage());

            return ApiResponse::error('Failed to delete role', 'ROLE_DELETE_FAILED', 500);
        }
        PermissionHelper::clearRolePermissionCache($id);

        $reassignedRole = $reassignedUsers > 0 ? Role::getById((int) $reassignRoleId) : null;
        $context = 'Deleted role: ' . $role['name'];
        if ($reassignedRole !== null) {
            $context .= ' (moved ' . $reassignedUsers . ' user(s) to ' . $reassignedRole['name'] . ')';
        }

        // Log activity
        Activity::createActivity([
            'user_uuid' => $actor['uuid'] ?? null,
            'name' => 'delete_role',
            'context' => $context,
            'ip_address' => CloudFlareRealIP::getRealIP(),
        ]);

        // Emit event
        global $eventManager;
        if (isset($eventManager) && $eventManager !== null) {
            $eventManager->emit(
                RolesEvent::onRoleDeleted(),
                [
                    'role' => $role,
                    'deleted_by' => $actor,
                    'reassigned_to' => $reassignedRole,
                    'reassigned_users' => $reassignedUsers,
                ]
            );
        }

        return ApiResponse::success(['reassigned_users' => $reassignedUsers], 'Role deleted successfully', 200);
    }

    #[OA\Get(
        path: '/api/admin/roles/{id}/delete-check',
        summary: 'Check role deletion',
        description: 'Report whether the acting account may delete the role, which anti-lockout safeguards block it, how many users are assigned and which roles those users may be moved to.',
        tags: ['Admin - Roles'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', description: 'Role ID', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Deletion check'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden - Insufficient permissions'),
            new OA\Response(response: 404, description: 'Role not found'),
        ]
    )]
    public function deleteCheck(Request $request, int $id): Response
    {
        $role = Role::getById($id);
        if (!$role) {
            return ApiResponse::error('Role not found', 'ROLE_NOT_FOUND', 404);
        }
        $actor = $request->attributes->get('user');
        $actor = is_array($actor) ? $actor : null;

        // Without a replacement role: lists every blocker except the choice of
        // replacement, which the admin makes in the dialog.
        $evaluation = RoleSafeguards::evaluateDeletion($actor, $id, null);
        $blockers = array_values(array_filter(
            $evaluation['blockers'],
            static fn (string $code): bool => $code !== RoleSafeguards::ROLE_HAS_USERS
        ));
        $targets = $evaluation['user_count'] > 0 ? RoleSafeguards::reassignTargets($actor, $id) : [];
        if ($evaluation['grants_root'] && $evaluation['user_count'] > 0) {
            // Deleting the last root role is only possible by moving its users to another root role.
            $rootTargets = array_values(array_filter($targets, static fn (array $target): bool => RoleSafeguards::roleGrantsRoot($target['id'])));
            if (in_array(RoleSafeguards::LAST_ROOT_ROLE, $blockers, true) && $rootTargets !== []) {
                $blockers = array_values(array_filter($blockers, static fn (string $code): bool => $code !== RoleSafeguards::LAST_ROOT_ROLE));
                $targets = $rootTargets;
            }
        }
        if ($evaluation['user_count'] > 0 && $targets === []) {
            $blockers[] = RoleSafeguards::REASSIGN_ROLE_OUTRANKS_ACTOR;
        }

        return ApiResponse::success([
            'role_id' => $id,
            'can_delete' => $blockers === [],
            'blockers' => array_map(static fn (string $code): array => [
                'code' => $code,
                'message' => RoleSafeguards::message($code),
            ], array_values(array_unique($blockers))),
            'user_count' => $evaluation['user_count'],
            'requires_reassign' => $evaluation['requires_reassign'],
            'is_default_registration' => $evaluation['is_default_registration'],
            'grants_root' => $evaluation['grants_root'],
            'is_own_role' => $evaluation['is_own_role'],
            'reassign_targets' => $targets,
        ], 'Role deletion check', 200);
    }

    #[OA\Post(
        path: '/api/admin/roles/{id}/default-registration',
        summary: 'Set default registration role',
        description: 'Make the role the one new accounts receive on sign-up (registration, SSO, OIDC, LDAP, Discord). A role with admin permissions cannot be the default, and staff without admin.root can only pick roles whose permissions they hold.',
        tags: ['Admin - Roles'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', description: 'Role ID', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Default registration role updated'),
            new OA\Response(response: 400, description: 'The role has admin permissions'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden - Insufficient permissions or role outranks the acting account'),
            new OA\Response(response: 404, description: 'Role not found'),
        ]
    )]
    public function setDefaultRegistration(Request $request, int $id): Response
    {
        $role = Role::getById($id);
        if (!$role) {
            return ApiResponse::error('Role not found', 'ROLE_NOT_FOUND', 404);
        }
        $actor = $request->attributes->get('user');
        $actor = is_array($actor) ? $actor : null;
        if (!RoleSafeguards::actorMayManageRole($actor, $id)) {
            return $this->guardError(RoleSafeguards::ROLE_OUTRANKS_ACTOR);
        }
        if (RoleSafeguards::roleHasAdminPermissions($id)) {
            return $this->guardError(RoleSafeguards::DEFAULT_ROLE_HAS_ADMIN_PERMISSIONS);
        }

        $previous = RoleSafeguards::defaultRegistrationRoleId();
        if (!App::getInstance(true)->getConfig()->setSetting(ConfigInterface::APP_DEFAULT_ROLE_ID, (string) $id)) {
            return ApiResponse::error('Failed to update the default registration role', 'DEFAULT_ROLE_UPDATE_FAILED', 500);
        }

        Activity::createActivity([
            'user_uuid' => $actor['uuid'] ?? null,
            'name' => 'update_default_role',
            'context' => 'Set default registration role: ' . $role['name'],
            'ip_address' => CloudFlareRealIP::getRealIP(),
        ]);

        return ApiResponse::success([
            'default_registration_role_id' => $id,
            'previous_default_registration_role_id' => $previous,
        ], 'Default registration role updated', 200);
    }

    #[OA\Post(
        path: '/api/admin/roles/upload-badge-icon',
        summary: 'Upload role badge icon',
        description: 'Upload an image to use as a custom icon on role badges.',
        tags: ['Admin - Roles'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType(
                mediaType: 'multipart/form-data',
                schema: new OA\Schema(
                    required: ['icon'],
                    properties: [
                        new OA\Property(property: 'icon', type: 'string', format: 'binary', description: 'Badge icon image file'),
                    ]
                )
            )
        ),
        responses: [
            new OA\Response(
                response: 201,
                description: 'Icon uploaded successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'url', type: 'string', description: 'Public URL of the uploaded icon'),
                        new OA\Property(property: 'filename', type: 'string', description: 'Filename of the uploaded icon'),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - No file provided, invalid file type, or file too large'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden - Insufficient permissions'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to save file'),
        ]
    )]
    public function uploadBadgeIcon(Request $request): Response
    {
        if (!$request->files->has('icon')) {
            return ApiResponse::error('No icon file provided', 'NO_FILE_PROVIDED', 400);
        }

        $file = $request->files->get('icon');

        if (!$file->isValid()) {
            return ApiResponse::error('Invalid file upload', 'INVALID_FILE', 400);
        }

        if ($file->getSize() > 5 * 1024 * 1024) {
            return ApiResponse::error('File size too large. Maximum size is 5MB', 'FILE_TOO_LARGE', 400);
        }

        $allowedTypes = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
        if (!in_array($file->getMimeType(), $allowedTypes, true)) {
            return ApiResponse::error('Invalid file type. Allowed types: JPG, PNG, GIF, WebP', 'INVALID_FILE_TYPE', 400);
        }

        $attachmentsDir = APP_PUBLIC . '/attachments/role-badges/';
        if (!is_dir($attachmentsDir)) {
            mkdir($attachmentsDir, 0755, true);
        }

        $extension = $file->guessExtension();
        $filename = uniqid() . '_role_badge.' . $extension;
        $filePath = $attachmentsDir . $filename;

        try {
            $file->move($attachmentsDir, $filename);
            @chmod($filePath, 0644);
        } catch (\Exception $e) {
            return ApiResponse::error('Failed to save file: ' . $e->getMessage(), 'SAVE_FAILED', 500);
        }

        $baseUrl = App::getInstance(true)->getConfig()->getSetting(ConfigInterface::APP_URL, 'https://featherpanel.mythical.systems');
        $url = rtrim($baseUrl, '/') . '/attachments/role-badges/' . $filename;

        $admin = $request->attributes->get('user');
        Activity::createActivity([
            'user_uuid' => $admin['uuid'] ?? null,
            'name' => 'upload_role_badge_icon',
            'context' => 'Uploaded role badge icon: ' . $filename,
            'ip_address' => CloudFlareRealIP::getRealIP(),
        ]);

        return ApiResponse::success([
            'url' => $url,
            'filename' => $filename,
        ], 'Icon uploaded successfully', 201);
    }

    /**
     * Read the optional replacement role for users of a deleted role.
     *
     * @return int|false|null the role id, null when none was given, false when invalid
     */
    private function readReassignRoleId(Request $request): int | false | null
    {
        $value = $request->query->get('reassign_role_id');
        if ($value === null || $value === '') {
            $body = json_decode((string) $request->getContent(), true);
            $value = is_array($body) ? ($body['reassign_role_id'] ?? null) : null;
        }
        if ($value === null || $value === '') {
            return null;
        }
        $id = filter_var($value, FILTER_VALIDATE_INT);

        return ($id === false || $id < 1) ? false : $id;
    }

    private function rollBackOwned(\PDO $pdo, bool $ownsTransaction): void
    {
        if ($ownsTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function guardError(string $code, array $extra = []): Response
    {
        return ApiResponse::error(RoleSafeguards::message($code), $code, RoleSafeguards::status($code), $extra);
    }

    private function normalizeCustomBadge(mixed $value): string | false | null
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value)) {
            return false;
        }
        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }

    private function normalizeBadgeIcon(mixed $value): string | false | null
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value)) {
            return false;
        }
        $trimmed = trim($value);
        if ($trimmed === '') {
            return null;
        }
        if (strlen($trimmed) > 512) {
            return false;
        }
        if (preg_match('#^https?://#i', $trimmed) || str_starts_with($trimmed, '/')) {
            return $trimmed;
        }

        return false;
    }
}
