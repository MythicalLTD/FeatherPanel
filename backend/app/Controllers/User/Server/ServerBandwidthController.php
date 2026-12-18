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
use App\Chat\Server;
use App\Helpers\ApiResponse;
use OpenApi\Attributes as OA;
use App\Config\ConfigInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use App\Services\Bandwidth\ServerBandwidthReport;

/**
 * Network traffic of one server per UTC day, the current quota period and the speed limit.
 */
class ServerBandwidthController
{
    #[OA\Get(
        path: '/api/user/servers/{uuidShort}/bandwidth',
        summary: 'Server bandwidth usage',
        description: 'Network traffic per UTC day (bytes received and sent by the server), the traffic of the current quota period against the quota, and the speed limit.',
        tags: ['User - Servers'],
        parameters: [
            new OA\Parameter(name: 'uuidShort', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'days', in: 'query', required: false, schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 90, default: 30)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Bandwidth retrieved'),
            new OA\Response(response: 403, description: 'Bandwidth statistics are disabled'),
            new OA\Response(response: 404, description: 'Server not found'),
        ]
    )]
    public function show(Request $request, string $uuidShort): Response
    {
        if (App::getInstance(true)->getConfig()->getSetting(ConfigInterface::SERVER_BANDWIDTH_ENABLED, 'true') !== 'true') {
            return ApiResponse::error('Bandwidth statistics are disabled', 'BANDWIDTH_DISABLED', 403);
        }
        $server = Server::getServerByUuidShort($uuidShort);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }

        $report = ServerBandwidthReport::build($server, (int) $request->query->get('days', '30'));

        return ApiResponse::success($report, 'Bandwidth retrieved', 200);
    }
}
