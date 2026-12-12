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

namespace App\Controllers\Wings\Server;

use App\Chat\Node;
use App\Chat\Spell;
use App\Chat\Server;
use App\Helpers\ApiResponse;
use OpenApi\Attributes as OA;
use App\Plugins\Events\Events\WingsEvent;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

#[OA\Schema(
    schema: 'ServerInstallConfig',
    type: 'object',
    properties: [
        new OA\Property(property: 'container_image', type: 'string', description: 'Docker container image'),
        new OA\Property(property: 'entrypoint', type: 'string', description: 'Container entrypoint'),
        new OA\Property(property: 'script', type: 'string', description: 'Installation script'),
    ]
)]
#[OA\Schema(
    schema: 'ServerInstallCompletion',
    type: 'object',
    required: ['successful'],
    properties: [
        new OA\Property(property: 'successful', type: 'boolean', description: 'Whether installation was successful'),
        new OA\Property(property: 'reinstall', type: 'boolean', description: 'Whether this was a reinstall'),
    ]
)]
class WingsServerInstallController
{
    #[OA\Get(
        path: '/api/remote/servers/{uuid}/install',
        summary: 'Get server installation configuration',
        description: 'Retrieve server installation configuration including container image, entrypoint, and installation script. Requires Wings node token authentication (token ID and secret).',
        tags: ['Wings - Server'],
        parameters: [
            new OA\Parameter(
                name: 'uuid',
                in: 'path',
                description: 'Server UUID',
                required: true,
                schema: new OA\Schema(type: 'string', format: 'uuid')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Server installation configuration retrieved successfully',
                content: new OA\JsonContent(ref: '#/components/schemas/ServerInstallConfig')
            ),
            new OA\Response(response: 400, description: 'Bad request - Missing server UUID'),
            new OA\Response(response: 401, description: 'Unauthorized - Invalid Wings authentication'),
            new OA\Response(response: 403, description: 'Forbidden - Invalid Wings authentication'),
            new OA\Response(response: 404, description: 'Not found - Server, node, or spell not found'),
            new OA\Response(response: 500, description: 'Internal server error'),
        ]
    )]
    public function getServerInstall(Request $request, string $uuid): Response
    {
        // Get server by UUID
        $server = Server::getServerByUuid($uuid);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }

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

        // Get server info
        $server = Server::getServerByUuidAndNodeId($uuid, (int) $node['id']);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }

        // Get spell information
        $spell = Spell::getSpellById($server['spell_id']);
        if ($spell) {
            $spell = Spell::resolveConfiguration($spell);
        }
        if (!$spell) {
            return ApiResponse::error('Spell not found', 'SPELL_NOT_FOUND', 404);
        }

        // Get docker image from spell or server
        $containerImage = $server['image']; // Use server.image as fallback
        if (!empty($spell['copy_script_container'])) {
            $containerImage = $spell['copy_script_container'];
        } elseif (!empty($spell['script_container'])) {
            $containerImage = $spell['script_container'];
        } elseif (!empty($spell['docker_images'])) {
            $resolvedImage = Spell::resolveDefaultDockerImage($spell);
            if ($resolvedImage !== null) {
                $containerImage = $resolvedImage;
            }
        }

        // Get installation script from spell
        $script = '';
        if (!empty($spell['copy_script_install'])) {
            $script = $spell['copy_script_install'];
        } elseif (!empty($spell['script_install'])) {
            $script = $spell['script_install'];
        }

        // Get entrypoint from spell or use default
        $entrypoint = '/bin/bash';
        if (!empty($spell['copy_script_entry'])) {
            $entrypoint = $spell['copy_script_entry'];
        } elseif (!empty($spell['script_entry'])) {
            $entrypoint = $spell['script_entry'];
        }

        // Build the installation configuration
        $installConfig = [
            'container_image' => $containerImage,
            'entrypoint' => $entrypoint,
            'script' => $script,
        ];

        // Emit event
        global $eventManager;
        $eventManager->emit(
            WingsEvent::onWingsServerInstallRetrieved(),
            [
                'server_uuid' => $uuid,
                'server' => $server,
                'node' => $node,
                'spell' => $spell,
                'install_config' => $installConfig,
            ]
        );

        return ApiResponse::sendManualResponse($installConfig, 200);
    }

    #[OA\Post(
        path: '/api/remote/servers/{uuid}/install',
        summary: 'Report server installation completion',
        description: 'Report server installation completion status to update server installation state. Requires Wings node token authentication (token ID and secret).',
        tags: ['Wings - Server'],
        parameters: [
            new OA\Parameter(
                name: 'uuid',
                in: 'path',
                description: 'Server UUID',
                required: true,
                schema: new OA\Schema(type: 'string', format: 'uuid')
            ),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/ServerInstallCompletion')
        ),
        responses: [
            new OA\Response(
                response: 204,
                description: 'Installation completion reported successfully'
            ),
            new OA\Response(response: 400, description: 'Bad request - Missing server UUID, invalid JSON, or missing required field'),
            new OA\Response(response: 401, description: 'Unauthorized - Invalid Wings authentication'),
            new OA\Response(response: 403, description: 'Forbidden - Invalid Wings authentication'),
            new OA\Response(response: 404, description: 'Not found - Server, node, or spell not found'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to update installation status'),
        ]
    )]
    public function postServerInstall(Request $request, string $uuid): Response
    {
        // Get server by UUID
        $server = Server::getServerByUuid($uuid);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }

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

        // Get server info
        $server = Server::getServerByUuidAndNodeId($uuid, (int) $node['id']);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }

        // Get request content
        $content = json_decode($request->getContent(), true);

        if (!$content) {
            return ApiResponse::error('Invalid JSON payload', 'INVALID_JSON', 400);
        }

        // Validate required fields
        if (!isset($content['successful'])) {
            return ApiResponse::error('Missing required field: successful', 'MISSING_FIELD', 400);
        }

        $successful = (bool) $content['successful'];
        $reinstall = (bool) ($content['reinstall'] ?? false);

        // Update server installation status
        try {
            $installedAt = new \DateTimeImmutable();

            // A repeated install report must not end a backup restore that is still running.
            $backupRestoreRunning = \App\Chat\ServerBackupRestore::latestForServer(
                (int) $server['id'],
                [\App\Chat\ServerBackupRestore::STATUS_RUNNING]
            ) !== null;

            $status = self::resolvePostInstallStatus($server, $successful, $backupRestoreRunning);

            // Update server status and installed_at timestamp
            Server::updateServerInstallationStatus($server['id'], $status, $installedAt);

            // A server created from a backup gets its files restored now that the node set it up.
            try {
                \App\Services\Backup\ServerFromBackupService::onInstallCompleted(array_merge($server, ['status' => $status]), $node, $successful);
            } catch (\Throwable $e) {
                \App\App::getInstance(true)->getLogger()->error('Failed to start the backup restore for server ' . $uuid . ': ' . $e->getMessage());
            }

            // Emit event
            global $eventManager;
            $eventManager->emit(
                WingsEvent::onWingsServerInstallCompleted(),
                [
                    'server_uuid' => $uuid,
                    'server' => $server,
                    'node' => $node,
                    'successful' => $successful,
                    'reinstall' => $reinstall,
                    'status' => $status,
                    'installed_at' => $installedAt->format('Y-m-d H:i:s'),
                ]
            );

            return ApiResponse::sendManualResponse([], 204);
        } catch (\Exception $e) {
            return ApiResponse::error('Failed to update installation status', 'UPDATE_FAILED', 500);
        }
    }

    /**
     * @param array<string, mixed> $server
     */
    public static function resolvePostInstallStatus(array $server, bool $successful, bool $backupRestoreRunning = false): string
    {
        if ($backupRestoreRunning) {
            return (string) ($server['status'] ?? 'installed');
        }

        if (($server['status'] ?? '') === 'suspended') {
            return 'suspended';
        }

        return $successful ? 'installed' : Server::STATUS_INSTALL_FAILED;
    }
}
