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

use App\Chat\Server;
use App\SubuserPermissions;
use App\Helpers\ApiResponse;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The notice an admin can leave on servers when their spell is updated or rolled back.
 */
class ServerSpellNoticeController
{
    use CheckSubuserPermissionsTrait;

    #[OA\Get(
        path: '/api/user/servers/{uuidShort}/spell-notice',
        summary: 'Notice about a recent change to this server\'s spell',
        tags: ['User - Servers'],
        parameters: [new OA\Parameter(name: 'uuidShort', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [new OA\Response(response: 200, description: 'Notice or null')]
    )]
    public function show(Request $request, string $uuidShort): Response
    {
        $server = Server::getServerByUuidShort($uuidShort);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }
        if ($denied = $this->checkPermission($request, $server, SubuserPermissions::STARTUP_READ)) {
            return $denied;
        }

        return ApiResponse::success(['notice' => self::decode($server['spell_change_notice'] ?? null)], 'Spell notice retrieved', 200);
    }

    #[OA\Delete(
        path: '/api/user/servers/{uuidShort}/spell-notice',
        summary: 'Dismiss the spell change notice',
        tags: ['User - Servers'],
        parameters: [new OA\Parameter(name: 'uuidShort', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [new OA\Response(response: 200, description: 'Dismissed')]
    )]
    public function dismiss(Request $request, string $uuidShort): Response
    {
        $server = Server::getServerByUuidShort($uuidShort);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }
        if ($denied = $this->checkPermission($request, $server, SubuserPermissions::STARTUP_READ)) {
            return $denied;
        }
        if (!Server::updateServerById((int) $server['id'], ['spell_change_notice' => null])) {
            return ApiResponse::error('Failed to dismiss the notice', 'UPDATE_FAILED', 500);
        }

        return ApiResponse::success(['notice' => null], 'Spell notice dismissed', 200);
    }

    /**
     * @return array{revision: int|null, version: string|null, summary: string, at: string|null}|null
     */
    private static function decode(mixed $value): ?array
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        $decoded = json_decode($value, true);
        if (!is_array($decoded)) {
            return null;
        }

        return [
            'revision' => isset($decoded['revision']) ? (int) $decoded['revision'] : null,
            'version' => is_string($decoded['version'] ?? null) ? $decoded['version'] : null,
            'summary' => is_string($decoded['summary'] ?? null) ? $decoded['summary'] : '',
            'at' => is_string($decoded['at'] ?? null) ? $decoded['at'] : null,
        ];
    }
}
