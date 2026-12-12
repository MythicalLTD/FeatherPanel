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
use App\Chat\Server;
use App\SubuserPermissions;
use App\Chat\ServerActivity;
use App\Chat\ServerDatabase;
use App\Chat\DatabaseInstance;
use App\Plugins\Events\Events\ServerEvent;
use App\Services\FeatherNest\FeatherNestInstances;

/**
 * Tool to delete a database for a server.
 */
class DeleteDatabaseTool implements ToolInterface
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
                'action_type' => 'delete_database',
            ];
        }

        // Verify user has access
        if (!ToolServerAccess::allowed($user, $server, SubuserPermissions::DATABASE_DELETE)) {
            return [
                'success' => false,
                'error' => 'Access denied to server',
                'action_type' => 'delete_database',
            ];
        }

        // Get database identifier (ID or name)
        $databaseId = $params['database_id'] ?? null;
        $databaseName = $params['database_name'] ?? null;
        $database = null;

        if ($databaseId) {
            $database = ServerDatabase::getServerDatabaseById((int) $databaseId);
        } elseif ($databaseName) {
            // Get all databases for this server and find by name
            $databases = ServerDatabase::getServerDatabasesWithDetailsByServerId($server['id']);
            $normalizedRequestedName = $this->normalizeDatabaseIdentifier((string) $databaseName);
            foreach ($databases as $db) {
                $normalizedDatabaseName = $this->normalizeDatabaseIdentifier((string) $db['database']);
                $normalizedUsername = $this->normalizeDatabaseIdentifier((string) $db['username']);

                if (
                    $db['database'] === $databaseName
                    || $db['username'] === $databaseName
                    || $normalizedDatabaseName === $normalizedRequestedName
                    || $normalizedUsername === $normalizedRequestedName
                    || str_ends_with($normalizedDatabaseName, $normalizedRequestedName)
                    || str_contains($normalizedDatabaseName, $normalizedRequestedName)
                ) {
                    $database = $db;
                    break;
                }
            }
        }

        if (!$database) {
            return [
                'success' => false,
                'error' => 'Database not found. Please specify a database ID or name.',
                'action_type' => 'delete_database',
            ];
        }

        // Verify database belongs to this server
        if ($database['server_id'] != $server['id']) {
            return [
                'success' => false,
                'error' => 'Database not found on this server',
                'action_type' => 'delete_database',
            ];
        }

        // Get database host
        $databaseHost = DatabaseInstance::getDatabaseById($database['database_host_id']);
        if (!$databaseHost) {
            return [
                'success' => false,
                'error' => 'Database host not found',
                'action_type' => 'delete_database',
            ];
        }

        // Delete database from host and database record
        try {
            // Delete from database host (this is a simplified version - actual implementation may vary)
            // The controller has a deleteDatabaseFromHost method, but we'll use the Chat model method
            if (FeatherNestInstances::isNestRow($database)) {
                FeatherNestInstances::destroy($database, $databaseHost);
            }
            if (!ServerDatabase::deleteServerDatabase($database['id'])) {
                return [
                    'success' => false,
                    'error' => 'Failed to delete database',
                    'action_type' => 'delete_database',
                ];
            }
        } catch (\Exception $e) {
            $this->app->getLogger()->error('DeleteDatabaseTool error: ' . $e->getMessage());

            return [
                'success' => false,
                'error' => 'Failed to delete database: ' . $e->getMessage(),
                'action_type' => 'delete_database',
            ];
        }

        // Log activity
        $node = Node::getNodeById($server['node_id']);
        if ($node) {
            ServerActivity::createActivity([
                'server_id' => $server['id'],
                'node_id' => $server['node_id'],
                'user_id' => $user['id'],
                'event' => 'database_deleted',
                'metadata' => json_encode([
                    'database_id' => $database['id'],
                    'database_name' => $database['database'],
                    'username' => $database['username'],
                ]),
            ]);
        }

        // Emit event
        global $eventManager;
        if (isset($eventManager) && $eventManager !== null) {
            $eventManager->emit(
                ServerEvent::onServerDatabaseDeleted(),
                [
                    'user_uuid' => $user['uuid'],
                    'server_uuid' => $server['uuid'],
                    'database_id' => $database['id'],
                ]
            );
        }

        return [
            'success' => true,
            'action_type' => 'delete_database',
            'database_id' => $database['id'],
            'database_name' => $database['database'],
            'username' => $database['username'],
            'server_name' => $server['name'],
            'message' => "Database '{$database['database']}' (user: {$database['username']}) deleted successfully from server '{$server['name']}'",
        ];
    }

    public function getDescription(): string
    {
        return 'Delete a database for a server. Requires database ID or name. This will permanently delete the database and its user from the database host.';
    }

    public function getParameters(): array
    {
        return [
            'server_uuid' => 'Server UUID (optional, can use server_name instead)',
            'server_name' => 'Server name (optional, can use server_uuid instead)',
            'database_id' => 'Database ID (required if database_name not provided)',
            'database_name' => 'Database name or username (required if database_id not provided)',
        ];
    }

    private function normalizeDatabaseIdentifier(string $value): string
    {
        return preg_replace('/[^a-z0-9]+/', '', strtolower($value)) ?? '';
    }
}
