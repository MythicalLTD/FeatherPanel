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

namespace App\Controllers\User\Backup;

use App\Chat\Node;
use App\Chat\Backup;
use App\Chat\Server;
use App\Chat\ServerActivity;
use App\Helpers\ApiResponse;
use OpenApi\Attributes as OA;
use App\Services\Storage\StorageException;
use Symfony\Component\HttpFoundation\Request;
use App\Services\Backup\BackupAdapterResolver;
use App\Services\Storage\BackupStorageService;
use Symfony\Component\HttpFoundation\Response;
use App\Services\Backup\ServerFromBackupService;
use App\Services\Backup\ServerFromBackupException;

/**
 * Backups the user kept when deleting one of their servers.
 */
#[OA\Tag(name: 'User - Kept Backups', description: 'Backups kept after their server was deleted')]
class KeptBackupsController
{
    #[OA\Get(
        path: '/api/user/kept-backups',
        summary: 'List kept backups',
        description: 'Backups the user kept when deleting their servers.',
        tags: ['User - Kept Backups'],
        responses: [new OA\Response(response: 200, description: 'Kept backups')]
    )]
    public function index(Request $request): Response
    {
        $user = $request->attributes->get('user');
        $backups = array_map(
            static fn (array $b): array => ServerFromBackupService::present($b),
            Backup::getKeptByOwner((int) ($user['id'] ?? 0))
        );

        return ApiResponse::success(['backups' => $backups], 'Kept backups fetched successfully', 200);
    }

    #[OA\Get(
        path: '/api/user/servers/{uuidShort}/keep-backups',
        summary: 'What keeping backups would do when deleting a server',
        description: 'Whether the node can keep local and PBS backups, and how many finished backups the server has on the node and in remote storage. Only for the server owner.',
        tags: ['User - Kept Backups'],
        parameters: [new OA\Parameter(name: 'uuidShort', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 200, description: 'Keep information'),
            new OA\Response(response: 404, description: 'Server not found'),
        ]
    )]
    public function keepInfo(Request $request, string $uuidShort): Response
    {
        $user = $request->attributes->get('user');
        $server = Server::getServerByUuidShort($uuidShort);
        if (!$server || (int) $server['owner_id'] !== (int) ($user['id'] ?? -1)) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }

        return ApiResponse::success(ServerFromBackupService::keepInfo($server), 'Keep information fetched successfully', 200);
    }

    #[OA\Get(
        path: '/api/user/kept-backups/{uuid}/targets',
        summary: 'Servers a kept backup can be restored onto',
        description: 'Your own servers that are not suspended and, for backups stored on a node, run on that node.',
        tags: ['User - Kept Backups'],
        parameters: [new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 200, description: 'Servers'),
            new OA\Response(response: 404, description: 'Backup not found'),
        ]
    )]
    public function targets(Request $request, string $uuid): Response
    {
        $backup = $this->ownKept($request, $uuid);
        if ($backup instanceof Response) {
            return $backup;
        }
        $user = $request->attributes->get('user');
        $allowed = ServerFromBackupService::allowedNodeIds($backup);
        $servers = [];
        foreach (Server::getServersByOwnerId((int) $user['id']) as $server) {
            if (($server['status'] ?? null) === 'suspended' || !empty($server['suspended'])) {
                continue;
            }
            if ($allowed !== null && !in_array((int) $server['node_id'], $allowed, true)) {
                continue;
            }
            $servers[] = [
                'uuid_short' => (string) $server['uuidShort'],
                'name' => (string) $server['name'],
            ];
        }
        usort($servers, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));

        return ApiResponse::success(['servers' => $servers], 'Servers fetched successfully', 200);
    }

    #[OA\Get(
        path: '/api/user/kept-backups/{uuid}/download',
        summary: 'Download a kept backup',
        tags: ['User - Kept Backups'],
        parameters: [new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 200, description: 'Download link'),
            new OA\Response(response: 404, description: 'Backup not found'),
        ]
    )]
    public function download(Request $request, string $uuid): Response
    {
        $backup = $this->ownKept($request, $uuid);
        if ($backup instanceof Response) {
            return $backup;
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
        path: '/api/user/kept-backups/{uuid}',
        summary: 'Delete a kept backup',
        tags: ['User - Kept Backups'],
        parameters: [new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 200, description: 'Deleted'),
            new OA\Response(response: 404, description: 'Backup not found'),
        ]
    )]
    public function delete(Request $request, string $uuid): Response
    {
        $backup = $this->ownKept($request, $uuid);
        if ($backup instanceof Response) {
            return $backup;
        }
        try {
            ServerFromBackupService::deleteKept($backup);
        } catch (ServerFromBackupException $e) {
            return ApiResponse::error($e->getMessage(), $e->errorCode(), $e->status());
        }

        return ApiResponse::success([], 'Backup deleted successfully', 200);
    }

    #[OA\Post(
        path: '/api/user/kept-backups/{uuid}/restore',
        summary: 'Restore a kept backup onto one of your servers',
        description: 'Replaces the files of a server you own with the kept backup. Backups stored on a node can only be restored onto a server on the same node.',
        tags: ['User - Kept Backups'],
        parameters: [new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(properties: [
            new OA\Property(property: 'server', type: 'string', description: 'Short UUID of the target server'),
            new OA\Property(property: 'truncate_directory', type: 'boolean', description: 'Delete the server files first'),
        ])),
        responses: [
            new OA\Response(response: 202, description: 'Restore started'),
            new OA\Response(response: 404, description: 'Backup or server not found'),
            new OA\Response(response: 422, description: 'Backup cannot be restored onto that server'),
        ]
    )]
    public function restore(Request $request, string $uuid): Response
    {
        $backup = $this->ownKept($request, $uuid);
        if ($backup instanceof Response) {
            return $backup;
        }
        $user = $request->attributes->get('user');
        $body = json_decode($request->getContent(), true);
        if (!is_array($body) || !isset($body['server']) || !is_string($body['server']) || $body['server'] === '') {
            return ApiResponse::error('Missing target server', 'MISSING_SERVER', 400);
        }
        $server = Server::getServerByUuidShort($body['server']) ?? Server::getServerByUuid($body['server']);
        // Only the owner can replace a server's files with a backup of another server.
        if (!$server || (int) $server['owner_id'] !== (int) $user['id']) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }
        if (($server['status'] ?? null) === 'suspended' || !empty($server['suspended'])) {
            return ApiResponse::error('The server is suspended', 'SERVER_SUSPENDED', 423);
        }
        try {
            ServerFromBackupService::validateForNode((string) $backup['uuid'], (int) $server['node_id']);
        } catch (ServerFromBackupException $e) {
            return ApiResponse::error($e->getMessage(), $e->errorCode(), $e->status());
        }
        $node = Node::getNodeById((int) $server['node_id']);
        if (!$node) {
            return ApiResponse::error('Node not found', 'NODE_NOT_FOUND', 404);
        }
        $source = ServerFromBackupService::sourceServerFor($backup);
        $downloadUrl = null;
        $headers = [];
        if (BackupStorageService::isRemote($backup)) {
            try {
                $src = BackupStorageService::restoreSource($backup, (array) $source);
                $downloadUrl = $src['download_url'];
                $headers = $src['headers'];
            } catch (StorageException $e) {
                return ApiResponse::error($e->getMessage(), $e->errorCode(), $e->status());
            } catch (\Throwable $e) {
                return ApiResponse::error('Failed to prepare backup download: ' . $e->getMessage(), 'BACKUP_PRESIGN_FAILED', 502);
            }
        }
        $truncate = (bool) ($body['truncate_directory'] ?? false);
        // Recorded first, so the Wings report for this restore is matched to this server.
        ServerFromBackupService::recordRunningRestore((int) $server['id'], $backup, (int) $user['id']);
        try {
            $wings = ServerFromBackupService::wingsFor($node);
            $response = $wings->getServer()->restoreBackup(
                (string) $server['uuid'],
                (string) $backup['uuid'],
                BackupAdapterResolver::toDaemonAdapter(ServerFromBackupService::adapterOf($backup), $wings),
                $truncate,
                $downloadUrl,
                $headers,
                (string) ($source['uuid'] ?? '')
            );
        } catch (\Throwable $e) {
            ServerFromBackupService::dropRunningRestore((int) $server['id'], (string) $backup['uuid'], 'Could not reach Wings');

            return ApiResponse::error('Failed to initiate restore on Wings: ' . $e->getMessage(), 'FAILED_TO_INITIATE_RESTORE_ON_WINGS', 500);
        }
        if (!$response->isSuccessful()) {
            ServerFromBackupService::dropRunningRestore((int) $server['id'], (string) $backup['uuid'], 'Wings refused the restore');
            $status = $response->getStatusCode() === 409 ? 409 : 502;

            return ApiResponse::error('Failed to initiate restore on Wings: ' . $response->getError(), 'WINGS_ERROR', $status);
        }
        ServerActivity::createActivity([
            'server_id' => (int) $server['id'],
            'node_id' => (int) $server['node_id'],
            'user_id' => (int) $user['id'],
            'ip' => $user['last_ip'] ?? null,
            'event' => 'backup_restored',
            'metadata' => json_encode([
                'backup_uuid' => $backup['uuid'],
                'source_server_uuid' => $source['uuid'] ?? null,
                'kept_backup' => true,
                'truncate_directory' => $truncate,
            ]),
        ]);

        return ApiResponse::success(null, 'Backup restoration initiated successfully', 202);
    }

    /**
     * @return array<string, mixed>|Response
     */
    private function ownKept(Request $request, string $uuid): array | Response
    {
        $user = $request->attributes->get('user');
        $backup = Backup::getBackupByUuid(strtolower($uuid));
        if (!$backup || !ServerFromBackupService::isKept($backup) || (int) ($backup['owner_id'] ?? 0) !== (int) ($user['id'] ?? -1)) {
            return ApiResponse::error('Backup not found', 'BACKUP_NOT_FOUND', 404);
        }

        return $backup;
    }
}
