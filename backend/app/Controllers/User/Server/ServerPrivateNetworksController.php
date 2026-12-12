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
use App\Chat\NodeMeshKey;
use App\SubuserPermissions;
use App\Chat\PrivateNetwork;
use App\Chat\ServerActivity;
use App\Helpers\ApiResponse;
use OpenApi\Attributes as OA;
use App\Services\FeatherProxy\Ipam;
use App\Services\FeatherProxy\NetworkAccess;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use App\Services\FeatherProxy\FeatherProxyService;
use App\Controllers\Admin\PrivateNetworksController;

/**
 * Private networks of a server: the ones it is in, with its address and DNS names, and the ones
 * its user may attach it to.
 */
class ServerPrivateNetworksController
{
    use CheckSubuserPermissionsTrait;

    #[OA\Get(path: '/api/user/servers/{uuidShort}/private-networks', summary: 'Private networks of a server', tags: ['User - Servers'], parameters: [new OA\Parameter(name: 'uuidShort', in: 'path', required: true, schema: new OA\Schema(type: 'string'))], responses: [new OA\Response(response: 200, description: 'Networks')])]
    public function index(Request $request, string $uuidShort): Response
    {
        $server = Server::getServerByUuidShort($uuidShort);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }
        if ($denied = $this->checkPermission($request, $server, SubuserPermissions::SETTINGS_REINSTALL)) {
            return $denied;
        }
        $user = $request->attributes->get('user');
        $userId = (int) ($user['id'] ?? 0);
        $attached = [];
        $attachedIds = [];
        foreach (PrivateNetwork::networksForServer((int) $server['id']) as $network) {
            $slice = PrivateNetwork::getSlices($network['id'])[(int) $server['node_id']] ?? null;
            $alias = $network['membership']['alias'];
            $attached[] = [
                'uuid' => $network['uuid'],
                'name' => $network['name'],
                'slug' => $network['slug'],
                'description' => $network['description'],
                'subnet' => $network['subnet'],
                'policy' => $network['policy'],
                'ip' => $network['membership']['ip'],
                'alias' => $alias,
                'automatic' => $network['membership']['automatic'],
                'gateway' => $slice !== null ? Ipam::gateway($slice) : null,
                'hostnames' => array_values(array_filter([
                    $server['uuid'] . '.internal',
                    $alias !== null ? $alias . '.' . $network['slug'] . '.internal' : null,
                ])),
                'manageable' => NetworkAccess::canAttach($userId, $network, $server),
            ];
            $attachedIds[$network['id']] = true;
        }
        $available = [];
        foreach (NetworkAccess::availableForServer($userId, $server) as $network) {
            if (isset($attachedIds[$network['id']])) {
                continue;
            }
            $available[] = [
                'uuid' => $network['uuid'],
                'name' => $network['name'],
                'slug' => $network['slug'],
                'description' => $network['description'],
                'subnet' => $network['subnet'],
                'scope' => $network['owner_id'] !== null ? 'personal' : ($network['team_id'] !== null ? 'team' : 'shared'),
                'team_name' => $network['team_name'] ?? null,
            ];
        }

