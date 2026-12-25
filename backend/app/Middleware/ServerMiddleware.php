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

namespace App\Middleware;

use App\App;
use App\Chat\Server;
use App\Helpers\TimeHelper;
use App\Helpers\ApiResponse;
use App\Helpers\ServerGateway;
use App\Helpers\SubuserPermissionChecker;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

class ServerMiddleware implements MiddlewareInterface
{
    public function handle(Request $request, callable $next): Response
    {
        $user = $request->attributes->get('user');

        unset($user['password'], $user['remember_token']);

        if (!$user) {
            return ApiResponse::error('User not authenticated', 'NOT_AUTHENTICATED', 401, []);
        }

        // Resolve server UUID from route attributes
        $serverUuid = null;
        $serverParamName = $request->attributes->get('server');
        if ($serverParamName && $request->attributes->has($serverParamName)) {
            $serverUuid = (string) $request->attributes->get($serverParamName);
        }
        if (!$serverUuid) {
            $serverUuid = (string) ($request->attributes->get('uuidShort') ?? $request->query->get('uuidShort'));
        }

        if (!$serverUuid) {
            $context = [
                'attributes' => $request->attributes->all(),
                'query' => $request->query->all(),
                'serverParamName' => $serverParamName,
                'path' => $request->getPathInfo(),
            ];
            App::getInstance(true)->getLogger()->error('SERVER_UUID_MISSING: Attributes dump: ' . json_encode($context));

            return ApiResponse::error('Server UUID not provided', 'SERVER_UUID_MISSING', 400, []);
        }

        // Get the server details first
        $server = $this->getServerByUuid($serverUuid);

        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404, []);
        }

        // Owner, subuser, or admin server permissions (checked once inside ServerGateway)
        if (!$this->userCanAccessServer($user, $server)) {
            return ApiResponse::error('Access denied: Server not accessible by user', 'ACCESS_DENIED', 403, []);
        }

        if (isset($server['suspended']) && $server['suspended'] == 1) {
            return ApiResponse::error('Sorry, but you can\'t access servers while they are suspended.', 'SERVER_SUSPENDED', 403, [
                'name' => $server['name'] ?? null,
                'reason' => $server['suspension_reason'] ?? null,
                'suspended_at' => TimeHelper::toIso8601($server['suspended_at'] ?? null),
                'expires_at' => TimeHelper::toIso8601($server['suspension_expires_at'] ?? null),
            ]);
        }

        $requiredPermission = $request->attributes->get('subuser_permission');
        if (is_string($requiredPermission) && $requiredPermission !== '') {
            if (!SubuserPermissionChecker::hasPermission((int) ($user['id'] ?? 0), (int) ($server['id'] ?? 0), $requiredPermission)) {
                return ApiResponse::error('You do not have permission to perform this action', 'PERMISSION_DENIED', 403, []);
            }
        }

        $request->attributes->set('resolved_server', $server);

        return $next($request);
    }

    /**
     * Get the authenticated user from the request (if available).
     */
    public static function getCurrentUser(Request $request): ?array
    {
        return $request->attributes->get('user');
    }

    /**
     * Get the server UUID from the request (if available).
     */
    public static function getServerUuid(Request $request): ?string
    {
        return $request->attributes->get('server') ?? $request->query->get('uuidShort');
    }

    /**
     * Get server by UUID.
     */
    private function getServerByUuid(string $serverUuid): ?array
    {
        try {
            return $this->getServerByShortUuid($serverUuid);
        } catch (\Exception $e) {
            App::getInstance(true)->getLogger()->warning('Error getting server by UUID: ' . $e->getMessage());

            return null;
        }
    }

    /**
     * Check if the user can access the specified server (owner or subuser).
     */
    private function userCanAccessServer(array $user, array $server): bool
    {
        try {
            // Pass already-loaded rows to avoid duplicate user/server queries
            return ServerGateway::canUserAccessServer($user['uuid'], $server['uuid'], $user, $server);
        } catch (\Exception $e) {
            // Log the error but deny access for security
            App::getInstance(true)->getLogger()->error('Error checking server access: ' . $e->getMessage());

            return false;
        }
    }

    private function getServerByShortUuid(string $serverUuid): ?array
    {
        return Server::getServerByUuidShort($serverUuid);
    }
}
