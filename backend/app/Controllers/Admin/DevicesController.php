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

use App\App;
use App\Chat\Node;
use App\Chat\Device;
use App\Chat\Server;
use App\Chat\Activity;
use App\Helpers\ApiResponse;
use App\Services\Wings\Wings;
use OpenApi\Attributes as OA;
use App\Helpers\DaemonFeatureProbe;
use App\CloudFlare\CloudFlareRealIP;
use App\Services\NodeVisibilityService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Host devices that can be passed through to server containers: the device, the
 * nodes it is enabled on and the servers it is attached to.
 */
class DevicesController
{
    /** Most servers synced right away after a device change. */
    private const SYNC_LIMIT = 50;

    #[OA\Get(path: '/api/admin/devices', summary: 'List devices', tags: ['Admin - Devices'], responses: [new OA\Response(response: 200, description: 'Devices')])]
    public function index(Request $request): Response
    {
        $page = max(1, (int) $request->query->get('page', 1));
        $limit = max(1, min(100, (int) $request->query->get('limit', 25)));
        $search = trim((string) $request->query->get('search', ''));
        $result = Device::search($page, $limit, $search);
        $actor = $request->attributes->get('user');
        foreach ($result['items'] as &$device) {
            $device['node_ids'] = NodeVisibilityService::filterVisibleIds($actor, 'wings', $device['node_ids']);
        }
        unset($device);
        $totalPages = max(1, (int) ceil($result['total'] / $limit));

        return ApiResponse::success([
            'devices' => $result['items'],
            'presets' => Device::PRESETS,
            'pagination' => [
                'current_page' => $page,
                'per_page' => $limit,
                'total_records' => $result['total'],
                'total_pages' => $totalPages,
                'has_next' => $page < $totalPages,
                'has_prev' => $page > 1,
            ],
        ], 'Devices fetched successfully', 200);
    }

    #[OA\Get(path: '/api/admin/devices/{id}', summary: 'Show a device', tags: ['Admin - Devices'], parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))], responses: [new OA\Response(response: 200, description: 'Device'), new OA\Response(response: 404, description: 'Not found')])]
    public function show(Request $request, int $id): Response
    {
        $device = Device::getById($id);
        if (!$device) {
            return ApiResponse::error('Device not found', 'DEVICE_NOT_FOUND', 404);
        }

        return ApiResponse::success(['device' => self::details($device, $request->attributes->get('user'))], 'Device fetched successfully', 200);
    }

    #[OA\Put(path: '/api/admin/devices', summary: 'Create a device', tags: ['Admin - Devices'], responses: [new OA\Response(response: 201, description: 'Created'), new OA\Response(response: 400, description: 'Invalid')])]
    public function create(Request $request): Response
    {
        $data = json_decode($request->getContent(), true);
        if (!is_array($data)) {
            return ApiResponse::error('Invalid JSON in request body', 'INVALID_JSON', 400);
        }
        [$fields, $error] = Device::validate($data);
        if ($error !== null || $fields === null) {
            return ApiResponse::error($error ?? 'Invalid device', 'INVALID_DEVICE', 400);
        }
        if (Device::getByName($fields['name'])) {
            return ApiResponse::error('A device with this name already exists', 'DEVICE_NAME_TAKEN', 409);
        }
        $actor = $request->attributes->get('user');
        $nodeIds = null;
        if (array_key_exists('node_ids', $data)) {
            $nodeIds = self::parseIds($data['node_ids']);
            if ($nodeIds === null || ($err = self::checkNodes($actor, $nodeIds)) !== null) {
                return ApiResponse::error($err ?? 'node_ids must be a list of node IDs', 'INVALID_NODES', 400);
            }
        }
        $id = Device::create($fields);
        if (!$id) {
            return ApiResponse::error('Failed to create device', 'DEVICE_CREATE_FAILED', 500);
        }
        if ($nodeIds !== null) {
            Device::setNodeIds($id, $nodeIds);
        }
        $device = Device::getById($id);
        self::log($actor, 'create_device', 'Created device: ' . $fields['name'] . ' (' . $fields['host_path'] . ')');

        return ApiResponse::success(['device' => self::details($device ?? [], $actor)], 'Device created successfully', 201);
    }

