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

use App\Chat\Activity;
use App\Helpers\ApiResponse;
use OpenApi\Attributes as OA;
use App\CloudFlare\CloudFlareRealIP;
use App\Services\NodeVisibilityService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use App\Services\Backup\BackupDeletionFailures;

/**
 * Backups whose deletion did not complete on the node or in remote storage.
 */
class BackupDeletionFailuresController
{
    #[OA\Get(
        path: '/api/admin/backups/failed-deletions',
        summary: 'List failed backup deletions',
        description: 'Backups whose deletion did not complete on the node or in remote storage, with server, node, last error, attempts and last try.',
        tags: ['Admin - Server Backups'],
        parameters: [
            new OA\Parameter(name: 'page', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'limit', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'search', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
        ],
        responses: [new OA\Response(response: 200, description: 'Failed deletions')]
    )]
    public function index(Request $request): Response
    {
        $page = max(1, (int) $request->query->get('page', 1));
        $limit = max(1, min(100, (int) $request->query->get('limit', 25)));
        $search = trim((string) $request->query->get('search', ''));
        $result = BackupDeletionFailures::list($this->allowedNodeIds($request), $page, $limit, mb_substr($search, 0, 100));

        return ApiResponse::success([
            'failed_deletions' => $result['items'],
            'pagination' => [
                'current_page' => $page,
                'per_page' => $limit,
                'total_records' => $result['total'],
                'total_pages' => max(1, (int) ceil($result['total'] / $limit)),
            ],
        ], 'Failed backup deletions fetched successfully', 200);
    }

    #[OA\Post(
        path: '/api/admin/backups/failed-deletions/retry-all',
        summary: 'Retry every failed backup deletion',
        description: 'Retries up to 200 failed deletions against the nodes and returns how many succeeded and failed.',
        tags: ['Admin - Server Backups'],
        responses: [new OA\Response(response: 200, description: 'Batch result')]
    )]
    public function retryAll(Request $request): Response
    {
        $result = BackupDeletionFailures::retryAll($this->allowedNodeIds($request));
        $this->audit($request, 'retry_failed_backup_deletions', 'Retried ' . $result['attempted'] . ' failed backup deletions: ' . $result['succeeded'] . ' deleted, ' . $result['failed'] . ' still failing');

        return ApiResponse::success($result, 'Retried failed backup deletions', 200);
    }

    #[OA\Post(
        path: '/api/admin/backups/failed-deletions/{uuid}/retry',
        summary: 'Retry one failed backup deletion',
        tags: ['Admin - Server Backups'],
        parameters: [new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [new OA\Response(response: 200, description: 'Result'), new OA\Response(response: 404, description: 'Not found')]
    )]
    public function retry(Request $request, string $uuid): Response
    {
        $backup = $this->findVisible($request, $uuid);
        if ($backup === null) {
            return ApiResponse::error('Failed deletion not found', 'FAILED_DELETION_NOT_FOUND', 404);
        }
        $outcome = BackupDeletionFailures::retry($backup);
        $this->audit($request, 'retry_failed_backup_deletion', 'Retried deleting backup ' . $backup['name'] . ($outcome['success'] ? ': deleted' : ': still failing'));

        return ApiResponse::success($outcome, $outcome['success'] ? 'Backup deleted' : 'Backup deletion failed again', 200);
    }

    #[OA\Post(
        path: '/api/admin/backups/failed-deletions/{uuid}/dismiss',
        summary: 'Dismiss a failed backup deletion',
        description: 'Removes the failed marker and keeps the backup.',
        tags: ['Admin - Server Backups'],
        parameters: [new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [new OA\Response(response: 200, description: 'Dismissed'), new OA\Response(response: 404, description: 'Not found')]
    )]
    public function dismiss(Request $request, string $uuid): Response
    {
        $backup = $this->findVisible($request, $uuid);
        if ($backup === null) {
            return ApiResponse::error('Failed deletion not found', 'FAILED_DELETION_NOT_FOUND', 404);
        }
        BackupDeletionFailures::clear((int) $backup['id']);
        $this->audit($request, 'dismiss_failed_backup_deletion', 'Dismissed failed deletion of backup ' . $backup['name']);

        return ApiResponse::success([], 'Failed deletion dismissed', 200);
    }

    /**
     * @return list<int>|null
     */
    private function allowedNodeIds(Request $request): ?array
    {
        return NodeVisibilityService::getEffectiveAllowedNodeIds($request->attributes->get('user'), 'wings');
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findVisible(Request $request, string $uuid): ?array
    {
        $backup = BackupDeletionFailures::findByUuid($uuid);
        if ($backup === null) {
            return null;
        }
        $allowed = $this->allowedNodeIds($request);
        if ($allowed === null) {
            return $backup;
        }
        $nodeId = (int) ($backup['node_id'] ?? 0);
        if (!empty($backup['server_id'])) {
            $server = \App\Chat\Server::getServerById((int) $backup['server_id']);
            $nodeId = (int) ($server['node_id'] ?? 0);
        }

        return $nodeId > 0 && in_array($nodeId, $allowed, true) ? $backup : null;
    }

    private function audit(Request $request, string $name, string $context): void
    {
        $admin = $request->attributes->get('user');
        Activity::createActivity([
            'user_uuid' => $admin['uuid'] ?? null,
            'name' => $name,
            'context' => $context,
            'ip_address' => CloudFlareRealIP::getRealIP(),
        ]);
    }
}
