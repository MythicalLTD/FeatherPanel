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
use App\Chat\User;
use App\Chat\Backup;
use App\Chat\Activity;
use App\Helpers\ApiResponse;
use OpenApi\Attributes as OA;
use App\CloudFlare\CloudFlareRealIP;
use App\Services\NodeVisibilityService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use App\Services\Backup\ServerFromBackupService;
use App\Services\Backup\ServerFromBackupException;

/**
 * Backups across all servers, including backups kept after their server was deleted,
 * and the data the "create server from backup" wizard needs.
 */
#[OA\Tag(name: 'Admin - Server Backups', description: 'Browse server backups, including kept backups of deleted servers')]
class ServerBackupsController
{
    #[OA\Get(
        path: '/api/admin/server-backups',
        summary: 'List server backups',
        description: 'Backups of all servers, newest first. scope=kept lists only backups kept after their server was deleted.',
        tags: ['Admin - Server Backups'],
        parameters: [
            new OA\Parameter(name: 'page', in: 'query', required: false, schema: new OA\Schema(type: 'integer', default: 1)),
            new OA\Parameter(name: 'limit', in: 'query', required: false, schema: new OA\Schema(type: 'integer', default: 20)),
            new OA\Parameter(name: 'scope', in: 'query', required: false, schema: new OA\Schema(type: 'string', enum: ['all', 'kept', 'live'])),
            new OA\Parameter(name: 'search', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'node_id', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Backups'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden'),
        ]
    )]
    public function index(Request $request): Response
    {
        $page = max(1, (int) $request->query->get('page', 1));
        $limit = max(1, min(100, (int) $request->query->get('limit', 20)));
        $scope = (string) $request->query->get('scope', 'all');
        if (!in_array($scope, ['all', 'kept', 'live'], true)) {
            $scope = 'all';
        }
        $allowedNodeIds = NodeVisibilityService::getEffectiveAllowedNodeIds($request->attributes->get('user'), 'wings');
        $requestedNodeId = (int) $request->query->get('node_id', 0);
        if ($requestedNodeId > 0 && !NodeVisibilityService::canViewNode($request->attributes->get('user'), 'wings', $requestedNodeId)) {
            return ApiResponse::error('Node not found', 'NODE_NOT_FOUND', 404);
        }
        $result = Backup::searchForAdmin($page, $limit, [
            'scope' => $scope,
            'search' => (string) $request->query->get('search', ''),
            'node_id' => $requestedNodeId,
            'allowed_node_ids' => $allowedNodeIds,
        ]);

        $nodeIds = [];
        $ownerIds = [];
        foreach ($result['data'] as $row) {
            $nodeId = (int) ($row['server_node_id'] ?? $row['kept_node_id'] ?? 0);
            if ($nodeId > 0) {
                $nodeIds[$nodeId] = true;
            }
            $ownerId = (int) ($row['server_owner_id'] ?? $row['kept_owner_id'] ?? 0);
            if ($ownerId > 0) {
                $ownerIds[$ownerId] = true;
            }
        }
        $nodes = [];
        foreach (array_keys($nodeIds) as $id) {
            $node = Node::getNodeById($id);
            if ($node) {
                $nodes[$id] = ['id' => $id, 'name' => (string) ($node['name'] ?? '')];
            }
        }
        $owners = [];
        foreach (array_keys($ownerIds) as $id) {
            $user = User::getUserById($id);
            if ($user) {
                $owners[$id] = ['id' => $id, 'username' => (string) ($user['username'] ?? ''), 'email' => (string) ($user['email'] ?? '')];
            }
        }

        $backups = [];
        foreach ($result['data'] as $row) {
            $kept = empty($row['server_id']) && !empty($row['kept_at']);
            $nodeId = (int) ($row['server_node_id'] ?? $row['kept_node_id'] ?? 0);
            $ownerId = (int) ($row['server_owner_id'] ?? $row['kept_owner_id'] ?? 0);
            $adapter = ServerFromBackupService::adapterOf($row);
            $backups[] = [
                'uuid' => (string) $row['uuid'],
                'name' => (string) $row['name'],
                'adapter' => $adapter,
                'bytes' => (int) $row['bytes'],
                'is_successful' => (int) $row['is_successful'] === 1,
                'is_locked' => (int) $row['is_locked'] === 1,
                'created_at' => $row['created_at'],
                'completed_at' => $row['completed_at'],
                'kept' => $kept,
                'kept_at' => $row['kept_at'],
                'has_snapshot' => (int) ($row['has_snapshot'] ?? 0) === 1,
                'server' => $kept ? null : [
                    'id' => (int) $row['server_id'],
                    'name' => $row['server_name'],
                    'uuid' => $row['server_uuid'],
                    'uuid_short' => $row['server_uuid_short'],
                ],
                'source_server' => [
                    'uuid' => $row['server_uuid'] ?? $row['source_server_uuid'],
                    'name' => $row['server_name'] ?? $row['source_server_name'],
                ],
                'node' => $nodes[$nodeId] ?? null,
                'owner' => $owners[$ownerId] ?? null,
                'restorable' => (int) $row['is_successful'] === 1 && in_array($adapter, ServerFromBackupService::RESTORABLE_ADAPTERS, true),
            ];
        }

        $total = $result['total'];

        return ApiResponse::success([
            'backups' => $backups,
            'pagination' => [
                'current_page' => $page,
                'per_page' => $limit,
                'total_records' => $total,
                'total_pages' => (int) max(1, ceil($total / $limit)),
                'has_next' => $page * $limit < $total,
                'has_prev' => $page > 1,
            ],
        ], 'Backups fetched successfully', 200);
    }

    #[OA\Get(
        path: '/api/admin/server-backups/{uuid}',
        summary: 'Get a backup for the create-server wizard',
        description: 'The backup, the nodes a server can be created on from it and the settings to prefill (from the settings stored with the backup, or the current settings of its server).',
        tags: ['Admin - Server Backups'],
        parameters: [new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 200, description: 'Backup and prefill'),
            new OA\Response(response: 404, description: 'Backup not found'),
        ]
    )]
    public function show(Request $request, string $uuid): Response
    {
        $backup = Backup::getBackupByUuid(strtolower($uuid));
        if (!$backup) {
            return ApiResponse::error('Backup not found', 'BACKUP_NOT_FOUND', 404);
        }
        $presented = ServerFromBackupService::present($backup);
        if (!$this->isBackupVisibleToActor($request, $presented)) {
            return ApiResponse::error('Backup not found', 'BACKUP_NOT_FOUND', 404);
        }
        $actorAllowedNodeIds = NodeVisibilityService::getEffectiveAllowedNodeIds($request->attributes->get('user'), 'wings');
        if ($actorAllowedNodeIds !== null) {
            $presented['allowed_node_ids'] = is_array($presented['allowed_node_ids'])
                ? array_values(array_intersect($presented['allowed_node_ids'], $actorAllowedNodeIds))
                : $actorAllowedNodeIds;
        }
        $allowedNodes = null;
        if (is_array($presented['allowed_node_ids'])) {
            $allowedNodes = [];
            foreach ($presented['allowed_node_ids'] as $id) {
                $node = Node::getNodeById((int) $id);
                if ($node) {
                    $allowedNodes[] = [
                        'id' => (int) $node['id'],
                        'name' => (string) ($node['name'] ?? ''),
                        'location_id' => isset($node['location_id']) ? (int) $node['location_id'] : null,
                        'fqdn' => (string) ($node['fqdn'] ?? ''),
                    ];
                }
            }
        }
        $owner = !empty($presented['owner_id']) ? User::getUserById((int) $presented['owner_id']) : null;

        return ApiResponse::success([
            'backup' => $presented,
            'allowed_nodes' => $allowedNodes,
            'owner' => $owner ? [
                'id' => (int) $owner['id'],
                'uuid' => (string) $owner['uuid'],
                'username' => (string) ($owner['username'] ?? ''),
                'email' => (string) ($owner['email'] ?? ''),
            ] : null,
            'settings' => ServerFromBackupService::prefill($backup),
        ], 'Backup fetched successfully', 200);
    }

    #[OA\Get(
        path: '/api/admin/server-backups/{uuid}/download',
        summary: 'Download link for a backup',
        description: 'A short-lived download link, also for backups kept after their server was deleted.',
        tags: ['Admin - Server Backups'],
        parameters: [new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 200, description: 'Download link'),
            new OA\Response(response: 400, description: 'Not downloadable'),
            new OA\Response(response: 404, description: 'Backup not found'),
        ]
    )]
    public function download(Request $request, string $uuid): Response
    {
        $backup = Backup::getBackupByUuid(strtolower($uuid));
        if (!$backup) {
            return ApiResponse::error('Backup not found', 'BACKUP_NOT_FOUND', 404);
        }
        if (!$this->isBackupVisibleToActor($request, ServerFromBackupService::present($backup))) {
            return ApiResponse::error('Backup not found', 'BACKUP_NOT_FOUND', 404);
        }
        try {
            $url = ServerFromBackupService::downloadUrl($backup, (array) $request->attributes->get('user'));
        } catch (ServerFromBackupException $e) {
            return ApiResponse::error($e->getMessage(), $e->errorCode(), $e->status());
        } catch (\Throwable $e) {
            return ApiResponse::error('Failed to generate download URL: ' . $e->getMessage(), 'DOWNLOAD_URL_GENERATION_FAILED', 500);
        }

        return ApiResponse::success(['download_url' => $url], 'Download URL generated successfully', 200);
    }

    #[OA\Delete(
        path: '/api/admin/server-backups/{uuid}',
        summary: 'Delete a kept backup',
        description: 'Delete a backup kept after its server was deleted, on the node or in remote storage. Backups of existing servers are deleted from the server.',
        tags: ['Admin - Server Backups'],
        parameters: [new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 200, description: 'Deleted'),
            new OA\Response(response: 404, description: 'Backup not found'),
            new OA\Response(response: 422, description: 'Not a kept backup'),
            new OA\Response(response: 423, description: 'Locked'),
        ]
    )]
    public function delete(Request $request, string $uuid): Response
    {
        $backup = Backup::getBackupByUuid(strtolower($uuid));
        if (!$backup) {
            return ApiResponse::error('Backup not found', 'BACKUP_NOT_FOUND', 404);
        }
        if (!$this->isBackupVisibleToActor($request, ServerFromBackupService::present($backup))) {
            return ApiResponse::error('Backup not found', 'BACKUP_NOT_FOUND', 404);
        }
        try {
            ServerFromBackupService::deleteKept($backup);
        } catch (ServerFromBackupException $e) {
            return ApiResponse::error($e->getMessage(), $e->errorCode(), $e->status());
        }
        $admin = $request->attributes->get('user');
        Activity::createActivity([
            'user_uuid' => $admin['uuid'] ?? null,
            'name' => 'delete_kept_backup',
            'context' => 'Deleted kept backup ' . $backup['name'] . ' of ' . ($backup['source_server_name'] ?? $backup['source_server_uuid'] ?? 'a deleted server'),
            'ip_address' => CloudFlareRealIP::getRealIP(),
        ]);

        return ApiResponse::success([], 'Backup deleted successfully', 200);
    }

    #[OA\Get(
        path: '/api/admin/servers/{id}/keep-backups',
        summary: 'What keeping backups would do when deleting a server',
        description: 'Whether the node can keep local and PBS backups, and how many finished backups the server has on the node and in remote storage.',
        tags: ['Admin - Server Backups'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [
            new OA\Response(response: 200, description: 'Keep information'),
            new OA\Response(response: 404, description: 'Server not found'),
        ]
    )]
    public function keepInfo(Request $request, int $id): Response
    {
        $server = \App\Chat\Server::getServerById($id);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }

        return ApiResponse::success(ServerFromBackupService::keepInfo($server), 'Keep information fetched successfully', 200);
    }

    /**
     * A backup is visible only when its source/kept node is in the caller's
     * Wings scope. An unresolvable node is hidden for restricted actors.
     */
    private function isBackupVisibleToActor(Request $request, array $presented): bool
    {
        $allowedNodeIds = NodeVisibilityService::getEffectiveAllowedNodeIds($request->attributes->get('user'), 'wings');
        if ($allowedNodeIds === null) {
            return true;
        }

        $nodeId = isset($presented['node']['id']) ? (int) $presented['node']['id'] : 0;

        return $nodeId > 0 && in_array($nodeId, $allowedNodeIds, true);
    }
}