    #[OA\Patch(path: '/api/admin/devices/{id}', summary: 'Update a device', tags: ['Admin - Devices'], parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))], responses: [new OA\Response(response: 200, description: 'Updated')])]
    public function update(Request $request, int $id): Response
    {
        $device = Device::getById($id);
        if (!$device) {
            return ApiResponse::error('Device not found', 'DEVICE_NOT_FOUND', 404);
        }
        $data = json_decode($request->getContent(), true);
        if (!is_array($data) || $data === []) {
            return ApiResponse::error('No data provided', 'NO_DATA_PROVIDED', 400);
        }
        [$fields, $error] = Device::validate($data, true);
        if ($error !== null || $fields === null) {
            return ApiResponse::error($error ?? 'Invalid device', 'INVALID_DEVICE', 400);
        }
        if (isset($fields['name']) && $fields['name'] !== $device['name'] && Device::getByName($fields['name'])) {
            return ApiResponse::error('A device with this name already exists', 'DEVICE_NAME_TAKEN', 409);
        }
        $actor = $request->attributes->get('user');
        $nodeIds = null;
        if (array_key_exists('node_ids', $data)) {
            $nodeIds = self::parseIds($data['node_ids']);
            if ($nodeIds === null || ($err = self::checkNodes($actor, $nodeIds)) !== null) {
                return ApiResponse::error($err ?? 'node_ids must be a list of node IDs', 'INVALID_NODES', 400);
            }
            $nodeIds = NodeVisibilityService::keepOutOfScopeIds($actor, 'wings', Device::getNodeIds($id), $nodeIds);
        }
        $servers = Device::getServers($id);
        if (!Device::update($id, $fields)) {
            return ApiResponse::error('Failed to update device', 'DEVICE_UPDATE_FAILED', 500);
        }
        if ($nodeIds !== null && !Device::setNodeIds($id, $nodeIds)) {
            return ApiResponse::error('Failed to update device nodes', 'DEVICE_UPDATE_FAILED', 500);
        }
        $synced = self::syncServers($servers);
        self::log($actor, 'update_device', 'Updated device: ' . ($fields['name'] ?? $device['name']));

        return ApiResponse::success(['device' => self::details(Device::getById($id) ?? $device, $actor), 'synced_servers' => $synced], 'Device updated successfully', 200);
    }

    #[OA\Delete(path: '/api/admin/devices/{id}', summary: 'Delete a device', tags: ['Admin - Devices'], parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))], responses: [new OA\Response(response: 200, description: 'Deleted')])]
    public function delete(Request $request, int $id): Response
    {
        $device = Device::getById($id);
        if (!$device) {
            return ApiResponse::error('Device not found', 'DEVICE_NOT_FOUND', 404);
        }
        $servers = Device::getServers($id);
        if (!Device::delete($id)) {
            return ApiResponse::error('Failed to delete device', 'DEVICE_DELETE_FAILED', 500);
        }
        $synced = self::syncServers($servers);
        self::log($request->attributes->get('user'), 'delete_device', 'Deleted device: ' . $device['name']);

        return ApiResponse::success(['synced_servers' => $synced], 'Device deleted successfully', 200);
    }

    #[OA\Put(path: '/api/admin/devices/{id}/nodes', summary: 'Set the nodes a device is enabled on', tags: ['Admin - Devices'], parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))], responses: [new OA\Response(response: 200, description: 'Updated')])]
    public function setNodes(Request $request, int $id): Response
    {
        $device = Device::getById($id);
        if (!$device) {
            return ApiResponse::error('Device not found', 'DEVICE_NOT_FOUND', 404);
        }
        $data = json_decode($request->getContent(), true);
        $nodeIds = is_array($data) ? self::parseIds($data['node_ids'] ?? null) : null;
        $actor = $request->attributes->get('user');
        if ($nodeIds === null || ($err = self::checkNodes($actor, $nodeIds)) !== null) {
            return ApiResponse::error($err ?? 'node_ids must be a list of node IDs', 'INVALID_NODES', 400);
        }
        $nodeIds = NodeVisibilityService::keepOutOfScopeIds($actor, 'wings', Device::getNodeIds($id), $nodeIds);
        $before = Device::getServers($id);
        if (!Device::setNodeIds($id, $nodeIds)) {
            return ApiResponse::error('Failed to update device nodes', 'DEVICE_UPDATE_FAILED', 500);
        }
        $remaining = array_column(Device::getServers($id), 'id');
        $synced = self::syncServers(array_values(array_filter($before, static fn ($s) => !in_array($s['id'], $remaining, true))));
        self::log($actor, 'update_device', 'Updated nodes of device: ' . $device['name']);

        return ApiResponse::success(['device' => self::details(Device::getById($id) ?? $device, $actor), 'synced_servers' => $synced], 'Device nodes updated successfully', 200);
    }

    #[OA\Post(path: '/api/admin/devices/{id}/servers', summary: 'Attach a device to a server', tags: ['Admin - Devices'], parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))], responses: [new OA\Response(response: 200, description: 'Attached')])]
    public function attachServer(Request $request, int $id): Response
    {
        $device = Device::getById($id);
        if (!$device) {
            return ApiResponse::error('Device not found', 'DEVICE_NOT_FOUND', 404);
        }
        $data = json_decode($request->getContent(), true);
        $serverId = is_array($data) && is_numeric($data['server_id'] ?? null) ? (int) $data['server_id'] : 0;
        $server = $serverId > 0 ? Server::getServerById($serverId) : null;
        $actor = $request->attributes->get('user');
        if (!$server || !NodeVisibilityService::canViewNode($actor, 'wings', (int) $server['node_id'])) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }
        if (!Device::appliesToNode($id, (int) $server['node_id'])) {
            return ApiResponse::error('This device is not enabled on the server\'s node', 'DEVICE_NOT_ON_NODE', 400);
        }
        if (!Device::isAttached($serverId, $id) && Device::countAttached($serverId) >= Device::MAX_PER_SERVER) {
            return ApiResponse::error('A server can have at most ' . Device::MAX_PER_SERVER . ' devices', 'TOO_MANY_DEVICES', 400);
        }
        if (!Device::attach($serverId, $id)) {
            return ApiResponse::error('Failed to attach device', 'DEVICE_ATTACH_FAILED', 500);
        }
        $synced = self::syncServers([['id' => $serverId, 'uuid' => (string) $server['uuid'], 'node_id' => (int) $server['node_id']]]);
        self::log($actor, 'attach_device', 'Attached device ' . $device['name'] . ' to server ' . $server['name']);

