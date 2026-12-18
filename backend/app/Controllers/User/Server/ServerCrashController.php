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
use App\Chat\Node;
use App\Chat\Server;
use App\SubuserPermissions;
use App\Chat\ServerActivity;
use App\Helpers\ApiResponse;
use App\Helpers\FeatureFlags;
use App\Services\Wings\Wings;
use OpenApi\Attributes as OA;
use App\Chat\ServerCrashHistory;
use App\Services\Server\CrashPolicy;
use App\Services\Server\ServerCrashRecorder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Crash detection for one server: the console lines from just before the last crash
 * and the opt-out auto restart toggle (sent to Wings as crash_detection_enabled).
 */
class ServerCrashController
{
    use CheckSubuserPermissionsTrait;

    #[OA\Get(
        path: '/api/user/servers/{uuidShort}/crash',
        summary: 'Last crash and auto restart setting',
        tags: ['User - Servers'],
        parameters: [new OA\Parameter(name: 'uuidShort', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [new OA\Response(response: 200, description: 'Crash info')]
    )]
    public function show(Request $request, string $uuidShort): Response
    {
        $server = Server::getServerByUuidShort($uuidShort);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }
        if ($denied = $this->checkPermission($request, $server, SubuserPermissions::CONTROL_CONSOLE)) {
            return $denied;
        }

