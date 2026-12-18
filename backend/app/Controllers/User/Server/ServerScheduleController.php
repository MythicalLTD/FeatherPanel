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
use App\Chat\Task;
use App\Chat\Server;
use App\SubuserPermissions;
use App\Chat\ServerActivity;
use App\Chat\ServerSchedule;
use App\Helpers\ApiResponse;
use OpenApi\Attributes as OA;
use App\Chat\ServerScheduleRun;
use App\Config\ConfigInterface;
use App\Helpers\ScheduleTaskPermissions;
use App\Plugins\Events\Events\ServerEvent;
use App\Helpers\Validation\RequestValidator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use App\Services\Server\Schedules\ScheduleSteps;
use App\Plugins\Events\Events\ServerScheduleEvent;
use App\Services\Server\Schedules\ScheduleConditions;
use App\Services\Server\ScheduleContainerShellService;

#[OA\Schema(
    schema: 'ServerSchedule',
    type: 'object',
    properties: [
        new OA\Property(property: 'id', type: 'integer', description: 'Schedule ID'),
        new OA\Property(property: 'server_id', type: 'integer', description: 'Server ID'),
        new OA\Property(property: 'name', type: 'string', description: 'Schedule name'),
        new OA\Property(property: 'cron_day_of_week', type: 'string', description: 'Cron day of week expression'),
        new OA\Property(property: 'cron_month', type: 'string', description: 'Cron month expression'),
        new OA\Property(property: 'cron_day_of_month', type: 'string', description: 'Cron day of month expression'),
        new OA\Property(property: 'cron_hour', type: 'string', description: 'Cron hour expression'),
        new OA\Property(property: 'cron_minute', type: 'string', description: 'Cron minute expression'),
        new OA\Property(property: 'timezone', type: 'string', description: 'IANA timezone the cron expression is authored in (e.g. "Europe/Paris", "UTC")'),
        new OA\Property(property: 'is_active', type: 'boolean', description: 'Whether schedule is active'),
        new OA\Property(property: 'is_processing', type: 'boolean', description: 'Whether schedule is currently processing'),
        new OA\Property(property: 'only_when_online', type: 'boolean', description: 'Whether to run only when server is online'),
        new OA\Property(property: 'next_run_at', type: 'string', format: 'date-time', description: 'Next scheduled run time'),
        new OA\Property(property: 'created_at', type: 'string', format: 'date-time', description: 'Creation timestamp'),
        new OA\Property(property: 'updated_at', type: 'string', format: 'date-time', description: 'Last update timestamp'),
    ]
)]
#[OA\Schema(
    schema: 'SchedulePagination',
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
    schema: 'ScheduleCreateRequest',
    type: 'object',
    required: ['name', 'cron_day_of_week', 'cron_month', 'cron_day_of_month', 'cron_hour', 'cron_minute'],
    properties: [
        new OA\Property(property: 'name', type: 'string', description: 'Schedule name'),
        new OA\Property(property: 'cron_day_of_week', type: 'string', description: 'Cron day of week expression'),
        new OA\Property(property: 'cron_month', type: 'string', description: 'Cron month expression'),
        new OA\Property(property: 'cron_day_of_month', type: 'string', description: 'Cron day of month expression'),
        new OA\Property(property: 'cron_hour', type: 'string', description: 'Cron hour expression'),
        new OA\Property(property: 'cron_minute', type: 'string', description: 'Cron minute expression'),
        new OA\Property(property: 'timezone', type: 'string', nullable: true, description: 'IANA timezone the cron expression is authored in (default: "UTC")', default: 'UTC'),
        new OA\Property(property: 'is_active', type: 'boolean', nullable: true, description: 'Whether schedule is active', default: true),
        new OA\Property(property: 'only_when_online', type: 'boolean', nullable: true, description: 'Whether to run only when server is online', default: false),
    ]
)]
#[OA\Schema(
    schema: 'ScheduleCreateResponse',
    type: 'object',
    properties: [
        new OA\Property(property: 'id', type: 'integer', description: 'Created schedule ID'),
        new OA\Property(property: 'name', type: 'string', description: 'Schedule name'),
        new OA\Property(property: 'next_run_at', type: 'string', format: 'date-time', description: 'Next scheduled run time'),
    ]
)]
#[OA\Schema(
    schema: 'ScheduleUpdateRequest',
    type: 'object',
    properties: [
        new OA\Property(property: 'name', type: 'string', nullable: true, description: 'Schedule name'),
        new OA\Property(property: 'cron_day_of_week', type: 'string', nullable: true, description: 'Cron day of week expression'),
        new OA\Property(property: 'cron_month', type: 'string', nullable: true, description: 'Cron month expression'),
        new OA\Property(property: 'cron_day_of_month', type: 'string', nullable: true, description: 'Cron day of month expression'),
        new OA\Property(property: 'cron_hour', type: 'string', nullable: true, description: 'Cron hour expression'),
        new OA\Property(property: 'cron_minute', type: 'string', nullable: true, description: 'Cron minute expression'),
        new OA\Property(property: 'timezone', type: 'string', nullable: true, description: 'IANA timezone the cron expression is authored in'),
        new OA\Property(property: 'is_active', type: 'boolean', nullable: true, description: 'Whether schedule is active'),
        new OA\Property(property: 'only_when_online', type: 'boolean', nullable: true, description: 'Whether to run only when server is online'),
    ]
)]
#[OA\Schema(
    schema: 'ScheduleToggleResponse',
    type: 'object',
    properties: [
        new OA\Property(property: 'is_active', type: 'boolean', description: 'New active status'),
        new OA\Property(property: 'status', type: 'string', enum: ['enabled', 'disabled'], description: 'Status description'),
    ]
)]
class ServerScheduleController
{
    use CheckSubuserPermissionsTrait;

    /** Cron fields of a schedule; clients may send them as numbers (e.g. minute 5). */
    private const CRON_FIELDS = ['cron_day_of_week', 'cron_month', 'cron_day_of_month', 'cron_hour', 'cron_minute'];

    /** Largest stored task payload, in bytes (the column is MEDIUMTEXT). */
    private const MAX_TASK_PAYLOAD_LENGTH = 1048576;

