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

use App\Chat\Node;
use App\Chat\Task;
use App\Chat\Server;
use App\SubuserPermissions;
use App\Chat\ServerActivity;
use App\Chat\ServerSchedule;
use App\Helpers\ApiResponse;
use OpenApi\Attributes as OA;
use App\Helpers\ScheduleTaskPermissions;
use App\Plugins\Events\Events\ServerEvent;
use App\Helpers\Validation\RequestValidator;
use Symfony\Component\HttpFoundation\Request;
use App\Plugins\Events\Events\ServerTaskEvent;
use Symfony\Component\HttpFoundation\Response;
use App\Services\Server\Schedules\ScheduleSteps;
use App\Services\Server\ScheduleContainerShellService;

#[OA\Schema(
    schema: 'Task',
    type: 'object',
    properties: [
        new OA\Property(property: 'id', type: 'integer', description: 'Task ID'),
        new OA\Property(property: 'schedule_id', type: 'integer', description: 'Schedule ID'),
        new OA\Property(property: 'sequence_id', type: 'integer', description: 'Task sequence order'),
        new OA\Property(property: 'action', type: 'string', description: 'Task action type'),
        new OA\Property(property: 'payload', type: 'string', description: 'Task payload data'),
        new OA\Property(property: 'time_offset', type: 'integer', description: 'Time offset in seconds'),
        new OA\Property(property: 'is_queued', type: 'boolean', description: 'Whether task is queued'),
        new OA\Property(property: 'continue_on_failure', type: 'boolean', description: 'Whether to continue on failure'),
        new OA\Property(property: 'created_at', type: 'string', format: 'date-time', description: 'Creation timestamp'),
        new OA\Property(property: 'updated_at', type: 'string', format: 'date-time', description: 'Last update timestamp'),
    ]
)]
#[OA\Schema(
    schema: 'TaskPagination',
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
    schema: 'TaskCreateRequest',
    type: 'object',
    required: ['action'],
    properties: [
        new OA\Property(property: 'action', type: 'string', description: 'Task action type'),
        new OA\Property(property: 'payload', type: 'string', nullable: true, description: 'Task payload data', default: ''),
        new OA\Property(property: 'time_offset', type: 'integer', nullable: true, description: 'Time offset in seconds', default: 0),
        new OA\Property(property: 'continue_on_failure', type: 'boolean', nullable: true, description: 'Whether to continue on failure', default: false),
    ]
)]
#[OA\Schema(
    schema: 'TaskCreateResponse',
    type: 'object',
    properties: [
        new OA\Property(property: 'id', type: 'integer', description: 'Created task ID'),
        new OA\Property(property: 'action', type: 'string', description: 'Task action type'),
        new OA\Property(property: 'sequence_id', type: 'integer', description: 'Task sequence order'),
    ]
)]
#[OA\Schema(
    schema: 'TaskUpdateRequest',
    type: 'object',
    properties: [
        new OA\Property(property: 'action', type: 'string', nullable: true, description: 'Task action type'),
        new OA\Property(property: 'payload', type: 'string', nullable: true, description: 'Task payload data'),
        new OA\Property(property: 'time_offset', type: 'integer', nullable: true, description: 'Time offset in seconds'),
        new OA\Property(property: 'continue_on_failure', type: 'boolean', nullable: true, description: 'Whether to continue on failure'),
    ]
)]
#[OA\Schema(
    schema: 'TaskSequenceUpdateRequest',
    type: 'object',
    required: ['sequence_id'],
    properties: [
        new OA\Property(property: 'sequence_id', type: 'integer', description: 'New sequence order for the task'),
    ]
)]
#[OA\Schema(
    schema: 'TaskStatusToggleResponse',
    type: 'object',
    properties: [
        new OA\Property(property: 'is_queued', type: 'integer', enum: [0, 1], description: 'New queued status'),
        new OA\Property(property: 'status', type: 'string', enum: ['queued', 'unqueued'], description: 'Status description'),
    ]
)]
class TaskController
{
    use CheckSubuserPermissionsTrait;

    /** Largest stored task payload, in bytes (the column is MEDIUMTEXT). */
    private const MAX_PAYLOAD_LENGTH = 1048576;

