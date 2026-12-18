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

use App\Chat\Node;
use App\Chat\Device;
use App\Chat\Server;
use App\SubuserPermissions;
use App\Chat\ServerActivity;
use App\Helpers\ApiResponse;
use OpenApi\Attributes as OA;
use App\Helpers\DaemonFeatureProbe;
use App\Controllers\Admin\DevicesController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Host devices of a server: the ones attached to it and the ones its users may attach.
 */
class ServerDevicesController
{
    use CheckSubuserPermissionsTrait;

    #[OA\Get(path: '/api/user/servers/{uuidShort}/devices', summary: 'Devices of a server', tags: ['User - Servers'], parameters: [new OA\Parameter(name: 'uuidShort', in: 'path', required: true, schema: new OA\Schema(type: 'string'))], responses: [new OA\Response(response: 200, description: 'Devices')])]
    public function index(Request $request, string $uuidShort): Response
    {
        $server = Server::getServerByUuidShort($uuidShort);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }
        if ($denied = $this->checkPermission($request, $server, SubuserPermissions::SETTINGS_REINSTALL)) {
            return $denied;
        }
        $devices = [];
        foreach (Device::getForServer((int) $server['id'], (int) $server['node_id']) as $device) {
            $onNode = Device::appliesToNode($device['id'], (int) $server['node_id']);
            if (!$device['attached'] && !$device['user_attachable']) {
                continue;
            }
            $devices[] = [
                'id' => $device['id'],
                'name' => $device['name'],
                'description' => $device['description'],
                'container_path' => $device['container_path'],
                'permissions' => $device['permissions'],
                'user_attachable' => $device['user_attachable'],
                'attached' => $device['attached'],
                'available' => $onNode,
            ];
        }
        $node = Node::getNodeById((int) $server['node_id']);

        return ApiResponse::success([
            'devices' => $devices,
            'supported' => $node !== null && DaemonFeatureProbe::has($node, DaemonFeatureProbe::DEVICE_PASSTHROUGH),
            'max' => Device::MAX_PER_SERVER,
        ], 'Devices retrieved', 200);
    }

    #[OA\Post(path: '/api/user/servers/{uuidShort}/devices/{deviceId}/attach', summary: 'Attach a device to the server', tags: ['User - Servers'], parameters: [new OA\Parameter(name: 'uuidShort', in: 'path', required: true, schema: new OA\Schema(type: 'string')), new OA\Parameter(name: 'deviceId', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))], responses: [new OA\Response(response: 200, description: 'Attached')])]
    public function attach(Request $request, string $uuidShort, int $deviceId): Response
    {
        return $this->change($request, $uuidShort, $deviceId, true);
    }

    #[OA\Delete(path: '/api/user/servers/{uuidShort}/devices/{deviceId}/detach', summary: 'Detach a device from the server', tags: ['User - Servers'], parameters: [new OA\Parameter(name: 'uuidShort', in: 'path', required: true, schema: new OA\Schema(type: 'string')), new OA\Parameter(name: 'deviceId', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))], responses: [new OA\Response(response: 200, description: 'Detached')])]
    public function detach(Request $request, string $uuidShort, int $deviceId): Response
    {
        return $this->change($request, $uuidShort, $deviceId, false);
    }

    private function change(Request $request, string $uuidShort, int $deviceId, bool $attach): Response
    {
        $server = Server::getServerByUuidShort($uuidShort);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }
        if ($denied = $this->checkPermission($request, $server, SubuserPermissions::SETTINGS_REINSTALL)) {
            return $denied;
        }
        $device = Device::getById($deviceId);
        if (!$device || !$device['user_attachable']) {
            return ApiResponse::error('Device not found', 'DEVICE_NOT_FOUND', 404);
        }
        $serverId = (int) $server['id'];
        if ($attach) {
            if (!Device::appliesToNode($deviceId, (int) $server['node_id'])) {
                return ApiResponse::error('This device is not available on this server\'s node', 'DEVICE_NOT_ON_NODE', 400);
            }
            $node = Node::getNodeById((int) $server['node_id']);
            if (!$node || !DaemonFeatureProbe::has($node, DaemonFeatureProbe::DEVICE_PASSTHROUGH)) {
                return ApiResponse::error('The node of this server does not support devices', 'DEVICES_UNSUPPORTED', 400);
            }
            if (!Device::isAttached($serverId, $deviceId) && Device::countAttached($serverId) >= Device::MAX_PER_SERVER) {
                return ApiResponse::error('A server can have at most ' . Device::MAX_PER_SERVER . ' devices', 'TOO_MANY_DEVICES', 400);
            }
            if (!Device::attach($serverId, $deviceId)) {
                return ApiResponse::error('Failed to attach device', 'DEVICE_ATTACH_FAILED', 500);
            }
        } elseif (!Device::detach($serverId, $deviceId)) {
            return ApiResponse::error('Failed to detach device', 'DEVICE_DETACH_FAILED', 500);
        }
        $synced = DevicesController::syncServers([['id' => $serverId, 'uuid' => (string) $server['uuid'], 'node_id' => (int) $server['node_id']]]) > 0;

        $user = $request->attributes->get('user');
        ServerActivity::createActivity([
            'server_id' => $serverId,
            'node_id' => $server['node_id'],
            'user_id' => $user['id'] ?? null,
            'ip' => $user['last_ip'] ?? null,
            'event' => $attach ? 'server:device.attach' : 'server:device.detach',
            'metadata' => json_encode(['device_id' => $deviceId, 'name' => $device['name'], 'synced' => $synced]),
        ]);

        return ApiResponse::success(['attached' => $attach, 'synced' => $synced], $attach ? 'Device attached' : 'Device detached', 200);
    }
}
