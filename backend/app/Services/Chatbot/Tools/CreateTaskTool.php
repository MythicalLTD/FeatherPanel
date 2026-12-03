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

namespace App\Services\Chatbot\Tools;

use App\App;
use App\Chat\Node;
use App\Chat\Task;
use App\Chat\Server;
use App\SubuserPermissions;
use App\Chat\ServerActivity;
use App\Chat\ServerSchedule;
use App\Helpers\ScheduleTaskPermissions;
use App\Plugins\Events\Events\ServerEvent;

/**
 * Tool to create a task for a schedule.
 */
class CreateTaskTool implements ToolInterface
{
    private $app;

    public function __construct()
    {
        $this->app = App::getInstance(true);
    }

    public function execute(array $params, array $user, array $pageContext = []): mixed
    {
        // Get server identifier
        $serverIdentifier = $params['server_uuid'] ?? $params['server_name'] ?? null;
        $server = null;

        // If no identifier provided, try to get server from pageContext
        if (!$serverIdentifier && isset($pageContext['server'])) {
            $contextServer = $pageContext['server'];
            $serverUuidShort = $contextServer['uuidShort'] ?? null;

            if ($serverUuidShort) {
                $server = Server::getServerByUuidShort($serverUuidShort);
            }
        }

        // Resolve server if identifier provided
        if ($serverIdentifier && !$server) {
            $server = Server::getServerByUuid($serverIdentifier);

            if (!$server) {
                $server = Server::getServerByUuidShort($serverIdentifier);
            }

            if (!$server) {
                $servers = Server::searchServers(
                    page: 1,
                    limit: 10,
                    search: $serverIdentifier,
                    ownerId: $user['id']
                );
                if (!empty($servers)) {
                    $server = $servers[0];
                }
            }
        }

        if (!$server) {
            return [
                'success' => false,
                'error' => 'Server not found. Please specify a server UUID or name, or ensure you are viewing a server page.',
                'action_type' => 'create_task',
            ];
        }

        // Verify user has access
        if (!ToolServerAccess::allowed($user, $server, SubuserPermissions::SCHEDULE_UPDATE)) {
            return [
                'success' => false,
                'error' => 'Access denied to server',
                'action_type' => 'create_task',
            ];
        }

        // Get schedule identifier (ID or name)
        $scheduleId = $params['schedule_id'] ?? null;
        $scheduleName = $params['schedule_name'] ?? null;
        $schedule = null;

        if ($scheduleId) {
            $schedule = ServerSchedule::getScheduleById((int) $scheduleId);
        } elseif ($scheduleName) {
            // Search for schedule by name
            $schedules = ServerSchedule::searchSchedules(
                page: 1,
                limit: 10,
                search: $scheduleName,
                serverId: $server['id']
            );
            if (!empty($schedules)) {
                $schedule = $schedules[0];
            }
        }

        if (!$schedule) {
            return [
                'success' => false,
                'error' => 'Schedule not found. Please specify a schedule ID or name.',
                'action_type' => 'create_task',
            ];
        }

        // Verify schedule belongs to this server
        if ($schedule['server_id'] != $server['id']) {
            return [
                'success' => false,
                'error' => 'Schedule not found on this server',
                'action_type' => 'create_task',
            ];
        }

        // Validate action
        if (!isset($params['action']) || trim($params['action']) === '') {
            return [
                'success' => false,
                'error' => 'Task action is required',
                'action_type' => 'create_task',
            ];
        }

        $action = trim($params['action']);
        if (!Task::validateAction($action)) {
            return [
                'success' => false,
                'error' => "Invalid task action: {$action}. Valid actions are: power, backup, command, restart, kill, install, update, start, stop",
                'action_type' => 'create_task',
            ];
        }

        if ($action === 'container_shell') {
            return [
                'success' => false,
                'error' => 'Container shell tasks (docker exec) cannot be created or modified by the assistant; use the schedule task form.',
                'action_type' => 'create_task',
            ];
        }

        // Validate payload
        $rawPayload = $params['payload'] ?? '';
        if (is_array($rawPayload)) {
            $payload = json_encode($rawPayload);
        } elseif (is_string($rawPayload)) {
            $payload = trim($rawPayload);
        } else {
            $payload = '';
        }
        if (in_array($action, ['power', 'command'], true) && $payload === '') {
            return [
                'success' => false,
                'error' => "Task action '{$action}' requires a payload",
                'action_type' => 'create_task',
            ];
        }

        if (ScheduleTaskPermissions::missing((int) $user['id'], (int) $server['id'], $action, $payload) !== null) {
            return [
                'success' => false,
                'error' => 'You do not have permission to create this kind of task',
                'action_type' => 'create_task',
            ];
        }

        if (in_array($action, ['backup', 'database_backup'], true)) {
            try {
                if ($action === 'database_backup' && $payload === '') {
                    return [
                        'success' => false,
                        'error' => "Task action '{$action}' requires a payload",
                        'action_type' => 'create_task',
                    ];
                }
                \App\Services\Database\ServerDatabaseDumpService::parseBackupPayload($payload);
            } catch (\InvalidArgumentException $e) {
                return [
                    'success' => false,
                    'error' => $e->getMessage(),
                    'action_type' => 'create_task',
                ];
            }
        }

        // Get next sequence ID
        $nextSequenceId = Task::getNextSequenceId($schedule['id']);

        // Create task
        $taskData = [
            'schedule_id' => $schedule['id'],
            'sequence_id' => $nextSequenceId,
            'action' => $action,
            'payload' => $payload,
            'time_offset' => isset($params['time_offset']) ? (int) $params['time_offset'] : 0,
            'is_queued' => 0,
            'created_by' => (int) ($user['id'] ?? 0) ?: null,
            'continue_on_failure' => isset($params['continue_on_failure']) ? ((bool) $params['continue_on_failure'] ? 1 : 0) : 0,
        ];

        $taskId = Task::createTask($taskData);
        if (!$taskId) {
            return [
                'success' => false,
                'error' => 'Failed to create task',
                'action_type' => 'create_task',
            ];
        }

        // Log activity
        $node = Node::getNodeById($server['node_id']);
        if ($node) {
            ServerActivity::createActivity([
                'server_id' => $server['id'],
                'node_id' => $server['node_id'],
                'user_id' => $user['id'],
                'event' => 'task_created',
                'metadata' => json_encode([
                    'schedule_id' => $schedule['id'],
                    'schedule_name' => $schedule['name'],
                    'task_id' => $taskId,
                    'action' => $action,
                    'sequence_id' => $nextSequenceId,
                ]),
            ]);
        }

        // Emit event
        global $eventManager;
        if (isset($eventManager) && $eventManager !== null) {
            $eventManager->emit(
                ServerEvent::onServerTaskCreated(),
                [
                    'user_uuid' => $user['uuid'],
                    'server_uuid' => $server['uuid'],
                    'schedule_id' => $schedule['id'],
                    'task_id' => $taskId,
                ]
            );
        }

        return [
            'success' => true,
            'action_type' => 'create_task',
            'task_id' => $taskId,
            'schedule_id' => $schedule['id'],
            'schedule_name' => $schedule['name'],
            'action' => $action,
            'sequence_id' => $nextSequenceId,
            'server_name' => $server['name'],
            'message' => "Task '{$action}' created successfully for schedule '{$schedule['name']}' on server '{$server['name']}'",
        ];
    }

    public function getDescription(): string
    {
        return 'Create a task for an existing schedule. Requires schedule ID or name, action, and optionally payload (required for power/command actions).';
    }

    public function getParameters(): array
    {
        return [
            'server_uuid' => 'Server UUID (optional, can use server_name instead)',
            'server_name' => 'Server name (optional, can use server_uuid instead)',
            'schedule_id' => 'Schedule ID (required if schedule_name not provided)',
            'schedule_name' => 'Schedule name (required if schedule_id not provided)',
            'action' => 'Task action (required: power, backup, command, restart, kill, install, update, start, stop)',
            'payload' => 'Task payload. Required for power/command. For backup use JSON: {"type":"files","ignored_files":"*.log"} or {"type":"database","databases":"all"|[1,2],"directory":"/.featherpanel-database-backups"} or {"type":"full","databases":"all","include_metadata":true,"include_encrypted":false,"include_activities":false}',
            'time_offset' => 'Time offset in minutes (optional, default: 0)',
            'continue_on_failure' => 'Continue on failure (optional, boolean, default: false)',
        ];
    }
}
