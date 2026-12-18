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

namespace App\Controllers\Wings\Backup;

use App\App;
use App\Chat\Node;
use App\Chat\Backup;
use App\Chat\Server;
use App\Helpers\ApiResponse;
use OpenApi\Attributes as OA;
use App\Plugins\Events\Events\WingsEvent;
use App\Services\Storage\StorageException;
use App\Services\Webhooks\WebhookPayloads;
use App\Services\Webhooks\WebhookDispatcher;
use App\Services\Notifications\InboxNotifier;
use Symfony\Component\HttpFoundation\Request;
use App\Services\Storage\BackupStorageService;
use Symfony\Component\HttpFoundation\Response;

#[OA\Schema(
    schema: 'BackupUploadInfo',
    type: 'object',
    properties: [
        new OA\Property(property: 'parts', type: 'array', items: new OA\Items(type: 'string'), description: 'Array of upload URLs for each part'),
        new OA\Property(property: 'part_size', type: 'integer', description: 'Size of each part in bytes'),
        new OA\Property(property: 'max_concurrent_uploads', type: 'integer', description: 'How many parts Wings may upload in parallel'),
    ]
)]
#[OA\Schema(
    schema: 'BackupCompletion',
    type: 'object',
    required: ['successful'],
    properties: [
        new OA\Property(property: 'checksum', type: 'string', description: 'Backup file checksum, required on success', nullable: true),
        new OA\Property(property: 'checksum_type', type: 'string', description: 'Type of checksum algorithm, required on success', nullable: true),
        new OA\Property(property: 'size', type: 'integer', description: 'Backup file size in bytes, required on success', nullable: true),
        new OA\Property(property: 'successful', type: 'boolean', description: 'Whether backup was successful'),
        new OA\Property(property: 'upload_id', type: 'string', description: 'Upload ID for multipart uploads'),
    ]
)]
#[OA\Schema(
    schema: 'BackupRestoration',
    type: 'object',
    required: ['successful'],
    properties: [
        new OA\Property(property: 'successful', type: 'boolean', description: 'Whether restoration was successful'),
    ]
)]
class WingsBackupController
{
    #[OA\Get(
        path: '/api/remote/backups/{backupUuid}',
        summary: 'Get backup upload information',
        description: 'Get presigned upload URLs for S3/remote backup storage. Returns multipart upload URLs for large backup files. Requires Wings node token authentication (token ID and secret).',
        tags: ['Wings - Backup'],
        parameters: [
            new OA\Parameter(
                name: 'backupUuid',
                in: 'path',
                description: 'Backup UUID',
                required: true,
                schema: new OA\Schema(type: 'string', format: 'uuid')
            ),
            new OA\Parameter(
                name: 'size',
                in: 'query',
                description: 'Backup file size in bytes',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Backup upload information retrieved successfully',
                content: new OA\JsonContent(ref: '#/components/schemas/BackupUploadInfo')
            ),
            new OA\Response(response: 400, description: 'Bad request - Missing backup UUID or invalid size parameter'),
            new OA\Response(response: 401, description: 'Unauthorized - Invalid Wings authentication'),
            new OA\Response(response: 403, description: 'Forbidden - Invalid Wings authentication'),
            new OA\Response(response: 404, description: 'Not found - Backup, server, or node not found'),
            new OA\Response(response: 500, description: 'Internal server error'),
        ]
    )]
    public function getBackupUploadInfo(Request $request, string $backupUuid): Response
    {
        // Get Wings authentication attributes from request
        $tokenId = $request->attributes->get('wings_token_id');
        $tokenSecret = $request->attributes->get('wings_token_secret');

        if (!$tokenId || !$tokenSecret) {
            return ApiResponse::error('Invalid Wings authentication', 'INVALID_WINGS_AUTH', 403);
        }

        // Get node info
        $node = Node::getNodeByWingsAuth($tokenId, $tokenSecret);
        if (!$node) {
            return ApiResponse::error('Invalid Wings authentication', 'INVALID_WINGS_AUTH', 403);
        }

        // Get backup info
        $backup = Backup::getBackupByUuid($backupUuid);
        if (!$backup) {
            return ApiResponse::error('Backup not found', 'BACKUP_NOT_FOUND', 404);
        }

        // Get server info to verify it belongs to this node
        $server = Server::getServerById($backup['server_id']);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }

        if ($server['node_id'] != $node['id']) {
            return ApiResponse::error('Server not found on this node', 'SERVER_NOT_FOUND', 404);
        }

        // Get size from query parameter
        $sizeRaw = $request->query->get('size');
        if (!self::isValidUploadSize($sizeRaw)) {
            return ApiResponse::error('Invalid size parameter', 'INVALID_SIZE_PARAMETER', 400);
        }

        $size = (int) $sizeRaw;
        if (!BackupStorageService::isRemote($backup)) {
            return ApiResponse::error('This backup is not stored on remote object storage', 'BACKUP_NOT_REMOTE', 400);
        }

        try {
            $info = BackupStorageService::uploadInfo($backup, $server, $size);
        } catch (StorageException $e) {
            return ApiResponse::error($e->getMessage(), $e->errorCode(), $e->status());
        } catch (\Throwable $e) {
            App::getInstance(true)->getLogger()->error('Backup upload presign failed for ' . $backupUuid . ': ' . $e->getMessage());

            return ApiResponse::error('Failed to prepare remote backup upload: ' . $e->getMessage(), 'BACKUP_PRESIGN_FAILED', 502);
        }
        $parts = $info['parts'] ?? [];
        $partSize = $info['part_size'] ?? ($info['chunk_size'] ?? 0);

        // Emit event
        global $eventManager;
        $eventManager->emit(
            WingsEvent::onWingsBackupUploadInfoRetrieved(),
            [
                'backup_uuid' => $backupUuid,
                'backup' => $backup,
                'server' => $server,
                'node' => $node,
                'upload_info' => [
                    'adapter' => $info['adapter'] ?? 's3',
                    'parts' => $parts,
                    'part_size' => $partSize,
                    'total_size' => $size,
                ],
            ]
        );

        return ApiResponse::success($info);
    }

    #[OA\Post(
        path: '/api/remote/backups/{backupUuid}',
        summary: 'Report backup completion',
        description: 'Report backup completion and metadata to update backup record with checksum, size, and success status. Requires Wings node token authentication (token ID and secret).',
        tags: ['Wings - Backup'],
        parameters: [
            new OA\Parameter(
                name: 'backupUuid',
                in: 'path',
                description: 'Backup UUID',
                required: true,
                schema: new OA\Schema(type: 'string', format: 'uuid')
            ),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/BackupCompletion')
        ),
        responses: [
            new OA\Response(
                response: 204,
                description: 'Backup completion reported successfully'
            ),
            new OA\Response(response: 400, description: 'Bad request - Missing backup UUID, invalid request body, or missing required fields'),
            new OA\Response(response: 401, description: 'Unauthorized - Invalid Wings authentication'),
            new OA\Response(response: 403, description: 'Forbidden - Invalid Wings authentication'),
            new OA\Response(response: 404, description: 'Not found - Backup, server, or node not found'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to update backup'),
        ]
    )]
    public function reportBackupCompletion(Request $request, string $backupUuid): Response
    {
        // Get Wings authentication attributes from request
        $tokenId = $request->attributes->get('wings_token_id');
        $tokenSecret = $request->attributes->get('wings_token_secret');

        if (!$tokenId || !$tokenSecret) {
            return ApiResponse::error('Invalid Wings authentication', 'INVALID_WINGS_AUTH', 403);
        }

        // Get node info
        $node = Node::getNodeByWingsAuth($tokenId, $tokenSecret);
        if (!$node) {
            return ApiResponse::error('Invalid Wings authentication', 'INVALID_WINGS_AUTH', 403);
        }

        // Get backup info
        $backup = Backup::getBackupByUuid($backupUuid);
        if (!$backup) {
            return ApiResponse::error('Backup not found', 'BACKUP_NOT_FOUND', 404);
        }

        // Get server info to verify it belongs to this node
        $server = Server::getServerById($backup['server_id']);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }

        if ($server['node_id'] != $node['id']) {
            return ApiResponse::error('Server not found on this node', 'SERVER_NOT_FOUND', 404);
        }

        // Parse request body
        $body = json_decode($request->getContent(), true);
        if (!$body) {
            return ApiResponse::error('Invalid request body', 'INVALID_REQUEST_BODY', 400);
        }

        $updateData = \App\Services\Backup\BackupCompletionPayload::parse($body);
        if ($updateData === null) {
            return ApiResponse::error('Invalid backup completion payload', 'INVALID_REQUEST_BODY', 400);
        }

        // Remote (S3) backups: complete or abort the multipart upload before marking the backup.
        if (BackupStorageService::isRemote($backup) && empty($backup['completed_at'])) {
            try {
                BackupStorageService::finalize($backup, $server, $body);
            } catch (\Throwable $e) {
                App::getInstance(true)->getLogger()->error('Finalizing remote backup ' . $backupUuid . ' failed: ' . $e->getMessage());
                $updateData['is_successful'] = 0;
                unset($updateData['checksum'], $updateData['bytes']);
            }
        }

        // Update the backup
        if (!Backup::updateBackup($backup['id'], $updateData)) {
            return ApiResponse::error('Failed to update backup', 'UPDATE_FAILED', 500);
        }

        // Only the first report notifies; Wings may retry the callback.
        if (empty($backup['completed_at'])) {
            InboxNotifier::backupFinished($backup, $server, (int) ($updateData['is_successful'] ?? 0) === 1);
            $successful = (int) ($updateData['is_successful'] ?? 0) === 1;
            WebhookDispatcher::dispatch($successful ? 'backup.completed' : 'backup.failed', static fn (): array => WebhookPayloads::backup(array_merge($backup, $updateData), $server));
        }

        // Emit event
        global $eventManager;
        $eventManager->emit(
            WingsEvent::onWingsBackupCompletionReported(),
            [
                'backup_uuid' => $backupUuid,
                'backup' => $backup,
                'server' => $server,
                'node' => $node,
                'completion_data' => $updateData,
            ]
        );

        return ApiResponse::success(null, 'Backup completion reported successfully', 204);
    }

    #[OA\Post(
        path: '/api/remote/backups/{backupUuid}/restore',
        summary: 'Report backup restoration completion',
        description: 'Report backup restoration completion status to log restoration activities. Requires Wings node token authentication (token ID and secret).',
        tags: ['Wings - Backup'],
        parameters: [
            new OA\Parameter(
                name: 'backupUuid',
                in: 'path',
                description: 'Backup UUID',
                required: true,
                schema: new OA\Schema(type: 'string', format: 'uuid')
            ),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/BackupRestoration')
        ),
        responses: [
            new OA\Response(
                response: 204,
                description: 'Backup restoration completion reported successfully'
            ),
            new OA\Response(response: 400, description: 'Bad request - Missing backup UUID, invalid request body, or missing required field'),
            new OA\Response(response: 401, description: 'Unauthorized - Invalid Wings authentication'),
            new OA\Response(response: 403, description: 'Forbidden - Invalid Wings authentication'),
            new OA\Response(response: 404, description: 'Not found - Backup, server, or node not found'),
            new OA\Response(response: 500, description: 'Internal server error'),
        ]
    )]
    public function reportBackupRestoration(Request $request, string $backupUuid): Response
    {
        // Get Wings authentication attributes from request
        $tokenId = $request->attributes->get('wings_token_id');
        $tokenSecret = $request->attributes->get('wings_token_secret');

        if (!$tokenId || !$tokenSecret) {
            return ApiResponse::error('Invalid Wings authentication', 'INVALID_WINGS_AUTH', 403);
        }

        // Get node info
        $node = Node::getNodeByWingsAuth($tokenId, $tokenSecret);
        if (!$node) {
            return ApiResponse::error('Invalid Wings authentication', 'INVALID_WINGS_AUTH', 403);
        }

        // Parse request body
        $body = json_decode($request->getContent(), true);
        if (!$body) {
            return ApiResponse::error('Invalid request body', 'INVALID_REQUEST_BODY', 400);
        }

        // Validate required fields
        if (!isset($body['successful'])) {
            return ApiResponse::error('Missing required field: successful', 'MISSING_REQUIRED_FIELD', 400);
        }

        // A restore the panel recorded (a server created from a backup, or a kept backup restored
        // onto another server) is matched by that record, so it still finishes when the backup was
        // deleted in the meantime.
        try {
            $server = \App\Services\Backup\ServerFromBackupService::onRestoreReported($node, $backupUuid, $body);
        } catch (\App\Services\Backup\ServerFromBackupException $e) {
            return ApiResponse::error($e->getMessage(), $e->errorCode(), $e->status());
        }

        $backup = Backup::getBackupByUuid($backupUuid);
        if ($server === null) {
            // An ordinary restore of a server's own backup.
            if (!$backup) {
                return ApiResponse::error('Backup not found', 'BACKUP_NOT_FOUND', 404);
            }
            $server = !empty($backup['server_id']) ? Server::getServerById((int) $backup['server_id']) : null;
            if (!$server) {
                return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
            }

            if ($server['node_id'] != $node['id']) {
                return ApiResponse::error('Server not found on this node', 'SERVER_NOT_FOUND', 404);
            }

            // A report for another server is only accepted when the panel recorded that restore.
            $reportedUuid = self::normalizeReportedServerUuid($body['server_uuid'] ?? null);
            if ($reportedUuid !== '' && $reportedUuid !== strtolower((string) $server['uuid'])) {
                return ApiResponse::error('Server not found on this node', 'SERVER_NOT_FOUND', 404);
            }
        }
        $backup ??= ['uuid' => $backupUuid];

        // Log the restoration completion
        // In a real implementation, you might want to update the backup record
        // or create a restoration log entry

        // Emit event
        global $eventManager;
        $eventManager->emit(
            WingsEvent::onWingsBackupRestorationReported(),
            [
                'backup_uuid' => $backupUuid,
                'backup' => $backup,
                'server' => $server,
                'node' => $node,
                'restoration_data' => $body,
            ]
        );

        return ApiResponse::success(null, 'Backup restoration reported successfully', 204);
    }

    public static function isValidUploadSize(mixed $size): bool
    {
        if ($size === null || $size === '' || !is_numeric($size)) {
            return false;
        }

        return (int) $size >= 0;
    }

    public static function normalizeReportedServerUuid(mixed $value): string
    {
        return is_string($value) ? strtolower(trim($value)) : '';
    }
}