    #[OA\Get(
        path: '/api/user/servers/{uuidShort}/schedules/{scheduleId}/tasks',
        summary: 'Get schedule tasks',
        description: 'Retrieve all tasks for a specific schedule that the user owns or has subuser access to.',
        tags: ['User - Server Tasks'],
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
                description: 'Search term to filter tasks by action or payload',
                required: false,
                schema: new OA\Schema(type: 'string')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Schedule tasks retrieved successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/Task')),
                        new OA\Property(property: 'pagination', ref: '#/components/schemas/TaskPagination'),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Missing or invalid parameters'),
            new OA\Response(response: 401, description: 'Unauthorized - User not authenticated'),
            new OA\Response(response: 403, description: 'Forbidden - Access denied to server'),
            new OA\Response(response: 404, description: 'Not found - Server or schedule not found'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to retrieve tasks'),
        ]
    )]
    public function getTasks(Request $request, string $serverUuid, int $scheduleId): Response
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

        // Get schedule info and verify it belongs to this server
        $schedule = ServerSchedule::getScheduleById($scheduleId);
        if (!$schedule) {
            return ApiResponse::error('Schedule not found', 'SCHEDULE_NOT_FOUND', 404);
        }

        if ($schedule['server_id'] != $server['id']) {
            return ApiResponse::error('Schedule not found', 'SCHEDULE_NOT_FOUND', 404);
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

        // Get tasks from database with pagination
        $tasks = Task::searchTasks(
            page: $page,
            limit: $perPage,
            search: $search,
            scheduleId: $scheduleId
        );

        // Get total count for pagination
        $totalTasks = Task::getTasksByScheduleId($scheduleId);
        $total = count($totalTasks);

        return ApiResponse::success([
            'data' => $tasks,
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
        path: '/api/user/servers/{uuidShort}/schedules/{scheduleId}/tasks/{taskId}',
        summary: 'Get specific task',
        description: 'Retrieve details of a specific task for a schedule that the user owns or has subuser access to.',
        tags: ['User - Server Tasks'],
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
            new OA\Parameter(
                name: 'taskId',
                in: 'path',
                description: 'Task ID',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Task details retrieved successfully',
                content: new OA\JsonContent(ref: '#/components/schemas/Task')
            ),
            new OA\Response(response: 400, description: 'Bad request - Missing or invalid parameters'),
            new OA\Response(response: 401, description: 'Unauthorized - User not authenticated'),
            new OA\Response(response: 403, description: 'Forbidden - Access denied to server'),
            new OA\Response(response: 404, description: 'Not found - Server, schedule, or task not found'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to retrieve task'),
        ]
    )]
    public function getTask(Request $request, string $serverUuid, int $scheduleId, int $taskId): Response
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

        // Get schedule info and verify it belongs to this server
        $schedule = ServerSchedule::getScheduleById($scheduleId);
        if (!$schedule) {
            return ApiResponse::error('Schedule not found', 'SCHEDULE_NOT_FOUND', 404);
        }

        if ($schedule['server_id'] != $server['id']) {
            return ApiResponse::error('Schedule not found', 'SCHEDULE_NOT_FOUND', 404);
        }

        // Get task info
        $task = Task::getTaskById($taskId);
        if (!$task) {
            return ApiResponse::error('Task not found', 'TASK_NOT_FOUND', 404);
        }

        // Verify task belongs to this schedule
        if ($task['schedule_id'] != $scheduleId) {
            return ApiResponse::error('Task not found', 'TASK_NOT_FOUND', 404);
        }

        return ApiResponse::success($task);
    }

    #[OA\Post(
        path: '/api/user/servers/{uuidShort}/schedules/{scheduleId}/tasks',
        summary: 'Create task',
        description: 'Create a new task for a schedule with action validation and automatic sequence ordering.',
        tags: ['User - Server Tasks'],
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
            content: new OA\JsonContent(ref: '#/components/schemas/TaskCreateRequest')
        ),
        responses: [
            new OA\Response(
                response: 201,
                description: 'Task created successfully',
                content: new OA\JsonContent(ref: '#/components/schemas/TaskCreateResponse')
            ),
            new OA\Response(response: 400, description: 'Bad request - Missing required fields, invalid action, or invalid request body'),
            new OA\Response(response: 401, description: 'Unauthorized - User not authenticated'),
            new OA\Response(response: 403, description: 'Forbidden - Access denied to server'),
            new OA\Response(response: 404, description: 'Not found - Server or schedule not found'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to create task'),
        ]
    )]
    public function createTask(Request $request, string $serverUuid, int $scheduleId): Response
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

        // Get schedule info and verify it belongs to this server
        $schedule = ServerSchedule::getScheduleById($scheduleId);
        if (!$schedule) {
            return ApiResponse::error('Schedule not found', 'SCHEDULE_NOT_FOUND', 404);
        }

        if ($schedule['server_id'] != $server['id']) {
            return ApiResponse::error('Schedule not found', 'SCHEDULE_NOT_FOUND', 404);
        }

        // Parse request body. The payload is a string, or an object for programmable steps,
        // so its type is checked below together with the action.
        $body = RequestValidator::json($request, [
            'action' => 'required|string|max:191|single_line',
            'payload' => 'sometimes|nullable',
            'time_offset' => 'sometimes|nullable|integer|min:0|max:2147483647',
            'continue_on_failure' => 'sometimes|nullable|boolean',
        ]);
        if ($body instanceof Response) {
            return $body;
        }

        $action = $body['action'];

        // Validate action
        if (!Task::validateAction($action)) {
            return ApiResponse::error('Invalid action type', 'INVALID_ACTION', 400);
        }

        $rawPayload = $body['payload'] ?? '';
        $payload = is_string($rawPayload) ? trim($rawPayload) : '';

        if (in_array($action, ['power', 'command'], true)) {
            if ($payload === '') {
                return ApiResponse::error('Missing required field: payload', 'MISSING_REQUIRED_FIELD', 400);
            }
        } elseif (ScheduleSteps::isProgrammable($action)) {
            // Programmable steps carry a JSON payload; accept it as a string or an object.
            try {
                $payload = ScheduleSteps::normalize($action, is_array($rawPayload) ? (string) json_encode($rawPayload) : (is_string($rawPayload) ? $rawPayload : ''));
            } catch (\InvalidArgumentException $e) {
                return ApiResponse::error($e->getMessage(), 'INVALID_STEP_PAYLOAD', 400);
            }
        } else {
            $payload = is_string($rawPayload) ? $payload : '';
        }

        if (strlen($payload) > self::MAX_PAYLOAD_LENGTH) {
            return ApiResponse::error('Payload is too long', 'INVALID_DATA_LENGTH', 422);
        }

        // The task runs later on its own, so it needs the same permissions as the direct action.
        foreach (ScheduleTaskPermissions::required($action, $payload) as $requiredPermission) {
            $actionPermissionCheck = $this->checkPermission($request, $server, $requiredPermission);
            if ($actionPermissionCheck !== null) {
                return $actionPermissionCheck;
            }
        }

        if (in_array($action, ['backup', 'database_backup'], true)) {
            try {
                if ($action === 'database_backup' && $payload === '') {
                    return ApiResponse::error('Missing required field: payload', 'MISSING_REQUIRED_FIELD', 400);
                }
                \App\Services\Database\ServerDatabaseDumpService::parseBackupPayload($payload);
                \App\Services\Storage\StorageDestinationService::resolveForServer(
                    \App\Services\Storage\StorageDestinationService::destinationIdFromPayload($payload),
                    $server
                );
            } catch (\InvalidArgumentException $e) {
                return ApiResponse::error($e->getMessage(), 'INVALID_PAYLOAD', 400);
            } catch (\App\Services\Storage\StorageException $e) {
                return ApiResponse::error($e->getMessage(), $e->errorCode(), $e->status());
            }
        }

        if ($action === ScheduleContainerShellService::ACTION) {
            $shellError = $this->validateContainerShellTask($request, $server, $payload);
            if ($shellError !== null) {
                return $shellError;
            }
        }

        // Get next sequence ID for this schedule
        $nextSequenceId = Task::getNextSequenceId($scheduleId);

        // Create task data
        $taskData = [
            'schedule_id' => $scheduleId,
            'sequence_id' => $nextSequenceId,
            'action' => $action,
            'payload' => $payload,
            'time_offset' => (int) ($body['time_offset'] ?? 0),
            'is_queued' => 0,
            'created_by' => (int) ($request->attributes->get('user')['id'] ?? 0) ?: null,
            'continue_on_failure' => (int) ($body['continue_on_failure'] ?? 0),
        ];

        $taskId = Task::createTask($taskData);
        if (!$taskId) {
            return ApiResponse::error('Failed to create task', 'CREATION_FAILED', 500);
        }

        // Log activity
        $node = Node::getNodeById($server['node_id']);
        if (!$node) {
            return ApiResponse::error('Node not found', 'NODE_NOT_FOUND', 404);
        }
        $user = $request->attributes->get('user');
        $this->logActivity($server, $node, 'task_created', [
            'schedule_id' => $scheduleId,
            'schedule_name' => $schedule['name'],
            'task_id' => $taskId,
            'action' => $action,
            'sequence_id' => $nextSequenceId,
        ], $user);

        // Emit event
        global $eventManager;
        if (isset($eventManager) && $eventManager !== null) {
            $eventManager->emit(
                ServerTaskEvent::onServerTaskCreated(),
                [
                    'user_uuid' => $request->attributes->get('user')['uuid'],
                    'server_uuid' => $server['uuid'],
                    'schedule_id' => $scheduleId,
                    'task_id' => $taskId,
                ]
            );
        }

        return ApiResponse::success([
            'id' => $taskId,
            'action' => $body['action'],
            'sequence_id' => $nextSequenceId,
        ], 'Task created successfully', 201);
    }

    #[OA\Put(
        path: '/api/user/servers/{uuidShort}/schedules/{scheduleId}/tasks/{taskId}',
        summary: 'Update task',
        description: 'Update an existing task with new action validation and field updates.',
        tags: ['User - Server Tasks'],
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
            new OA\Parameter(
                name: 'taskId',
                in: 'path',
                description: 'Task ID',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/TaskUpdateRequest')
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'Task updated successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'message', type: 'string', description: 'Success message'),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Invalid action or invalid request body'),
            new OA\Response(response: 401, description: 'Unauthorized - User not authenticated'),
            new OA\Response(response: 403, description: 'Forbidden - Access denied to server'),
            new OA\Response(response: 404, description: 'Not found - Server, schedule, or task not found'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to update task'),
        ]
    )]
    public function updateTask(Request $request, string $serverUuid, int $scheduleId, int $taskId): Response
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

        // Get schedule info and verify it belongs to this server
        $schedule = ServerSchedule::getScheduleById($scheduleId);
        if (!$schedule) {
            return ApiResponse::error('Schedule not found', 'SCHEDULE_NOT_FOUND', 404);
        }

        if ($schedule['server_id'] != $server['id']) {
            return ApiResponse::error('Schedule not found', 'SCHEDULE_NOT_FOUND', 404);
        }

        // Get task info
        $task = Task::getTaskById($taskId);
        if (!$task) {
            return ApiResponse::error('Task not found', 'TASK_NOT_FOUND', 404);
        }

        // Verify task belongs to this schedule
        if ($task['schedule_id'] != $scheduleId) {
            return ApiResponse::error('Task not found', 'TASK_NOT_FOUND', 404);
        }

        // Parse request body. Only the documented task fields may be updated (the validator
        // drops every other key); this blocks re-homing a task onto another schedule via the
        // raw schedule_id column. Ordering stays on the dedicated sequence endpoint -
        // sequence_id is not writable here.
        $body = RequestValidator::json($request, [
            'action' => 'sometimes|required|string|max:191|single_line',
            'payload' => 'sometimes|nullable',
            'time_offset' => 'sometimes|nullable|integer|min:0|max:2147483647',
            'continue_on_failure' => 'sometimes|nullable|boolean',
        ], allowEmpty: true);
        if ($body instanceof Response) {
            return $body;
        }
        if (array_key_exists('time_offset', $body)) {
            $body['time_offset'] = (int) $body['time_offset'];
        }
        if (array_key_exists('continue_on_failure', $body)) {
            $body['continue_on_failure'] = (int) $body['continue_on_failure'];
        }
        if (empty($body)) {
            return ApiResponse::error('No updatable fields provided', 'INVALID_REQUEST_BODY', 400);
        }

        // Validate action if provided
        if (isset($body['action']) && !Task::validateAction($body['action'])) {
            return ApiResponse::error('Invalid action type', 'INVALID_ACTION', 400);
        }

        if (array_key_exists('payload', $body)) {
            $payloadValue = $body['payload'];
            if ($payloadValue === null) {
                $body['payload'] = '';
            } elseif (is_string($payloadValue)) {
                $body['payload'] = trim($payloadValue);
            } elseif (is_array($payloadValue) && ScheduleSteps::isProgrammable((string) ($body['action'] ?? $task['action']))) {
                $body['payload'] = (string) json_encode($payloadValue);
            } else {
                return ApiResponse::error('Invalid payload value', 'INVALID_PAYLOAD', 400);
            }
        }

        $finalAction = $body['action'] ?? $task['action'];
        $finalPayload = (string) (array_key_exists('payload', $body) ? $body['payload'] : ($task['payload'] ?? ''));
        if (ScheduleSteps::isProgrammable((string) $finalAction)) {
            try {
                $finalPayload = ScheduleSteps::normalize((string) $finalAction, $finalPayload);
            } catch (\InvalidArgumentException $e) {
                return ApiResponse::error($e->getMessage(), 'INVALID_STEP_PAYLOAD', 400);
            }
        }
        if (strlen($finalPayload) > self::MAX_PAYLOAD_LENGTH) {
            return ApiResponse::error('Payload is too long', 'INVALID_DATA_LENGTH', 422);
        }
        foreach (ScheduleTaskPermissions::required((string) $finalAction, $finalPayload) as $requiredPermission) {
            $actionPermissionCheck = $this->checkPermission($request, $server, $requiredPermission);
            if ($actionPermissionCheck !== null) {
                return $actionPermissionCheck;
            }
        }
        if (in_array($finalAction, ['power', 'command'], true)) {
            $effectivePayload = array_key_exists('payload', $body) ? $body['payload'] : ($task['payload'] ?? '');
            if (trim((string) $effectivePayload) === '') {
                return ApiResponse::error('Missing required field: payload', 'MISSING_REQUIRED_FIELD', 400);
            }
        }

        if (in_array($finalAction, ['backup', 'database_backup'], true)) {
            $effectivePayload = array_key_exists('payload', $body) ? $body['payload'] : ($task['payload'] ?? '');
            try {
                if ($finalAction === 'database_backup' && trim((string) $effectivePayload) === '') {
                    return ApiResponse::error('Missing required field: payload', 'MISSING_REQUIRED_FIELD', 400);
                }
                \App\Services\Database\ServerDatabaseDumpService::parseBackupPayload((string) $effectivePayload);
                \App\Services\Storage\StorageDestinationService::resolveForServer(
                    \App\Services\Storage\StorageDestinationService::destinationIdFromPayload((string) $effectivePayload),
                    $server
                );
            } catch (\InvalidArgumentException $e) {
                return ApiResponse::error($e->getMessage(), 'INVALID_PAYLOAD', 400);
            } catch (\App\Services\Storage\StorageException $e) {
                return ApiResponse::error($e->getMessage(), $e->errorCode(), $e->status());
            }
        }

        if ($finalAction === ScheduleContainerShellService::ACTION) {
            $shellError = $this->validateContainerShellTask(
                $request,
                $server,
                (string) (array_key_exists('payload', $body) ? $body['payload'] : ($task['payload'] ?? ''))
            );
            if ($shellError !== null) {
                return $shellError;
            }
        }

        $updatedFields = array_keys($body);

        // Write the action and payload that were checked above together, so a concurrent partial edit
        // cannot combine into a pair that was never checked.
        $body['action'] = (string) $finalAction;
        $body['payload'] = $finalPayload;
        // Whoever last changed what the task does is the one whose permissions it runs with.
        $body['created_by'] = (int) ($request->attributes->get('user')['id'] ?? 0) ?: null;

        // Update task
        if (!Task::updateTask($taskId, $body)) {
            return ApiResponse::error('Failed to update task', 'UPDATE_FAILED', 500);
        }

        // Log activity
        $node = Node::getNodeById($server['node_id']);
        if (!$node) {
            return ApiResponse::error('Node not found', 'NODE_NOT_FOUND', 404);
        }
        $user = $request->attributes->get('user');
        $this->logActivity($server, $node, 'task_updated', [
            'schedule_id' => $scheduleId,
            'schedule_name' => $schedule['name'],
            'task_id' => $taskId,
            'action' => $task['action'],
            'updated_fields' => $updatedFields,
        ], $user);
        // Emit event
        global $eventManager;
        if (isset($eventManager) && $eventManager !== null) {
            $eventManager->emit(
                ServerTaskEvent::onServerTaskUpdated(),
                [
                    'user_uuid' => $request->attributes->get('user')['uuid'],
                    'server_uuid' => $server['uuid'],
                    'schedule_id' => $scheduleId,
                    'task_id' => $taskId,
                ]
            );
        }

        return ApiResponse::success(null, 'Task updated successfully', 200);
    }

    #[OA\Put(
        path: '/api/user/servers/{uuidShort}/schedules/{scheduleId}/tasks/{taskId}/sequence',
        summary: 'Update task sequence',
        description: 'Update the sequence order of a task within a schedule.',
        tags: ['User - Server Tasks'],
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
            new OA\Parameter(
                name: 'taskId',
                in: 'path',
                description: 'Task ID',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/TaskSequenceUpdateRequest')
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'Task sequence updated successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'message', type: 'string', description: 'Success message'),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Missing sequence_id or invalid sequence_id'),
            new OA\Response(response: 401, description: 'Unauthorized - User not authenticated'),
            new OA\Response(response: 403, description: 'Forbidden - Access denied to server'),
            new OA\Response(response: 404, description: 'Not found - Server, schedule, or task not found'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to update task sequence'),
        ]
    )]
    public function updateTaskSequence(Request $request, string $serverUuid, int $scheduleId, int $taskId): Response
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

        // Get schedule info and verify it belongs to this server
        $schedule = ServerSchedule::getScheduleById($scheduleId);
        if (!$schedule) {
            return ApiResponse::error('Schedule not found', 'SCHEDULE_NOT_FOUND', 404);
        }

        if ($schedule['server_id'] != $server['id']) {
            return ApiResponse::error('Schedule not found', 'SCHEDULE_NOT_FOUND', 404);
        }

        // Get task info
        $task = Task::getTaskById($taskId);
        if (!$task) {
            return ApiResponse::error('Task not found', 'TASK_NOT_FOUND', 404);
        }

        // Verify task belongs to this schedule
        if ($task['schedule_id'] != $scheduleId) {
            return ApiResponse::error('Task not found', 'TASK_NOT_FOUND', 404);
        }

        // Parse request body
        $body = RequestValidator::json($request, [
            'sequence_id' => 'required|integer|max:2147483647',
        ]);
        if ($body instanceof Response) {
            return $body;
        }

        $newSequenceId = (int) $body['sequence_id'];
        if ($newSequenceId <= 0) {
            return ApiResponse::error('Invalid sequence_id', 'INVALID_SEQUENCE_ID', 400);
        }

        // Update task sequence
        if (!Task::updateSequenceOrder($taskId, $newSequenceId)) {
            return ApiResponse::error('Failed to update task sequence', 'UPDATE_FAILED', 500);
        }

        // Log activity
        $node = Node::getNodeById($server['node_id']);
        if (!$node) {
            return ApiResponse::error('Node not found', 'NODE_NOT_FOUND', 404);
        }
        $user = $request->attributes->get('user');
        $this->logActivity($server, $node, 'task_sequence_updated', [
            'schedule_id' => $scheduleId,
            'schedule_name' => $schedule['name'],
            'task_id' => $taskId,
            'action' => $task['action'],
            'old_sequence' => $task['sequence_id'],
            'new_sequence' => $newSequenceId,
        ], $user);

        // Emit event
        global $eventManager;
        if (isset($eventManager) && $eventManager !== null) {
            $eventManager->emit(
                ServerTaskEvent::onServerTaskSequenceUpdated(),
                [
                    'user_uuid' => $request->attributes->get('user')['uuid'],
                    'server_uuid' => $server['uuid'],
                    'schedule_id' => $scheduleId,
                    'task_id' => $taskId,
                ]
            );
        }

        return ApiResponse::success(null, 'Task sequence updated successfully', 200);
    }

    #[OA\Put(
        path: '/api/user/servers/{uuidShort}/schedules/{scheduleId}/tasks/{taskId}/queue',
        summary: 'Toggle task queued status',
        description: 'Toggle the queued status of a task (queue/unqueue).',
        tags: ['User - Server Tasks'],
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
            new OA\Parameter(
                name: 'taskId',
                in: 'path',
                description: 'Task ID',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Task queued status toggled successfully',
                content: new OA\JsonContent(ref: '#/components/schemas/TaskStatusToggleResponse')
            ),
            new OA\Response(response: 400, description: 'Bad request - Missing or invalid parameters'),
            new OA\Response(response: 401, description: 'Unauthorized - User not authenticated'),
            new OA\Response(response: 403, description: 'Forbidden - Access denied to server'),
            new OA\Response(response: 404, description: 'Not found - Server, schedule, or task not found'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to toggle task status'),
        ]
    )]
    public function toggleTaskQueuedStatus(Request $request, string $serverUuid, int $scheduleId, int $taskId): Response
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

        // Get schedule info and verify it belongs to this server
        $schedule = ServerSchedule::getScheduleById($scheduleId);
        if (!$schedule) {
            return ApiResponse::error('Schedule not found', 'SCHEDULE_NOT_FOUND', 404);
        }

        if ($schedule['server_id'] != $server['id']) {
            return ApiResponse::error('Schedule not found', 'SCHEDULE_NOT_FOUND', 404);
        }

        // Get task info
        $task = Task::getTaskById($taskId);
        if (!$task) {
            return ApiResponse::error('Task not found', 'TASK_NOT_FOUND', 404);
        }

        // Verify task belongs to this schedule
        if ($task['schedule_id'] != $scheduleId) {
            return ApiResponse::error('Task not found', 'TASK_NOT_FOUND', 404);
        }

        // Toggle queued status
        $newQueuedStatus = !$task['is_queued'];
        if (!Task::updateQueuedStatus($taskId, $newQueuedStatus)) {
            return ApiResponse::error('Failed to toggle task queued status', 'TOGGLE_FAILED', 500);
        }

        $statusText = $newQueuedStatus ? 'queued' : 'unqueued';

        // Log activity
        $node = Node::getNodeById($server['node_id']);
        if (!$node) {
            return ApiResponse::error('Node not found', 'NODE_NOT_FOUND', 404);
        }
        $user = $request->attributes->get('user');
        $this->logActivity($server, $node, 'task_queued_status_toggled', [
            'schedule_id' => $scheduleId,
            'schedule_name' => $schedule['name'],
            'task_id' => $taskId,
            'action' => $task['action'],
            'new_status' => $statusText,
        ], $user);

        // Emit event
        global $eventManager;
        if (isset($eventManager) && $eventManager !== null) {
            $eventManager->emit(
                ServerEvent::onServerTaskStatusToggled(),
                [
                    'user_uuid' => $request->attributes->get('user')['uuid'],
                    'server_uuid' => $server['uuid'],
                    'schedule_id' => $scheduleId,
                    'task_id' => $taskId,
                ]
            );
        }

        return ApiResponse::success([
            'is_queued' => $newQueuedStatus ? 1 : 0,
            'status' => $statusText,
        ], "Task {$statusText} successfully", 200);
    }

    #[OA\Delete(
        path: '/api/user/servers/{uuidShort}/schedules/{scheduleId}/tasks/{taskId}',
        summary: 'Delete task',
        description: 'Delete a task from a schedule. Cannot delete queued tasks.',
        tags: ['User - Server Tasks'],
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
            new OA\Parameter(
                name: 'taskId',
                in: 'path',
                description: 'Task ID',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Task deleted successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'message', type: 'string', description: 'Success message'),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Missing parameters or task is queued'),
            new OA\Response(response: 401, description: 'Unauthorized - User not authenticated'),
            new OA\Response(response: 403, description: 'Forbidden - Access denied to server'),
            new OA\Response(response: 404, description: 'Not found - Server, schedule, or task not found'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to delete task'),
        ]
    )]
    public function deleteTask(Request $request, string $serverUuid, int $scheduleId, int $taskId): Response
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

        // Get schedule info and verify it belongs to this server
        $schedule = ServerSchedule::getScheduleById($scheduleId);
        if (!$schedule) {
            return ApiResponse::error('Schedule not found', 'SCHEDULE_NOT_FOUND', 404);
        }

        if ($schedule['server_id'] != $server['id']) {
            return ApiResponse::error('Schedule not found', 'SCHEDULE_NOT_FOUND', 404);
        }

        // Get task info
        $task = Task::getTaskById($taskId);
        if (!$task) {
            return ApiResponse::error('Task not found', 'TASK_NOT_FOUND', 404);
        }

        // Verify task belongs to this schedule
        if ($task['schedule_id'] != $scheduleId) {
            return ApiResponse::error('Task not found', 'TASK_NOT_FOUND', 404);
        }

        // Check if task is currently queued
        if ($task['is_queued']) {
            return ApiResponse::error('Cannot delete task while it is queued', 'TASK_QUEUED', 400);
        }

        // Delete task
        if (!Task::deleteTask($taskId)) {
            return ApiResponse::error('Failed to delete task', 'DELETE_FAILED', 500);
        }

        // Reorder remaining tasks
        Task::reorderTasks($scheduleId);

        // Log activity
        $node = Node::getNodeById($server['node_id']);
        if (!$node) {
            return ApiResponse::error('Node not found', 'NODE_NOT_FOUND', 404);
        }
        $user = $request->attributes->get('user');
        $this->logActivity($server, $node, 'task_deleted', [
            'schedule_id' => $scheduleId,
            'schedule_name' => $schedule['name'],
            'task_id' => $taskId,
            'action' => $task['action'],
            'sequence_id' => $task['sequence_id'],
        ], $user);

        // Emit event
        global $eventManager;
        if (isset($eventManager) && $eventManager !== null) {
            $eventManager->emit(
                ServerTaskEvent::onServerTaskDeleted(),
                [
                    'user_uuid' => $request->attributes->get('user')['uuid'],
                    'server_uuid' => $server['uuid'],
                    'schedule_id' => $scheduleId,
                    'task_id' => $taskId,
                ]
            );
        }

        return ApiResponse::success(null, 'Task deleted successfully', 200);
    }

    /**
     * Get task with schedule information.
     *
     * @param Request $request The HTTP request
     * @param string $serverUuid The server UUID
     * @param int $scheduleId The schedule ID
     * @param int $taskId The task ID
     *
     * @return Response The HTTP response
     */
    public function getTaskWithSchedule(Request $request, string $serverUuid, int $scheduleId, int $taskId): Response
    {
        // Get server info
        $server = Server::getServerByUuid($serverUuid);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }

        // Get schedule info and verify it belongs to this server
        $schedule = ServerSchedule::getScheduleById($scheduleId);
        if (!$schedule) {
            return ApiResponse::error('Schedule not found', 'SCHEDULE_NOT_FOUND', 404);
        }

        if ($schedule['server_id'] != $server['id']) {
            return ApiResponse::error('Schedule not found', 'SCHEDULE_NOT_FOUND', 404);
        }

        // Get task with schedule info
        $task = Task::getTaskWithSchedule($taskId);
        if (!$task) {
            return ApiResponse::error('Task not found', 'TASK_NOT_FOUND', 404);
        }

        // Verify task belongs to this schedule
        if ($task['schedule_id'] != $scheduleId) {
            return ApiResponse::error('Task not found', 'TASK_NOT_FOUND', 404);
        }

        return ApiResponse::success($task);
    }

    #[OA\Get(
        path: '/api/user/servers/{uuidShort}/schedules/{scheduleId}/tasks/with-schedule',
        summary: 'Get tasks with schedule',
        description: 'Retrieve all tasks for a schedule with schedule information included.',
        tags: ['User - Server Tasks'],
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
                description: 'Tasks with schedule information retrieved successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/Task')),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Missing or invalid parameters'),
            new OA\Response(response: 401, description: 'Unauthorized - User not authenticated'),
            new OA\Response(response: 403, description: 'Forbidden - Access denied to server'),
            new OA\Response(response: 404, description: 'Not found - Server or schedule not found'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to retrieve tasks'),
        ]
    )]
    public function getTasksWithSchedule(Request $request, string $serverUuid, int $scheduleId): Response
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

        // Get schedule info and verify it belongs to this server
        $schedule = ServerSchedule::getScheduleById($scheduleId);
        if (!$schedule) {
            return ApiResponse::error('Schedule not found', 'SCHEDULE_NOT_FOUND', 404);
        }

        if ($schedule['server_id'] != $server['id']) {
            return ApiResponse::error('Schedule not found', 'SCHEDULE_NOT_FOUND', 404);
        }

        // Get tasks with schedule info
        $tasks = Task::getTasksWithScheduleByScheduleId($scheduleId);

        return ApiResponse::success($tasks);
    }

    #[OA\Get(
        path: '/api/user/servers/{uuidShort}/tasks/queued',
        summary: 'Get queued tasks',
        description: 'Retrieve all queued tasks for a server across all schedules.',
        tags: ['User - Server Tasks'],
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
                description: 'Queued tasks retrieved successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/Task')),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Missing or invalid UUID short'),
            new OA\Response(response: 401, description: 'Unauthorized - User not authenticated'),
            new OA\Response(response: 403, description: 'Forbidden - Access denied to server'),
            new OA\Response(response: 404, description: 'Not found - Server not found'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to retrieve queued tasks'),
        ]
    )]
    public function getQueuedTasks(Request $request, string $serverUuid): Response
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

        // Get all schedules for this server
        $schedules = ServerSchedule::getSchedulesByServerId($server['id']);
        $scheduleIds = array_column($schedules, 'id');

        if (empty($scheduleIds)) {
            return ApiResponse::success([]);
        }

        // Get queued tasks for all schedules of this server
        $allQueuedTasks = Task::getQueuedTasks();
        $serverQueuedTasks = array_filter($allQueuedTasks, function ($task) use ($scheduleIds) {
            return in_array($task['schedule_id'], $scheduleIds);
        });

        return ApiResponse::success(array_values($serverQueuedTasks));
    }

    #[OA\Get(
        path: '/api/user/servers/{uuidShort}/tasks/ready',
        summary: 'Get ready tasks',
        description: 'Retrieve all ready tasks for a server across all schedules.',
        tags: ['User - Server Tasks'],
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
                description: 'Ready tasks retrieved successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/Task')),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Missing or invalid UUID short'),
            new OA\Response(response: 401, description: 'Unauthorized - User not authenticated'),
            new OA\Response(response: 403, description: 'Forbidden - Access denied to server'),
            new OA\Response(response: 404, description: 'Not found - Server not found'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to retrieve ready tasks'),
        ]
    )]
    public function getReadyTasks(Request $request, string $serverUuid): Response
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

        // Get all schedules for this server
        $schedules = ServerSchedule::getSchedulesByServerId($server['id']);
        $scheduleIds = array_column($schedules, 'id');

        if (empty($scheduleIds)) {
            return ApiResponse::success([]);
        }

        // Get ready tasks for all schedules of this server
        $allReadyTasks = Task::getReadyTasks();
        $serverReadyTasks = array_filter($allReadyTasks, function ($task) use ($scheduleIds) {
            return in_array($task['schedule_id'], $scheduleIds);
        });

        return ApiResponse::success(array_values($serverReadyTasks));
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
     * Container Shell tasks run arbitrary commands inside the container, so besides the admin
     * switch and a valid payload the user also needs console access (control.console).
     */
    private function validateContainerShellTask(Request $request, array $server, string $payload): ?Response
    {
        $permissionCheck = $this->checkPermission($request, $server, SubuserPermissions::CONTROL_CONSOLE);
        if ($permissionCheck !== null) {
            return $permissionCheck;
        }

        $error = (new ScheduleContainerShellService())->validateTaskInput($payload);
        if ($error !== null) {
            return ApiResponse::error($error, 'INVALID_PAYLOAD', 400);
        }

        return null;
    }
}