        return ApiResponse::success([
            'networks' => $attached,
            'available' => $available,
            'supported' => NodeMeshKey::isActive((int) $server['node_id']),
            'max' => PrivateNetwork::MAX_PER_SERVER,
            'env' => ['FEATHERPROXY_IP', 'FEATHERPROXY_HOSTNAME', 'FEATHERPROXY_NETWORK', 'FEATHERPROXY_DNS'],
        ], 'Private networks retrieved', 200);
    }

    #[OA\Post(path: '/api/user/servers/{uuidShort}/private-networks/{networkUuid}', summary: 'Attach the server to a private network', tags: ['User - Servers'], parameters: [new OA\Parameter(name: 'uuidShort', in: 'path', required: true, schema: new OA\Schema(type: 'string')), new OA\Parameter(name: 'networkUuid', in: 'path', required: true, schema: new OA\Schema(type: 'string'))], responses: [new OA\Response(response: 200, description: 'Attached')])]
    public function attach(Request $request, string $uuidShort, string $networkUuid): Response
    {
        return $this->change($request, $uuidShort, $networkUuid, true);
    }

    #[OA\Delete(path: '/api/user/servers/{uuidShort}/private-networks/{networkUuid}', summary: 'Detach the server from a private network', tags: ['User - Servers'], parameters: [new OA\Parameter(name: 'uuidShort', in: 'path', required: true, schema: new OA\Schema(type: 'string')), new OA\Parameter(name: 'networkUuid', in: 'path', required: true, schema: new OA\Schema(type: 'string'))], responses: [new OA\Response(response: 200, description: 'Detached')])]
    public function detach(Request $request, string $uuidShort, string $networkUuid): Response
    {
        return $this->change($request, $uuidShort, $networkUuid, false);
    }

    private function change(Request $request, string $uuidShort, string $networkUuid, bool $attach): Response
    {
        $server = Server::getServerByUuidShort($uuidShort);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }
        if ($denied = $this->checkPermission($request, $server, SubuserPermissions::SETTINGS_REINSTALL)) {
            return $denied;
        }
        $user = $request->attributes->get('user');
        $userId = (int) ($user['id'] ?? 0);
        $network = PrivateNetwork::getByUuid($networkUuid);
        if (!$network || !NetworkAccess::canAttach($userId, $network, $server)) {
            return ApiResponse::error('Private network not found', 'PRIVATE_NETWORK_NOT_FOUND', 404);
        }
        $serverId = (int) $server['id'];
        $membership = PrivateNetwork::getMembership($network['id'], $serverId);
        if ($attach) {
            $data = json_decode($request->getContent() ?: '{}', true);
            $alias = PrivateNetworksController::alias(is_array($data) ? ($data['alias'] ?? null) : null);
            if ($alias === false) {
                return ApiResponse::error('Alias must be a DNS label: lowercase letters, digits and dashes', 'INVALID_ALIAS', 400);
            }
            if (!NodeMeshKey::isActive((int) $server['node_id'])) {
                return ApiResponse::error('Private networks are not available on this server\'s node', 'PRIVATE_NETWORKS_UNSUPPORTED', 400);
            }
            if ($membership === null && PrivateNetwork::countForServer($serverId) >= PrivateNetwork::MAX_PER_SERVER) {
                return ApiResponse::error('A server can be in at most ' . PrivateNetwork::MAX_PER_SERVER . ' private networks', 'TOO_MANY_NETWORKS', 400);
            }
            [$row, $err] = PrivateNetwork::attach($network, $server, $alias, false, $userId ?: null);
            if ($row === null) {
                return ApiResponse::error($err ?? 'Failed to attach server', 'PRIVATE_NETWORK_ATTACH_FAILED', 400);
            }
        } else {
            if ($membership === null) {
                return ApiResponse::error('Server is not in this network', 'NOT_A_MEMBER', 404);
            }
            if (!empty($membership['automatic'])) {
                return ApiResponse::error('This server joined automatically; an administrator manages it', 'AUTOMATIC_MEMBER', 400);
            }
            PrivateNetwork::detach($network['id'], $serverId);
        }
        $results = FeatherProxyService::pushQuietly();
        $synced = isset($results[(int) $server['node_id']]) && $results[(int) $server['node_id']]['ok'];

        ServerActivity::createActivity([
            'server_id' => $serverId,
            'node_id' => $server['node_id'],
            'user_id' => $user['id'] ?? null,
            'ip' => $user['last_ip'] ?? null,
            'event' => $attach ? 'server:private_network.attach' : 'server:private_network.detach',
            'metadata' => json_encode(['network' => $network['uuid'], 'name' => $network['name'], 'synced' => $synced]),
        ]);

        return ApiResponse::success([
            'attached' => $attach,
            'synced' => $synced,
            'restart_required' => true,
        ], $attach ? 'Server attached to the private network' : 'Server detached from the private network', 200);
    }
}