        return ApiResponse::success([
            'device' => self::details(Device::getById($id) ?? $device, $actor),
            'synced' => $synced > 0,
            'supported' => self::nodeSupportsDevices((int) $server['node_id']),
        ], 'Device attached successfully', 200);
    }

    #[OA\Delete(path: '/api/admin/devices/{id}/servers/{serverId}', summary: 'Detach a device from a server', tags: ['Admin - Devices'], parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')), new OA\Parameter(name: 'serverId', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))], responses: [new OA\Response(response: 200, description: 'Detached')])]
    public function detachServer(Request $request, int $id, int $serverId): Response
    {
        $device = Device::getById($id);
        if (!$device) {
            return ApiResponse::error('Device not found', 'DEVICE_NOT_FOUND', 404);
        }
        $server = Server::getServerById($serverId);
        $actor = $request->attributes->get('user');
        if (!$server || !NodeVisibilityService::canViewNode($actor, 'wings', (int) $server['node_id'])) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }
        Device::detach($serverId, $id);
        $synced = self::syncServers([['id' => $serverId, 'uuid' => (string) $server['uuid'], 'node_id' => (int) $server['node_id']]]);
        self::log($actor, 'detach_device', 'Detached device ' . $device['name'] . ' from server ' . $server['name']);

        return ApiResponse::success(['device' => self::details(Device::getById($id) ?? $device, $actor), 'synced' => $synced > 0], 'Device detached successfully', 200);
    }

    public static function nodeSupportsDevices(int $nodeId): bool
    {
        $node = Node::getNodeById($nodeId);

        return $node !== null && DaemonFeatureProbe::has($node, DaemonFeatureProbe::DEVICE_PASSTHROUGH);
    }

    /**
     * Syncs the Wings configuration of servers so device changes apply on their next start.
     *
     * @param array<int, array{id: int, uuid: string, node_id: int}> $servers
     */
    public static function syncServers(array $servers): int
    {
        $synced = 0;
        $nodes = [];
        foreach (array_slice($servers, 0, self::SYNC_LIMIT) as $server) {
            $nodeId = (int) $server['node_id'];
            $nodes[$nodeId] ??= Node::getNodeById($nodeId);
            if (!$nodes[$nodeId]) {
                continue;
            }
            try {
                if (Wings::fromNode($nodes[$nodeId], 10)->getServer()->syncServer((string) $server['uuid'])->isSuccessful()) {
                    ++$synced;
                }
            } catch (\Throwable $e) {
                App::getInstance(true)->getLogger()->warning('Device sync failed for server ' . $server['uuid'] . ': ' . $e->getMessage());
            }
        }

        return $synced;
    }

    private static function details(array $device, ?array $actor): array
    {
        if (!isset($device['id'])) {
            return $device;
        }
        $device['node_ids'] = NodeVisibilityService::filterVisibleIds($actor, 'wings', Device::getNodeIds($device['id']));
        $device['servers'] = array_values(array_filter(
            Device::getServers($device['id']),
            static fn ($s) => NodeVisibilityService::canViewNode($actor, 'wings', $s['node_id'])
        ));

        return $device;
    }

    /** @return int[]|null */
    private static function parseIds(mixed $value): ?array
    {
        if (!is_array($value)) {
            return null;
        }
        $ids = [];
        foreach ($value as $id) {
            if (!is_numeric($id) || (int) $id < 1) {
                return null;
            }
            $ids[] = (int) $id;
        }

        return array_values(array_unique($ids));
    }

    /** @param int[] $nodeIds */
    private static function checkNodes(?array $actor, array $nodeIds): ?string
    {
        foreach ($nodeIds as $nodeId) {
            if (!Node::getNodeById($nodeId)) {
                return 'Node ' . $nodeId . ' not found';
            }
        }
        if (array_diff($nodeIds, NodeVisibilityService::filterVisibleIds($actor, 'wings', $nodeIds)) !== []) {
            return 'You cannot manage one or more of these nodes';
        }

        return null;
    }

    private static function log(?array $actor, string $name, string $context): void
    {
        Activity::createActivity([
            'user_uuid' => $actor['uuid'] ?? null,
            'name' => $name,
            'context' => $context,
            'ip_address' => CloudFlareRealIP::getRealIP(),
        ]);
    }
}