    #[OA\Get(
        path: '/api/user/servers/{uuidShort}/schedules',
        summary: 'Get server schedules',
        description: 'Retrieve all schedules for a specific server that the user owns or has subuser access to.',
        tags: ['User - Server Schedules'],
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
                description: 'Search term to filter schedules by name',
                required: false,
                schema: new OA\Schema(type: 'string')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Server schedules retrieved successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/ServerSchedule')),
                        new OA\Property(property: 'pagination', ref: '#/components/schemas/SchedulePagination'),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Missing or invalid UUID short'),
            new OA\Response(response: 401, description: 'Unauthorized - User not authenticated'),
            new OA\Response(response: 403, description: 'Forbidden - Access denied to server'),
            new OA\Response(response: 404, description: 'Not found - Server not found'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to retrieve schedules'),
        ]
    )]
    public function getSchedules(Request $request, string $serverUuid): Response
    {
        // Get server info
        $server = Server::getServerByUuid($serverUuid);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }

        // Check schedule.read permission
        $permissionCheck = $this->checkPermission($request, $server, SubuserPermissions::SCHEDULE_READ);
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

        // Get schedules from database with pagination
        $schedules = ServerSchedule::searchSchedules(
            page: $page,
            limit: $perPage,
            search: $search,
            serverId: $server['id']
        );

        // Get total count for pagination
        $totalSchedules = ServerSchedule::getSchedulesByServerId($server['id']);
        $total = count($totalSchedules);

        // Log activity
        $node = Node::getNodeById($server['node_id']);
        if (!$node) {
            return ApiResponse::error('Node not found', 'NODE_NOT_FOUND', 404);
        }
        $user = $request->attributes->get('user');
        $this->logActivity($server, $node, 'schedules_retrieved', [
            'schedules' => $schedules,
        ], $user);

        return ApiResponse::success([
            'data' => $schedules,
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
        path: '/api/user/servers/{uuidShort}/schedules/{scheduleId}',
        summary: 'Get specific schedule',
        description: 'Retrieve details of a specific schedule for a server that the user owns or has subuser access to.',
        tags: ['User - Server Schedules'],
        parameters: [
            new OA\Parameter(
                name: 'uuidShort',
                in: 'path',
                description: 'Server short UUID',
                required: true,
                schema: new OA\Schema(type: 'string')
            ),
            new OA\Parameter(
                name: 'scheduleId',
                in: 'path',
                description: 'Schedule ID',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Schedule details retrieved successfully',
                content: new OA\JsonContent(ref: '#/components/schemas/ServerSchedule')
            ),
            new OA\Response(response: 400, description: 'Bad request - Missing or invalid parameters'),
            new OA\Response(response: 401, description: 'Unauthorized - User not authenticated'),
            new OA\Response(response: 403, description: 'Forbidden - Access denied to server'),
            new OA\Response(response: 404, description: 'Not found - Server or schedule not found'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to retrieve schedule'),
        ]
    )]
    public function getSchedule(Request $request, string $serverUuid, int $scheduleId): Response
    {
        // Get server info
        $server = Server::getServerByUuid($serverUuid);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }

        // Check schedule.read permission
        $permissionCheck = $this->checkPermission($request, $server, SubuserPermissions::SCHEDULE_READ);
        if ($permissionCheck !== null) {
            return $permissionCheck;
        }

        // Get schedule info
        $schedule = ServerSchedule::getScheduleById($scheduleId);
        if (!$schedule) {
            return ApiResponse::error('Schedule not found', 'SCHEDULE_NOT_FOUND', 404);
        }

        // Verify schedule belongs to this server
        if ($schedule['server_id'] != $server['id']) {
            return ApiResponse::error('Schedule not found', 'SCHEDULE_NOT_FOUND', 404);
        }

        // Log activity
        $node = Node::getNodeById($server['node_id']);
        if (!$node) {
            return ApiResponse::error('Node not found', 'NODE_NOT_FOUND', 404);
        }
        $user = $request->attributes->get('user');
        $this->logActivity($server, $node, 'schedule_retrieved', [
            'schedule_id' => $scheduleId,
            'schedule_name' => $schedule['name'],
        ], $user);

        return ApiResponse::success($schedule);
    }

    #[OA\Post(
        path: '/api/user/servers/{uuidShort}/schedules',
        summary: 'Create schedule',
        description: 'Create a new schedule for a server with cron expression validation and next run time calculation.',
        tags: ['User - Server Schedules'],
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
            content: new OA\JsonContent(ref: '#/components/schemas/ScheduleCreateRequest')
        ),
        responses: [
            new OA\Response(
                response: 201,
                description: 'Schedule created successfully',
                content: new OA\JsonContent(ref: '#/components/schemas/ScheduleCreateResponse')
            ),
            new OA\Response(response: 400, description: 'Bad request - Missing required fields, invalid cron expression, or invalid request body'),
            new OA\Response(response: 401, description: 'Unauthorized - User not authenticated'),
            new OA\Response(response: 403, description: 'Forbidden - Access denied to server'),
            new OA\Response(response: 404, description: 'Not found - Server not found'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to create schedule'),
        ]
    )]
    public function createSchedule(Request $request, string $serverUuid): Response
    {
        $config = App::getInstance(true)->getConfig();
        if ($config->getSetting(ConfigInterface::SERVER_ALLOW_SCHEDULES, 'true') == 'false') {
            return ApiResponse::error('Schedules are disabled on this host. Please contact your administrator to enable this feature.', 'SCHEDULES_NOT_ALLOWED', 403);
        }

        // Get server info
        $server = Server::getServerByUuid($serverUuid);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }

        // Check schedule.create permission
        $permissionCheck = $this->checkPermission($request, $server, SubuserPermissions::SCHEDULE_CREATE);
        if ($permissionCheck !== null) {
            return $permissionCheck;
        }

        // Parse and validate the request body (conditions are checked by parseConditions())
        $body = self::validatedScheduleBody($request, [
            'name' => 'required|string|max:191|single_line',
            'cron_day_of_week' => 'required|string|max:191|single_line',
            'cron_month' => 'required|string|max:191|single_line',
            'cron_day_of_month' => 'required|string|max:191|single_line',
            'cron_hour' => 'required|string|max:191|single_line',
            'cron_minute' => 'required|string|max:191|single_line',
            'timezone' => 'sometimes|nullable|string|max:64|single_line',
            'is_active' => 'sometimes|nullable|boolean',
            'only_when_online' => 'sometimes|nullable|boolean',
            'conditions' => 'sometimes|nullable',
        ]);
        if ($body instanceof Response) {
            return $body;
        }

        // Validate cron expression components
        if (
            !ServerSchedule::validateCronExpression(
                $body['cron_day_of_week'],
                $body['cron_month'],
                $body['cron_day_of_month'],
                $body['cron_hour'],
                $body['cron_minute']
            )
        ) {
            return ApiResponse::error('Invalid cron expression', 'INVALID_CRON_EXPRESSION', 400);
        }

        // Resolve & validate timezone (default UTC for backwards compat).
        $timezone = isset($body['timezone']) && is_string($body['timezone']) && $body['timezone'] !== ''
            ? $body['timezone']
            : 'UTC';
        if (!ServerSchedule::isValidTimezone($timezone)) {
            return ApiResponse::error('Invalid timezone identifier', 'INVALID_TIMEZONE', 400);
        }

        // Calculate next run time in the schedule's authoring timezone, persisted as UTC.
        $nextRunAt = ServerSchedule::calculateNextRunTime(
            $body['cron_day_of_week'],
            $body['cron_month'],
            $body['cron_day_of_month'],
            $body['cron_hour'],
            $body['cron_minute'],
            null,
            $timezone
        );

        // Create schedule data
        $scheduleData = [
            'server_id' => $server['id'],
            'name' => $body['name'],
            'cron_day_of_week' => $body['cron_day_of_week'],
            'cron_month' => $body['cron_month'],
            'cron_day_of_month' => $body['cron_day_of_month'],
            'cron_hour' => $body['cron_hour'],
            'cron_minute' => $body['cron_minute'],
            'timezone' => $timezone,
            'is_active' => isset($body['is_active']) ? (int) $body['is_active'] : 1,
            'is_processing' => 0,
            'only_when_online' => isset($body['only_when_online']) ? (int) $body['only_when_online'] : 0,
            'next_run_at' => $nextRunAt,
        ];
        if (array_key_exists('conditions', $body)) {
            [$conditions, $conditionsError] = self::parseConditions($body['conditions']);
            if ($conditionsError !== null) {
                return $conditionsError;
            }
            if ($conditions !== null) {
                $scheduleData['conditions'] = $conditions;
            }
        }

        $scheduleId = ServerSchedule::createSchedule($scheduleData);
        if (!$scheduleId) {
            return ApiResponse::error('Failed to create schedule', 'CREATION_FAILED', 500);
        }

        // Emit event
        global $eventManager;
        if (isset($eventManager) && $eventManager !== null) {
            $eventManager->emit(
                ServerScheduleEvent::onServerScheduleCreated(),
                [
                    'user_uuid' => $request->attributes->get('user')['uuid'],
                    'server_uuid' => $server['uuid'],
                    'schedule_id' => $scheduleId,
                ]
            );
        }

        // Log activity
        $node = Node::getNodeById($server['node_id']);
        if (!$node) {
            return ApiResponse::error('Node not found', 'NODE_NOT_FOUND', 404);
        }
        $user = $request->attributes->get('user');
        $this->logActivity($server, $node, 'schedule_created', [
            'schedule_id' => $scheduleId,
            'schedule_name' => $body['name'],
        ], $user);

        return ApiResponse::success([
            'id' => $scheduleId,
            'name' => $body['name'],
            'next_run_at' => $nextRunAt,
        ], 'Schedule created successfully', 201);
    }

    #[OA\Put(
        path: '/api/user/servers/{uuidShort}/schedules/{scheduleId}',
        summary: 'Update schedule',
        description: 'Update an existing schedule with new cron expression validation and next run time recalculation.',
        tags: ['User - Server Schedules'],
        parameters: [
            new OA\Parameter(
                name: 'uuidShort',
                in: 'path',
                description: 'Server short UUID',
                required: true,
                schema: new OA\Schema(type: 'string')
            ),
            new OA\Parameter(
                name: 'scheduleId',
                in: 'path',
                description: 'Schedule ID',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/ScheduleUpdateRequest')
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'Schedule updated successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'message', type: 'string', description: 'Success message'),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Invalid cron expression or invalid request body'),
            new OA\Response(response: 401, description: 'Unauthorized - User not authenticated'),
            new OA\Response(response: 403, description: 'Forbidden - Access denied to server'),
            new OA\Response(response: 404, description: 'Not found - Server or schedule not found'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to update schedule'),
        ]
    )]
    public function updateSchedule(Request $request, string $serverUuid, int $scheduleId): Response
    {
        // Get server info
        $server = Server::getServerByUuid($serverUuid);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }

        // Check schedule.update permission
        $permissionCheck = $this->checkPermission($request, $server, SubuserPermissions::SCHEDULE_UPDATE);
        if ($permissionCheck !== null) {
            return $permissionCheck;
        }

        // Get schedule info
        $schedule = ServerSchedule::getScheduleById($scheduleId);
        if (!$schedule) {
            return ApiResponse::error('Schedule not found', 'SCHEDULE_NOT_FOUND', 404);
        }

        // Verify schedule belongs to this server
        if ($schedule['server_id'] != $server['id']) {
            return ApiResponse::error('Schedule not found', 'SCHEDULE_NOT_FOUND', 404);
        }

        // Parse request body. Only the documented schedule fields may be updated (the validator
        // drops every other key); this blocks re-homing a schedule onto another server via the
        // raw server_id column. is_active is normalised below with normalizeBooleanFlag().
        $body = self::validatedScheduleBody($request, [
            'name' => 'sometimes|required|string|max:191|single_line',
            'cron_day_of_week' => 'sometimes|required|string|max:191|single_line',
            'cron_month' => 'sometimes|required|string|max:191|single_line',
            'cron_day_of_month' => 'sometimes|required|string|max:191|single_line',
            'cron_hour' => 'sometimes|required|string|max:191|single_line',
            'cron_minute' => 'sometimes|required|string|max:191|single_line',
            'timezone' => 'sometimes|nullable|string|max:64|single_line',
            'only_when_online' => 'sometimes|required|boolean',
            'is_active' => 'sometimes|nullable',
            'conditions' => 'sometimes|nullable',
        ], true);
        if ($body instanceof Response) {
            return $body;
        }
        if (array_key_exists('only_when_online', $body)) {
            $body['only_when_online'] = (int) $body['only_when_online'];
        }
        if (empty($body)) {
            return ApiResponse::error('No updatable fields provided', 'INVALID_REQUEST_BODY', 400);
        }

        // Run conditions are a JSON rule group (or null to remove them), stored as JSON text.
        $conditionsUpdate = false;
        $conditionsValue = null;
        if (array_key_exists('conditions', $body)) {
            [$conditionsValue, $conditionsError] = self::parseConditions($body['conditions']);
            if ($conditionsError !== null) {
                return $conditionsError;
            }
            $conditionsUpdate = true;
            unset($body['conditions']);
        }

        foreach ($body as $field => $value) {
            if ($value !== null && !is_scalar($value)) {
                return ApiResponse::error("Field {$field} must be a string or number", 'INVALID_DATA_TYPE', 400);
            }
        }

        // Turning a schedule on lets its tasks run again, so the user needs each task's permission too.
        // For a schedule that was already on, is_active is dropped instead, so this request can never
        // switch it back on after somebody else turned it off in the meantime.
        if (array_key_exists('is_active', $body) && $body['is_active'] === null) {
            unset($body['is_active']);
        }
        if (array_key_exists('is_active', $body)) {
            // Normalise once and store that value, so the check and the write read it the same way.
            $isActive = ServerSchedule::normalizeBooleanFlag($body['is_active']);
            if ($isActive === null) {
                return ApiResponse::error('Field is_active must be a boolean', 'INVALID_DATA_TYPE', 400);
            }
            $body['is_active'] = $isActive;
        }
        if (($body['is_active'] ?? 0) === 1) {
            $taskPermissionCheck = $this->checkTaskPermissions($request, $server, Task::getTasksByScheduleId($scheduleId));
            if ($taskPermissionCheck !== null) {
                if (!$schedule['is_active']) {
                    return $taskPermissionCheck;
                }
                unset($body['is_active']);
                if ($body === []) {
                    return ApiResponse::success(null, 'Schedule updated successfully', 200);
                }
            }
        }

        // If a timezone was supplied, validate it up-front (and recompute next_run_at below).
        if (isset($body['timezone'])) {
            if (!is_string($body['timezone']) || !ServerSchedule::isValidTimezone($body['timezone'])) {
                return ApiResponse::error('Invalid timezone identifier', 'INVALID_TIMEZONE', 400);
            }
        }

        // Validate cron expression components if provided
        if (isset($body['cron_day_of_week']) || isset($body['cron_month']) || isset($body['cron_day_of_month']) || isset($body['cron_hour']) || isset($body['cron_minute']) || isset($body['timezone'])) {
            $dayOfWeek = $body['cron_day_of_week'] ?? $schedule['cron_day_of_week'];
            $month = $body['cron_month'] ?? $schedule['cron_month'];
            $dayOfMonth = $body['cron_day_of_month'] ?? $schedule['cron_day_of_month'];
            $hour = $body['cron_hour'] ?? $schedule['cron_hour'];
            $minute = $body['cron_minute'] ?? $schedule['cron_minute'];
            $timezone = $body['timezone'] ?? ($schedule['timezone'] ?? 'UTC');

            if (!ServerSchedule::validateCronExpression($dayOfWeek, $month, $dayOfMonth, $hour, $minute)) {
                return ApiResponse::error('Invalid cron expression', 'INVALID_CRON_EXPRESSION', 400);
            }

            // Recompute next_run_at in the (possibly new) timezone, persist as UTC.
            $body['next_run_at'] = ServerSchedule::calculateNextRunTime($dayOfWeek, $month, $dayOfMonth, $hour, $minute, null, $timezone);
        }

        if ($conditionsUpdate) {
            $body['conditions'] = $conditionsValue;
        }

        // Update schedule
        if ($body === [] || !ServerSchedule::updateSchedule($scheduleId, $body)) {
            return ApiResponse::error('Failed to update schedule', 'UPDATE_FAILED', 500);
        }

        // Log activity
        $node = Node::getNodeById($server['node_id']);
        if (!$node) {
            return ApiResponse::error('Node not found', 'NODE_NOT_FOUND', 404);
        }
        $user = $request->attributes->get('user');
        $this->logActivity($server, $node, 'schedule_updated', [
            'schedule_id' => $scheduleId,
            'schedule_name' => $schedule['name'],
            'updated_fields' => array_keys($body),
        ], $user);

        // Emit event
        global $eventManager;
        if (isset($eventManager) && $eventManager !== null) {
            $eventManager->emit(
                ServerScheduleEvent::onServerScheduleUpdated(),
                [
                    'user_uuid' => $request->attributes->get('user')['uuid'],
                    'server_uuid' => $server['uuid'],
                    'schedule_id' => $scheduleId,
                ]
            );
        }

        return ApiResponse::success(null, 'Schedule updated successfully', 200);
    }

    #[OA\Post(
        path: '/api/user/servers/{uuidShort}/schedules/{scheduleId}/toggle',
        summary: 'Toggle schedule status',
        description: 'Toggle the active status of a schedule (enable/disable).',
        tags: ['User - Server Schedules'],
        parameters: [
            new OA\Parameter(
                name: 'uuidShort',
                in: 'path',
                description: 'Server short UUID',
                required: true,
                schema: new OA\Schema(type: 'string')
            ),
            new OA\Parameter(
                name: 'scheduleId',
                in: 'path',
                description: 'Schedule ID',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Schedule status toggled successfully',
                content: new OA\JsonContent(ref: '#/components/schemas/ScheduleToggleResponse')
            ),
            new OA\Response(response: 400, description: 'Bad request - Missing or invalid parameters'),
            new OA\Response(response: 401, description: 'Unauthorized - User not authenticated'),
            new OA\Response(response: 403, description: 'Forbidden - Access denied to server'),
            new OA\Response(response: 404, description: 'Not found - Server or schedule not found'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to toggle schedule status'),
        ]
    )]
    public function toggleScheduleStatus(Request $request, string $serverUuid, int $scheduleId): Response
    {
        // Get server info
        $server = Server::getServerByUuid($serverUuid);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }

        // Check schedule.update permission
        $permissionCheck = $this->checkPermission($request, $server, SubuserPermissions::SCHEDULE_UPDATE);
        if ($permissionCheck !== null) {
            return $permissionCheck;
        }

        // Get schedule info
        $schedule = ServerSchedule::getScheduleById($scheduleId);
        if (!$schedule) {
            return ApiResponse::error('Schedule not found', 'SCHEDULE_NOT_FOUND', 404);
        }

        // Verify schedule belongs to this server
        if ($schedule['server_id'] != $server['id']) {
            return ApiResponse::error('Schedule not found', 'SCHEDULE_NOT_FOUND', 404);
        }

        // Write the state derived from what was read (not NOT is_active), so a concurrent change can
        // never turn this request into an unchecked enable.
        $enable = !$schedule['is_active'];

        // Turning a schedule on lets its tasks run again, so the user needs each task's permission too.
        if ($enable) {
            $taskPermissionCheck = $this->checkTaskPermissions($request, $server, Task::getTasksByScheduleId($scheduleId));
            if ($taskPermissionCheck !== null) {
                return $taskPermissionCheck;
            }
        }

        // Toggle status
        if (!ServerSchedule::updateSchedule($scheduleId, ['is_active' => $enable ? 1 : 0, 'updated_at' => date('Y-m-d H:i:s')])) {
            return ApiResponse::error('Failed to toggle schedule status', 'TOGGLE_FAILED', 500);
        }

        // Get updated schedule to return new status
        $updatedSchedule = ServerSchedule::getScheduleById($scheduleId);
        $newStatus = $updatedSchedule['is_active'] ? 'enabled' : 'disabled';

        // Log activity
        $node = Node::getNodeById($server['node_id']);
        if (!$node) {
            return ApiResponse::error('Node not found', 'NODE_NOT_FOUND', 404);
        }
        $user = $request->attributes->get('user');
        $this->logActivity($server, $node, 'schedule_status_toggled', [
            'schedule_id' => $scheduleId,
            'schedule_name' => $schedule['name'],
            'new_status' => $newStatus,
        ], $user);

        // Emit event
        global $eventManager;
        if (isset($eventManager) && $eventManager !== null) {
            $eventManager->emit(
                ServerEvent::onServerScheduleStatusToggled(),
                [
                    'user_uuid' => $request->attributes->get('user')['uuid'],
                    'server_uuid' => $server['uuid'],
                    'schedule_id' => $scheduleId,
                ]
            );
        }

        return ApiResponse::success([
            'is_active' => $updatedSchedule['is_active'],
            'status' => $newStatus,
        ], "Schedule {$newStatus} successfully", 200);
    }

    #[OA\Delete(
        path: '/api/user/servers/{uuidShort}/schedules/{scheduleId}',
        summary: 'Delete schedule',
        description: 'Delete a schedule. Schedules that are currently processing can also be deleted (e.g. to clear stuck schedules).',
        tags: ['User - Server Schedules'],
        parameters: [
            new OA\Parameter(
                name: 'uuidShort',
                in: 'path',
                description: 'Server short UUID',
                required: true,
                schema: new OA\Schema(type: 'string')
            ),
            new OA\Parameter(
                name: 'scheduleId',
                in: 'path',
                description: 'Schedule ID',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Schedule deleted successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'message', type: 'string', description: 'Success message'),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Missing parameters'),
            new OA\Response(response: 401, description: 'Unauthorized - User not authenticated'),
            new OA\Response(response: 403, description: 'Forbidden - Access denied to server'),
            new OA\Response(response: 404, description: 'Not found - Server or schedule not found'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to delete schedule'),
        ]
    )]
    public function deleteSchedule(Request $request, string $serverUuid, int $scheduleId): Response
    {
        // Get server info
        $server = Server::getServerByUuid($serverUuid);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }

        // Check schedule.delete permission
        $permissionCheck = $this->checkPermission($request, $server, SubuserPermissions::SCHEDULE_DELETE);
        if ($permissionCheck !== null) {
            return $permissionCheck;
        }

        // Get schedule info
        $schedule = ServerSchedule::getScheduleById($scheduleId);
        if (!$schedule) {
            return ApiResponse::error('Schedule not found', 'SCHEDULE_NOT_FOUND', 404);
        }

        // Verify schedule belongs to this server
        if ($schedule['server_id'] != $server['id']) {
            return ApiResponse::error('Schedule not found', 'SCHEDULE_NOT_FOUND', 404);
        }

        // Allow delete even when processing so stuck schedules can be removed

        // Delete schedule
        if (!ServerSchedule::deleteSchedule($scheduleId)) {
            return ApiResponse::error('Failed to delete schedule', 'DELETE_FAILED', 500);
        }

        // Log activity
        $node = Node::getNodeById($server['node_id']);
        if (!$node) {
            return ApiResponse::error('Node not found', 'NODE_NOT_FOUND', 404);
        }
        $user = $request->attributes->get('user');
        $this->logActivity($server, $node, 'schedule_deleted', [
            'schedule_id' => $scheduleId,
            'schedule_name' => $schedule['name'],
        ], $user);

        // Emit event
        global $eventManager;
        if (isset($eventManager) && $eventManager !== null) {
            $eventManager->emit(
                ServerScheduleEvent::onServerScheduleDeleted(),
                [
                    'user_uuid' => $request->attributes->get('user')['uuid'],
                    'server_uuid' => $server['uuid'],
                    'schedule_id' => $scheduleId,
                ]
            );
        }

        return ApiResponse::success(null, 'Schedule deleted successfully', 200);
    }

    /**
     * Get schedule with server information.
     *
     * @param Request $request The HTTP request
     * @param string $serverUuid The server UUID
     * @param int $scheduleId The schedule ID
     *
     * @return Response The HTTP response
     */
    public function getScheduleWithServer(Request $request, string $serverUuid, int $scheduleId): Response
    {
        // Get server info
        $server = Server::getServerByUuid($serverUuid);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }

        // Get schedule with server info
        $schedule = ServerSchedule::getScheduleWithServer($scheduleId);
        if (!$schedule) {
            return ApiResponse::error('Schedule not found', 'SCHEDULE_NOT_FOUND', 404);
        }

        // Verify schedule belongs to this server
        if ($schedule['server_id'] != $server['id']) {
            return ApiResponse::error('Schedule not found', 'SCHEDULE_NOT_FOUND', 404);
        }

        return ApiResponse::success($schedule);
    }

    /**
     * Get all schedules for a server with server information.
     *
     * @param Request $request The HTTP request
     * @param string $serverUuid The server UUID
     *
     * @return Response The HTTP response
     */
    public function getSchedulesWithServer(Request $request, string $serverUuid): Response
    {
        // Get server info
        $server = Server::getServerByUuid($serverUuid);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }

        // Get schedules with server info
        $schedules = ServerSchedule::getSchedulesWithServerByServerId($server['id']);

        return ApiResponse::success($schedules);
    }

    #[OA\Get(
        path: '/api/user/servers/{uuidShort}/schedules/active',
        summary: 'Get active schedules',
        description: 'Retrieve all active schedules for a specific server.',
        tags: ['User - Server Schedules'],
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
                description: 'Active schedules retrieved successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/ServerSchedule')),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Missing or invalid UUID short'),
            new OA\Response(response: 401, description: 'Unauthorized - User not authenticated'),
            new OA\Response(response: 403, description: 'Forbidden - Access denied to server'),
            new OA\Response(response: 404, description: 'Not found - Server not found'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to retrieve active schedules'),
        ]
    )]
    public function getActiveSchedules(Request $request, string $serverUuid): Response
    {
        // Get server info
        $server = Server::getServerByUuid($serverUuid);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }

        // Check schedule.read permission
        $permissionCheck = $this->checkPermission($request, $server, SubuserPermissions::SCHEDULE_READ);
        if ($permissionCheck !== null) {
            return $permissionCheck;
        }

        // Get active schedules
        $schedules = ServerSchedule::getActiveSchedulesByServerId($server['id']);

        return ApiResponse::success($schedules);
    }

    #[OA\Get(
        path: '/api/user/servers/{uuidShort}/schedules/due',
        summary: 'Get due schedules',
        description: 'Retrieve schedules that are due to run for a specific server.',
        tags: ['User - Server Schedules'],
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
                description: 'Due schedules retrieved successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/ServerSchedule')),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Missing or invalid UUID short'),
            new OA\Response(response: 401, description: 'Unauthorized - User not authenticated'),
            new OA\Response(response: 403, description: 'Forbidden - Access denied to server'),
            new OA\Response(response: 404, description: 'Not found - Server not found'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to retrieve due schedules'),
        ]
    )]
    public function getDueSchedules(Request $request, string $serverUuid): Response
    {
        // Get server info
        $server = Server::getServerByUuid($serverUuid);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }

        // Check schedule.read permission
        $permissionCheck = $this->checkPermission($request, $server, SubuserPermissions::SCHEDULE_READ);
        if ($permissionCheck !== null) {
            return $permissionCheck;
        }

        // Get due schedules
        $schedules = ServerSchedule::getDueSchedules();

        // Filter to only include schedules for this server
        $serverSchedules = array_filter($schedules, function ($schedule) use ($server) {
            return $schedule['server_id'] == $server['id'];
        });

        return ApiResponse::success(array_values($serverSchedules));
    }

    #[OA\Post(
        path: '/api/user/servers/{uuidShort}/schedules/{scheduleId}/run',
        summary: 'Run schedule now',
        description: 'Trigger a schedule to run on the next cron tick by setting its next run time to the past. The schedule must not already be processing.',
        tags: ['User - Server Schedules'],
        parameters: [
            new OA\Parameter(
                name: 'uuidShort',
                in: 'path',
                description: 'Server short UUID',
                required: true,
                schema: new OA\Schema(type: 'string')
            ),
            new OA\Parameter(
                name: 'scheduleId',
                in: 'path',
                description: 'Schedule ID',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Schedule queued to run on next cron tick'),
            new OA\Response(response: 400, description: 'Bad request - Schedule is already processing or has no tasks'),
            new OA\Response(response: 401, description: 'Unauthorized - User not authenticated'),
            new OA\Response(response: 403, description: 'Forbidden - Access denied to server'),
            new OA\Response(response: 404, description: 'Not found - Server or schedule not found'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to queue schedule'),
        ]
    )]
    public function runNow(Request $request, string $serverUuid, int $scheduleId): Response
    {
        $server = Server::getServerByUuid($serverUuid);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }

        $permissionCheck = $this->checkPermission($request, $server, SubuserPermissions::SCHEDULE_UPDATE);
        if ($permissionCheck !== null) {
            return $permissionCheck;
        }

        $schedule = ServerSchedule::getScheduleById($scheduleId);
        if (!$schedule) {
            return ApiResponse::error('Schedule not found', 'SCHEDULE_NOT_FOUND', 404);
        }

        if ($schedule['server_id'] != $server['id']) {
            return ApiResponse::error('Schedule not found', 'SCHEDULE_NOT_FOUND', 404);
        }

        if ($schedule['is_processing']) {
            return ApiResponse::error('Schedule is already processing', 'SCHEDULE_ALREADY_PROCESSING', 400);
        }

        $tasks = Task::getTasksByScheduleId($scheduleId);
        if (empty($tasks)) {
            return ApiResponse::error('Schedule has no tasks to run', 'SCHEDULE_NO_TASKS', 400);
        }

        // Running the schedule runs every task in it, so the user needs each task's permission too.
        $taskPermissionCheck = $this->checkTaskPermissions($request, $server, $tasks);
        if ($taskPermissionCheck !== null) {
            return $taskPermissionCheck;
        }

        $pastTime = date('Y-m-d H:i:s', time() - 60);
        if (!ServerSchedule::updateSchedule($scheduleId, ['next_run_at' => $pastTime])) {
            return ApiResponse::error('Failed to queue schedule', 'RUN_NOW_FAILED', 500);
        }

        $node = Node::getNodeById($server['node_id']);
        if (!$node) {
            return ApiResponse::error('Node not found', 'NODE_NOT_FOUND', 404);
        }
        $user = $request->attributes->get('user');
        $this->logActivity($server, $node, 'schedule_run_now', [
            'schedule_id' => $scheduleId,
            'schedule_name' => $schedule['name'],
        ], $user);

        global $eventManager;
        if (isset($eventManager) && $eventManager !== null) {
            $eventManager->emit(
                ServerScheduleEvent::onServerScheduleUpdated(),
                [
                    'user_uuid' => $request->attributes->get('user')['uuid'],
                    'server_uuid' => $server['uuid'],
                    'schedule_id' => $scheduleId,
                ]
            );
        }

        return ApiResponse::success([], 'Schedule queued to run on the next cron tick', 200);
    }

    #[OA\Get(
        path: '/api/user/servers/{uuidShort}/schedules/{scheduleId}/export',
        summary: 'Export schedule',
        description: 'Export a schedule and all its tasks as a JSON payload that can be imported into another server.',
        tags: ['User - Server Schedules'],
        parameters: [
            new OA\Parameter(
                name: 'uuidShort',
                in: 'path',
                description: 'Server short UUID',
                required: true,
                schema: new OA\Schema(type: 'string')
            ),
            new OA\Parameter(
                name: 'scheduleId',
                in: 'path',
                description: 'Schedule ID',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Schedule exported successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'name', type: 'string', description: 'Schedule name'),
                        new OA\Property(property: 'cron_minute', type: 'string'),
                        new OA\Property(property: 'cron_hour', type: 'string'),
                        new OA\Property(property: 'cron_day_of_month', type: 'string'),
                        new OA\Property(property: 'cron_month', type: 'string'),
                        new OA\Property(property: 'cron_day_of_week', type: 'string'),
                        new OA\Property(property: 'is_active', type: 'boolean'),
                        new OA\Property(property: 'only_when_online', type: 'boolean'),
                        new OA\Property(property: 'tasks', type: 'array', items: new OA\Items(type: 'object')),
                    ]
                )
            ),
            new OA\Response(response: 401, description: 'Unauthorized - User not authenticated'),
            new OA\Response(response: 403, description: 'Forbidden - Access denied to server'),
            new OA\Response(response: 404, description: 'Not found - Server or schedule not found'),
        ]
    )]
    public function exportSchedule(Request $request, string $serverUuid, int $scheduleId): Response
    {
        $server = Server::getServerByUuid($serverUuid);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }

        $permissionCheck = $this->checkPermission($request, $server, SubuserPermissions::SCHEDULE_READ);
        if ($permissionCheck !== null) {
            return $permissionCheck;
        }

        $schedule = ServerSchedule::getScheduleById($scheduleId);
        if (!$schedule) {
            return ApiResponse::error('Schedule not found', 'SCHEDULE_NOT_FOUND', 404);
        }

        if ($schedule['server_id'] != $server['id']) {
            return ApiResponse::error('Schedule not found', 'SCHEDULE_NOT_FOUND', 404);
        }

        $tasks = Task::getTasksByScheduleId($scheduleId);
        $exportedTasks = array_map(function (array $task): array {
            return [
                'sequence_id' => $task['sequence_id'],
                'action' => $task['action'],
                'payload' => $task['payload'],
                'time_offset' => $task['time_offset'],
                'continue_on_failure' => (bool) $task['continue_on_failure'],
            ];
        }, $tasks);

        $node = Node::getNodeById($server['node_id']);
        if (!$node) {
            return ApiResponse::error('Node not found', 'NODE_NOT_FOUND', 404);
        }
        $user = $request->attributes->get('user');
        $this->logActivity($server, $node, 'schedule_exported', [
            'schedule_id' => $scheduleId,
            'schedule_name' => $schedule['name'],
        ], $user);

        return ApiResponse::success([
            'name' => $schedule['name'],
            'cron_minute' => $schedule['cron_minute'],
            'cron_hour' => $schedule['cron_hour'],
            'cron_day_of_month' => $schedule['cron_day_of_month'],
            'cron_month' => $schedule['cron_month'],
            'cron_day_of_week' => $schedule['cron_day_of_week'],
            'timezone' => $schedule['timezone'] ?? 'UTC',
            'is_active' => (bool) $schedule['is_active'],
            'only_when_online' => (bool) $schedule['only_when_online'],
            'conditions' => !empty($schedule['conditions']) ? json_decode((string) $schedule['conditions'], true) : null,
            'tasks' => $exportedTasks,
        ], 'Schedule exported successfully', 200);
    }

    #[OA\Post(
        path: '/api/user/servers/{uuidShort}/schedules/import',
        summary: 'Import schedule',
        description: 'Import a schedule and its tasks from a previously exported JSON payload.',
        tags: ['User - Server Schedules'],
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
                    new OA\Property(property: 'name', type: 'string', description: 'Schedule name (overrides exported name)'),
                    new OA\Property(property: 'cron_minute', type: 'string'),
                    new OA\Property(property: 'cron_hour', type: 'string'),
                    new OA\Property(property: 'cron_day_of_month', type: 'string'),
                    new OA\Property(property: 'cron_month', type: 'string'),
                    new OA\Property(property: 'cron_day_of_week', type: 'string'),
                    new OA\Property(property: 'is_active', type: 'boolean'),
                    new OA\Property(property: 'only_when_online', type: 'boolean'),
                    new OA\Property(property: 'tasks', type: 'array', items: new OA\Items(type: 'object')),
                ]
            )
        ),
        responses: [
            new OA\Response(
                response: 201,
                description: 'Schedule imported successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'id', type: 'integer', description: 'Created schedule ID'),
                        new OA\Property(property: 'name', type: 'string', description: 'Schedule name'),
                        new OA\Property(property: 'tasks_imported', type: 'integer', description: 'Number of tasks imported'),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Missing required fields, invalid cron expression, or invalid task data'),
            new OA\Response(response: 401, description: 'Unauthorized - User not authenticated'),
            new OA\Response(response: 403, description: 'Forbidden - Access denied to server'),
            new OA\Response(response: 404, description: 'Not found - Server not found'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to import schedule'),
        ]
    )]
    public function importSchedule(Request $request, string $serverUuid): Response
    {
        $config = App::getInstance(true)->getConfig();
        if ($config->getSetting(ConfigInterface::SERVER_ALLOW_SCHEDULES, 'true') == 'false') {
            return ApiResponse::error('Schedules are disabled on this host. Please contact your administrator to enable this feature.', 'SCHEDULES_NOT_ALLOWED', 403);
        }

        $server = Server::getServerByUuid($serverUuid);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }

        $permissionCheck = $this->checkPermission($request, $server, SubuserPermissions::SCHEDULE_CREATE);
        if ($permissionCheck !== null) {
            return $permissionCheck;
        }

        // Task payloads are strings, or objects for programmable steps: checked per task below.
        $body = self::validatedScheduleBody($request, [
            'name' => 'required|string|max:191|single_line',
            'cron_day_of_week' => 'required|string|max:191|single_line',
            'cron_month' => 'required|string|max:191|single_line',
            'cron_day_of_month' => 'required|string|max:191|single_line',
            'cron_hour' => 'required|string|max:191|single_line',
            'cron_minute' => 'required|string|max:191|single_line',
            'timezone' => 'sometimes|nullable|string|max:64|single_line',
            'is_active' => 'sometimes|nullable|boolean',
            'only_when_online' => 'sometimes|nullable|boolean',
            'conditions' => 'sometimes|nullable',
            'tasks' => 'sometimes|nullable|array|max:500',
            'tasks.*' => 'array',
            'tasks.*.action' => 'required|string|max:191|single_line',
            'tasks.*.payload' => 'sometimes|nullable',
            'tasks.*.sequence_id' => 'sometimes|nullable|integer|min:0|max:2147483647',
            'tasks.*.time_offset' => 'sometimes|nullable|integer|min:0|max:2147483647',
            'tasks.*.continue_on_failure' => 'sometimes|nullable|boolean',
        ]);
        if ($body instanceof Response) {
            return $body;
        }

        if (
            !ServerSchedule::validateCronExpression(
                $body['cron_day_of_week'],
                $body['cron_month'],
                $body['cron_day_of_month'],
                $body['cron_hour'],
                $body['cron_minute']
            )
        ) {
            return ApiResponse::error('Invalid cron expression', 'INVALID_CRON_EXPRESSION', 400);
        }

        $importConditions = null;
        if (isset($body['conditions'])) {
            [$importConditions, $conditionsError] = self::parseConditions($body['conditions']);
            if ($conditionsError !== null) {
                return $conditionsError;
            }
        }

        $tasks = $body['tasks'] ?? [];
        if (!is_array($tasks)) {
            return ApiResponse::error('Tasks must be an array', 'INVALID_TASKS', 400);
        }

        $validActions = array_merge(['power', 'start', 'stop', 'restart', 'kill', 'backup', 'command', 'install', 'update', 'database_backup', 'container_shell'], ScheduleSteps::PROGRAMMABLE);
        foreach ($tasks as $index => $task) {
            if (!is_array($task) || !isset($task['action']) || !in_array($task['action'], $validActions, true)) {
                return ApiResponse::error("Task at index {$index} has an invalid or missing action", 'INVALID_TASK_ACTION', 400);
            }
            if (ScheduleSteps::isProgrammable((string) $task['action'])) {
                $rawStepPayload = $task['payload'] ?? '';
                try {
                    $task['payload'] = ScheduleSteps::normalize((string) $task['action'], is_array($rawStepPayload) ? (string) json_encode($rawStepPayload) : (is_scalar($rawStepPayload) ? (string) $rawStepPayload : ''));
                } catch (\InvalidArgumentException $e) {
                    return ApiResponse::error("Task at index {$index}: " . $e->getMessage(), 'INVALID_STEP_PAYLOAD', 400);
                }
                $tasks[$index] = $task;
            }
            if (!isset($task['payload']) || !is_scalar($task['payload'])) {
                return ApiResponse::error("Task at index {$index} is missing payload", 'MISSING_TASK_PAYLOAD', 400);
            }
            if (strlen((string) $task['payload']) > self::MAX_TASK_PAYLOAD_LENGTH) {
                return ApiResponse::error("Task at index {$index}: payload is too long", 'INVALID_DATA_LENGTH', 422);
            }
            if (!isset($task['sequence_id']) || !is_numeric($task['sequence_id'])) {
                return ApiResponse::error("Task at index {$index} has an invalid sequence_id", 'INVALID_TASK_SEQUENCE', 400);
            }
            // Imported tasks run later on their own, so they need the same permissions as the direct action.
            foreach (ScheduleTaskPermissions::required((string) $task['action'], (string) $task['payload']) as $requiredPermission) {
                $actionPermissionCheck = $this->checkPermission($request, $server, $requiredPermission);
                if ($actionPermissionCheck !== null) {
                    return $actionPermissionCheck;
                }
            }
            if ($task['action'] === 'container_shell') {
                $consoleCheck = $this->checkPermission($request, $server, SubuserPermissions::CONTROL_CONSOLE);
                if ($consoleCheck !== null) {
                    return $consoleCheck;
                }
                $shellError = (new ScheduleContainerShellService())->validateTaskInput(is_string($task['payload']) ? $task['payload'] : '');
                if ($shellError !== null) {
                    return ApiResponse::error("Task at index {$index}: " . $shellError, 'INVALID_PAYLOAD', 400);
                }
            }
        }

        $timezone = isset($body['timezone']) && is_string($body['timezone']) && $body['timezone'] !== ''
            ? $body['timezone']
            : 'UTC';
        if (!ServerSchedule::isValidTimezone($timezone)) {
            return ApiResponse::error('Invalid timezone identifier', 'INVALID_TIMEZONE', 400);
        }

        $nextRunAt = ServerSchedule::calculateNextRunTime(
            $body['cron_day_of_week'],
            $body['cron_month'],
            $body['cron_day_of_month'],
            $body['cron_hour'],
            $body['cron_minute'],
            null,
            $timezone
        );

        $scheduleId = ServerSchedule::createSchedule([
            'server_id' => $server['id'],
            'name' => $body['name'],
            'cron_day_of_week' => $body['cron_day_of_week'],
            'cron_month' => $body['cron_month'],
            'cron_day_of_month' => $body['cron_day_of_month'],
            'cron_hour' => $body['cron_hour'],
            'cron_minute' => $body['cron_minute'],
            'timezone' => $timezone,
            'is_active' => isset($body['is_active']) ? (int) $body['is_active'] : 1,
            'is_processing' => 0,
            'only_when_online' => isset($body['only_when_online']) ? (int) $body['only_when_online'] : 0,
            'next_run_at' => $nextRunAt,
        ] + ($importConditions !== null ? ['conditions' => $importConditions] : []));

        if (!$scheduleId) {
            return ApiResponse::error('Failed to create schedule', 'CREATION_FAILED', 500);
        }

        $tasksImported = 0;
        foreach ($tasks as $task) {
            $taskId = Task::createTask([
                'schedule_id' => $scheduleId,
                'sequence_id' => (int) $task['sequence_id'],
                'action' => $task['action'],
                'payload' => $task['payload'],
                'time_offset' => (int) ($task['time_offset'] ?? 0),
                'is_queued' => 0,
                'created_by' => (int) ($request->attributes->get('user')['id'] ?? 0) ?: null,
                'continue_on_failure' => (int) ($task['continue_on_failure'] ?? 0),
            ]);
            if ($taskId) {
                ++$tasksImported;
            }
        }

        $node = Node::getNodeById($server['node_id']);
        if (!$node) {
            return ApiResponse::error('Node not found', 'NODE_NOT_FOUND', 404);
        }
        $user = $request->attributes->get('user');
        $this->logActivity($server, $node, 'schedule_imported', [
            'schedule_id' => $scheduleId,
            'schedule_name' => $body['name'],
            'tasks_imported' => $tasksImported,
        ], $user);

        global $eventManager;
        if (isset($eventManager) && $eventManager !== null) {
            $eventManager->emit(
                ServerScheduleEvent::onServerScheduleCreated(),
                [
                    'user_uuid' => $request->attributes->get('user')['uuid'],
                    'server_uuid' => $server['uuid'],
                    'schedule_id' => $scheduleId,
                ]
            );
        }

        return ApiResponse::success([
            'id' => $scheduleId,
            'name' => $body['name'],
            'tasks_imported' => $tasksImported,
        ], 'Schedule imported successfully', 201);
    }

    #[OA\Get(
        path: '/api/user/servers/{uuidShort}/schedules/{scheduleId}/runs',
        summary: 'Schedule run history',
        description: 'Latest runs of a schedule (newest first) with the step-by-step trace: status, duration, message and the branch taken by if steps.',
        tags: ['User - Server Schedules'],
        parameters: [
            new OA\Parameter(name: 'uuidShort', in: 'path', description: 'Server short UUID', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'scheduleId', in: 'path', description: 'Schedule ID', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'limit', in: 'query', description: 'Number of runs (1-50, default 20)', required: false, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Runs retrieved successfully'),
            new OA\Response(response: 403, description: 'Forbidden - Missing schedule.read permission'),
            new OA\Response(response: 404, description: 'Not found - Server or schedule not found'),
        ]
    )]
    public function getScheduleRuns(Request $request, string $serverUuid, int $scheduleId): Response
    {
        $server = Server::getServerByUuid($serverUuid);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }
        $permissionCheck = $this->checkPermission($request, $server, SubuserPermissions::SCHEDULE_READ);
        if ($permissionCheck !== null) {
            return $permissionCheck;
        }
        $schedule = ServerSchedule::getScheduleById($scheduleId);
        if (!$schedule || (int) $schedule['server_id'] !== (int) $server['id']) {
            return ApiResponse::error('Schedule not found', 'SCHEDULE_NOT_FOUND', 404);
        }
        $query = RequestValidator::query($request, [
            'limit' => 'sometimes|nullable|integer',
        ]);
        if ($query instanceof Response) {
            return $query;
        }
        $limit = (int) ($query['limit'] ?? 20);

        return ApiResponse::success([
            'runs' => ServerScheduleRun::listForSchedule($scheduleId, $limit > 0 ? $limit : 20),
        ], 'Schedule runs retrieved successfully', 200);
    }

    /**
     * Decode the JSON body and validate it. Cron fields sent as numbers are turned into
     * strings first, as the cron helpers and the database work on strings.
     *
     * @param array<string, mixed> $rules
     *
     * @return array<string, mixed>|Response
     */
    private static function validatedScheduleBody(Request $request, array $rules, bool $allowEmpty = false): array | Response
    {
        $body = RequestValidator::decodeJson($request, $allowEmpty);
        if ($body instanceof Response) {
            return $body;
        }
        foreach (self::CRON_FIELDS as $field) {
            if (isset($body[$field]) && (is_int($body[$field]) || is_float($body[$field]))) {
                $body[$field] = (string) $body[$field];
            }
        }

        return RequestValidator::data($body, $rules);
    }

    /**
     * Validate run conditions from a request: null / empty removes them.
     *
     * @return array{0: string|null, 1: Response|null} [JSON to store, error response]
     */
    private static function parseConditions(mixed $raw): array
    {
        if ($raw === null || $raw === '' || (is_array($raw) && ($raw === [] || ($raw['rules'] ?? null) === []))) {
            return [null, null];
        }
        if (is_string($raw)) {
            $raw = json_decode($raw, true);
        }
        try {
            $normalized = ScheduleConditions::normalize($raw, false);
        } catch (\InvalidArgumentException $e) {
            return [null, ApiResponse::error($e->getMessage(), 'INVALID_SCHEDULE_CONDITIONS', 400)];
        }

        return [(string) json_encode($normalized, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), null];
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

    /**
     * 403 when the user lacks the permission of any task (owners and admins pass), otherwise null.
     *
     * @param array<int, array<string, mixed>> $tasks
     */
    private function checkTaskPermissions(Request $request, array $server, array $tasks): ?Response
    {
        $user = $request->attributes->get('user');
        $missing = ScheduleTaskPermissions::missingForTasks((int) ($user['id'] ?? 0), (int) ($server['id'] ?? 0), $tasks);
        if ($missing === null) {
            return null;
        }

        return ApiResponse::error('You do not have permission to perform this action', 'PERMISSION_DENIED', 403);
    }
}