        return ApiResponse::success(self::payload($server), 'Crash info retrieved', 200);
    }

    #[OA\Put(
        path: '/api/user/servers/{uuidShort}/crash/auto-restart',
        summary: 'Turn automatic restart after a crash on or off',
        tags: ['User - Servers'],
        parameters: [new OA\Parameter(name: 'uuidShort', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        requestBody: new OA\RequestBody(content: new OA\JsonContent(properties: [new OA\Property(property: 'enabled', type: 'boolean')])),
        responses: [new OA\Response(response: 200, description: 'Updated')]
    )]
    public function setAutoRestart(Request $request, string $uuidShort): Response
    {
        $server = Server::getServerByUuidShort($uuidShort);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }
        if ($denied = $this->checkPermission($request, $server, SubuserPermissions::CONTROL_RESTART)) {
            return $denied;
        }
        $body = json_decode($request->getContent(), true);
        if (!is_array($body) || !is_bool($body['enabled'] ?? null)) {
            return ApiResponse::error('enabled must be true or false', 'INVALID_AUTO_RESTART', 400);
        }
        $enabled = $body['enabled'];
        if (!Server::updateServerById((int) $server['id'], ['crash_auto_restart' => $enabled ? 1 : 0])) {
            return ApiResponse::error('Failed to update the server', 'UPDATE_FAILED', 500);
        }

        // Wings reads the setting from the server configuration: sync so it applies now.
        $synced = self::syncWings($server);

        $user = $request->attributes->get('user');
        ServerActivity::createActivity([
            'server_id' => $server['id'],
            'node_id' => $server['node_id'],
            'user_id' => $user['id'] ?? null,
            'ip' => $user['last_ip'] ?? null,
            'event' => $enabled ? 'server:crash_auto_restart.enabled' : 'server:crash_auto_restart.disabled',
            'metadata' => json_encode(['synced' => $synced]),
        ]);

        $server['crash_auto_restart'] = $enabled ? 1 : 0;

        return ApiResponse::success(self::payload($server) + ['synced' => $synced], 'Auto restart updated', 200);
    }

    #[OA\Delete(
        path: '/api/user/servers/{uuidShort}/crash',
        summary: 'Dismiss the last crash',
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
        if ($denied = $this->checkPermission($request, $server, SubuserPermissions::CONTROL_CONSOLE)) {
            return $denied;
        }
        Server::updateServerById((int) $server['id'], ['last_crash_at' => null, 'last_crash_log' => null]);
        $server['last_crash_at'] = null;
        $server['last_crash_log'] = null;

        return ApiResponse::success(self::payload($server), 'Crash dismissed', 200);
    }

    #[OA\Get(
        path: '/api/user/servers/{uuidShort}/crashes',
        summary: 'Crash history of a server',
        tags: ['User - Servers'],
        parameters: [
            new OA\Parameter(name: 'uuidShort', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'page', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'per_page', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [new OA\Response(response: 200, description: 'Crash history and stats')]
    )]
    public function history(Request $request, string $uuidShort): Response
    {
        $disabled = FeatureFlags::check(FeatureFlags::CRASH_HISTORY);
        if ($disabled !== null) {
            return $disabled;
        }

        $server = Server::getServerByUuidShort($uuidShort);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }
        if ($denied = $this->checkPermission($request, $server, SubuserPermissions::CONTROL_CONSOLE)) {
            return $denied;
        }
        $page = max(1, (int) $request->query->get('page', 1));
        $perPage = max(1, min(100, (int) $request->query->get('per_page', 20)));
        $list = ServerCrashHistory::listForServer((int) $server['id'], $page, $perPage);

        return ApiResponse::success([
            'crashes' => $list['items'],
            'pagination' => [
                'current_page' => $page,
                'per_page' => $perPage,
                'total' => $list['total'],
                'total_pages' => max(1, (int) ceil($list['total'] / $perPage)),
            ],
            'stats' => ServerCrashHistory::stats((int) $server['id']),
            'keep' => ServerCrashHistory::KEEP,
        ], 'Crash history retrieved', 200);
    }

    #[OA\Get(
        path: '/api/user/servers/{uuidShort}/crashes/{id}',
        summary: 'One crash with its console lines',
        tags: ['User - Servers'],
        parameters: [
            new OA\Parameter(name: 'uuidShort', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [new OA\Response(response: 200, description: 'Crash'), new OA\Response(response: 404, description: 'Not found')]
    )]
    public function crash(Request $request, string $uuidShort, int $id): Response
    {
        $disabled = FeatureFlags::check(FeatureFlags::CRASH_HISTORY);
        if ($disabled !== null) {
            return $disabled;
        }

        $server = Server::getServerByUuidShort($uuidShort);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }
        if ($denied = $this->checkPermission($request, $server, SubuserPermissions::CONTROL_CONSOLE)) {
            return $denied;
        }
        $crash = ServerCrashHistory::getForServer((int) $server['id'], $id);
        if (!$crash) {
            return ApiResponse::error('Crash not found', 'CRASH_NOT_FOUND', 404);
        }

        return ApiResponse::success(['crash' => $crash], 'Crash retrieved', 200);
    }

    #[OA\Delete(
        path: '/api/user/servers/{uuidShort}/crashes',
        summary: 'Clear the crash history',
        tags: ['User - Servers'],
        parameters: [new OA\Parameter(name: 'uuidShort', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [new OA\Response(response: 200, description: 'Cleared')]
    )]
    public function clearHistory(Request $request, string $uuidShort): Response
    {
        $disabled = FeatureFlags::check(FeatureFlags::CRASH_HISTORY);
        if ($disabled !== null) {
            return $disabled;
        }

        $server = Server::getServerByUuidShort($uuidShort);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }
        if ($denied = $this->checkPermission($request, $server, SubuserPermissions::CONTROL_RESTART)) {
            return $denied;
        }
        $deleted = ServerCrashHistory::clearForServer((int) $server['id']);
        $user = $request->attributes->get('user');
        ServerActivity::createActivity([
            'server_id' => $server['id'],
            'node_id' => $server['node_id'],
            'user_id' => $user['id'] ?? null,
            'ip' => $user['last_ip'] ?? null,
            'event' => 'server:crash_history.cleared',
            'metadata' => json_encode(['deleted' => $deleted]),
        ]);

        return ApiResponse::success(['deleted' => $deleted], 'Crash history cleared', 200);
    }

    #[OA\Get(
        path: '/api/user/servers/{uuidShort}/crash-settings',
        summary: 'Crash policy of a server with where each value comes from',
        tags: ['User - Servers'],
        parameters: [new OA\Parameter(name: 'uuidShort', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [new OA\Response(response: 200, description: 'Crash settings')]
    )]
    public function getSettings(Request $request, string $uuidShort): Response
    {
        $server = Server::getServerByUuidShort($uuidShort);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }
        if ($denied = $this->checkPermission($request, $server, SubuserPermissions::CONTROL_CONSOLE)) {
            return $denied;
        }

        return ApiResponse::success(self::settingsPayload($server), 'Crash settings retrieved', 200);
    }

    #[OA\Patch(
        path: '/api/user/servers/{uuidShort}/crash-settings',
        summary: 'Override or reset crash policy settings of a server (null inherits the spell value)',
        tags: ['User - Servers'],
        parameters: [new OA\Parameter(name: 'uuidShort', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        requestBody: new OA\RequestBody(content: new OA\JsonContent(properties: [
            new OA\Property(property: 'auto_restart', type: 'boolean', nullable: true),
            new OA\Property(property: 'max_restarts', type: 'integer', nullable: true),
            new OA\Property(property: 'window_seconds', type: 'integer', nullable: true),
            new OA\Property(property: 'cooldown_seconds', type: 'integer', nullable: true),
            new OA\Property(property: 'alert_enabled', type: 'boolean', nullable: true),
        ])),
        responses: [new OA\Response(response: 200, description: 'Updated'), new OA\Response(response: 400, description: 'Invalid value')]
    )]
    public function updateSettings(Request $request, string $uuidShort): Response
    {
        $server = Server::getServerByUuidShort($uuidShort);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }
        if ($denied = $this->checkPermission($request, $server, SubuserPermissions::CONTROL_RESTART)) {
            return $denied;
        }
        $body = json_decode($request->getContent(), true);
        if (!is_array($body)) {
            return ApiResponse::error('Invalid JSON in request body', 'INVALID_JSON', 400);
        }
        $input = [];
        foreach ($body as $key => $value) {
            $column = 'crash_' . $key;
            if (!is_string($key) || !isset(CrashPolicy::FIELDS[$column])) {
                return ApiResponse::error('Unknown crash setting: ' . $key, 'INVALID_CRASH_SETTING', 400);
            }
            $input[$column] = $value;
        }
        if ($input === []) {
            return ApiResponse::error('No settings provided', 'NO_DATA_PROVIDED', 400);
        }
        try {
            $update = CrashPolicy::normalize($input);
        } catch (\InvalidArgumentException $e) {
            return ApiResponse::error(str_replace('crash_', '', $e->getMessage()), 'INVALID_CRASH_SETTING', 400);
        }
        if (!Server::updateServerById((int) $server['id'], $update)) {
            return ApiResponse::error('Failed to update the server', 'UPDATE_FAILED', 500);
        }
        $server = array_merge($server, $update);
        $synced = self::syncWings($server);

        $user = $request->attributes->get('user');
        ServerActivity::createActivity([
            'server_id' => $server['id'],
            'node_id' => $server['node_id'],
            'user_id' => $user['id'] ?? null,
            'ip' => $user['last_ip'] ?? null,
            'event' => 'server:crash_settings.update',
            'metadata' => json_encode(['changes' => CrashPolicy::publicKeys($update), 'synced' => $synced]),
        ]);

        return ApiResponse::success(self::settingsPayload($server) + ['synced' => $synced], 'Crash settings updated', 200);
    }

    private static function settingsPayload(array $server): array
    {
        $resolved = CrashPolicy::resolve($server);

        return [
            'values' => CrashPolicy::publicKeys($resolved['values']),
            'sources' => CrashPolicy::publicKeys($resolved['sources']),
            'server' => CrashPolicy::publicKeys($resolved['server']),
            'spell' => CrashPolicy::publicKeys($resolved['spell']),
            'defaults' => CrashPolicy::publicKeys(CrashPolicy::DEFAULTS),
            'limits' => CrashPolicy::publicKeys(CrashPolicy::LIMITS),
        ];
    }

    private static function syncWings(array $server): bool
    {
        $node = Node::getNodeById((int) $server['node_id']);
        if (!$node) {
            return false;
        }
        try {
            return Wings::fromNode($node, 10)->getServer()->syncServer((string) $server['uuid'])->isSuccessful();
        } catch (\Throwable $e) {
            App::getInstance(true)->getLogger()->warning('Crash settings sync failed for ' . $server['uuid'] . ': ' . $e->getMessage());

            return false;
        }
    }

    private static function payload(array $server): array
    {
        $at = $server['last_crash_at'] ?? null;

        return [
            'auto_restart' => CrashPolicy::autoRestart($server),
            'last_crash' => $at ? [
                'at' => date(DATE_ATOM, (int) strtotime((string) $at)),
                'lines' => ServerCrashRecorder::decode($server['last_crash_log'] ?? null),
            ] : null,
        ];
    }
}
