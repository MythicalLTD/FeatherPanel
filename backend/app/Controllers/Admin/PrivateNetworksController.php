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

use App\Chat\Node;
use App\Chat\Team;
use App\Chat\User;
use App\Chat\Server;
use App\Chat\Activity;
use App\Chat\NodeMeshKey;
use App\Chat\PrivateNetwork;
use App\Helpers\ApiResponse;
use App\Helpers\AppUrlHelper;
use OpenApi\Attributes as OA;
use App\Chat\PrivateNetworkProxy;
use App\Helpers\DaemonFeatureProbe;
use App\Services\FeatherProxy\Ipam;
use App\CloudFlare\CloudFlareRealIP;
use App\Services\NodeVisibilityService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use App\Services\FeatherProxy\FeatherProxyService;

/**
 * Private networks (FeatherProxy) in the admin area: the networks, their members, the nodes of
 * the mesh, the L4 proxies and pushing the topology to the nodes.
 */
class PrivateNetworksController
{
    #[OA\Get(path: '/api/admin/private-networks', summary: 'List private networks', tags: ['Admin - Private Networks'], responses: [new OA\Response(response: 200, description: 'Networks')])]
    public function index(Request $request): Response
    {
        $page = max(1, (int) $request->query->get('page', 1));
        $limit = max(1, min(100, (int) $request->query->get('limit', 25)));
        $search = trim((string) $request->query->get('search', ''));
        $result = PrivateNetwork::search($page, $limit, $search);
        $totalPages = max(1, (int) ceil($result['total'] / $limit));

        return ApiResponse::success([
            'networks' => $result['items'],
            'revision' => FeatherProxyService::revision(),
            'pagination' => [
                'current_page' => $page,
                'per_page' => $limit,
                'total_records' => $result['total'],
                'total_pages' => $totalPages,
                'has_next' => $page < $totalPages,
                'has_prev' => $page > 1,
            ],
        ], 'Private networks fetched successfully', 200);
    }

    #[OA\Get(path: '/api/admin/private-networks/{id}', summary: 'Show a private network', tags: ['Admin - Private Networks'], parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))], responses: [new OA\Response(response: 200, description: 'Network'), new OA\Response(response: 404, description: 'Not found')])]
    public function show(Request $request, int $id): Response
    {
        $network = PrivateNetwork::getById($id);
        if (!$network) {
            return ApiResponse::error('Private network not found', 'PRIVATE_NETWORK_NOT_FOUND', 404);
        }

        return ApiResponse::success(['network' => self::details($network, $request->attributes->get('user'))], 'Private network fetched successfully', 200);
    }

    #[OA\Put(path: '/api/admin/private-networks', summary: 'Create a private network', tags: ['Admin - Private Networks'], responses: [new OA\Response(response: 201, description: 'Created'), new OA\Response(response: 400, description: 'Invalid')])]
    public function create(Request $request): Response
    {
        $data = json_decode($request->getContent(), true);
        if (!is_array($data)) {
            return ApiResponse::error('Invalid JSON in request body', 'INVALID_JSON', 400);
        }
        [$fields, $error] = PrivateNetwork::validate($data);
        if ($error !== null || $fields === null) {
            return ApiResponse::error($error ?? 'Invalid private network', 'INVALID_PRIVATE_NETWORK', 400);
        }
        $fields['slice_prefix'] ??= Ipam::DEFAULT_SLICE_PREFIX;
        if (!isset($fields['subnet'])) {
            $fields['subnet'] = Ipam::nextSubnet(PrivateNetwork::allSubnets());
            if ($fields['subnet'] === null) {
                return ApiResponse::error('No free subnet is left in the default range; give one', 'NO_FREE_SUBNET', 400);
            }
        }
        if (($err = self::checkSubnet($fields['subnet'], (int) $fields['slice_prefix'])) !== null) {
            return ApiResponse::error($err, 'INVALID_SUBNET', 400);
        }
        if (PrivateNetwork::getBySlug($fields['slug'])) {
            return ApiResponse::error('A private network with this slug already exists', 'PRIVATE_NETWORK_SLUG_TAKEN', 409);
        }
        [$owner, $err] = self::ownerFields($data);
        if ($err !== null) {
            return ApiResponse::error($err, 'INVALID_OWNER', 400);
        }
        if (($err = self::checkSpellConfigurations($fields)) !== null) {
            return ApiResponse::error($err, 'INVALID_SPELL_CONFIGURATIONS', 400);
        }
        $id = PrivateNetwork::create(array_merge($fields, $owner));
        if (!$id) {
            return ApiResponse::error('Failed to create private network', 'PRIVATE_NETWORK_CREATE_FAILED', 500);
        }
        $network = PrivateNetwork::getById($id) ?? [];
        $joined = $network !== [] && $network['spell_configuration_ids'] !== [] ? FeatherProxyService::syncAutomaticNetwork($network) : 0;
        $push = $joined > 0 ? FeatherProxyService::pushQuietly() : [];
        self::log($request, 'create_private_network', 'Created private network: ' . $fields['name'] . ' (' . $fields['subnet'] . ')');

        return ApiResponse::success([
            'network' => self::details(PrivateNetwork::getById($id) ?? $network, $request->attributes->get('user')),
            'auto_joined' => $joined,
            'push' => array_values($push),
        ], 'Private network created successfully', 201);
    }

    #[OA\Patch(path: '/api/admin/private-networks/{id}', summary: 'Update a private network', tags: ['Admin - Private Networks'], parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))], responses: [new OA\Response(response: 200, description: 'Updated')])]
    public function update(Request $request, int $id): Response
    {
        $network = PrivateNetwork::getById($id);
        if (!$network) {
            return ApiResponse::error('Private network not found', 'PRIVATE_NETWORK_NOT_FOUND', 404);
        }
        $data = json_decode($request->getContent(), true);
        if (!is_array($data) || $data === []) {
            return ApiResponse::error('No data provided', 'NO_DATA_PROVIDED', 400);
        }
        [$fields, $error] = PrivateNetwork::validate($data, true);
        if ($error !== null || $fields === null) {
            return ApiResponse::error($error ?? 'Invalid private network', 'INVALID_PRIVATE_NETWORK', 400);
        }
        $subnet = $fields['subnet'] ?? $network['subnet'];
        $slicePrefix = (int) ($fields['slice_prefix'] ?? $network['slice_prefix']);
        $addressing = $subnet !== $network['subnet'] || $slicePrefix !== $network['slice_prefix'];
        if ($addressing && ($err = self::checkSubnet($subnet, $slicePrefix, $id)) !== null) {
            return ApiResponse::error($err, 'INVALID_SUBNET', 400);
        }
        if (isset($fields['slug']) && $fields['slug'] !== $network['slug'] && PrivateNetwork::getBySlug($fields['slug'])) {
            return ApiResponse::error('A private network with this slug already exists', 'PRIVATE_NETWORK_SLUG_TAKEN', 409);
        }
        if (($err = self::checkSpellConfigurations($fields)) !== null) {
            return ApiResponse::error($err, 'INVALID_SPELL_CONFIGURATIONS', 400);
        }
        if (array_intersect_key($data, array_flip(['owner_id', 'team_id', 'owner_uuid', 'team_uuid'])) !== []) {
            [$owner, $err] = self::ownerFields($data);
            if ($err !== null) {
                return ApiResponse::error($err, 'INVALID_OWNER', 400);
            }
            $fields = array_merge($fields, $owner);
        }
        if (!PrivateNetwork::update($id, $fields)) {
            return ApiResponse::error('Failed to update private network', 'PRIVATE_NETWORK_UPDATE_FAILED', 500);
        }
        $updated = PrivateNetwork::getById($id) ?? $network;
        if ($addressing) {
            PrivateNetwork::resetAddresses($updated);
        }
        $joined = 0;
        if (array_key_exists('spell_configuration_ids', $fields) || array_key_exists('auto_alias', $fields)) {
            $joined = FeatherProxyService::syncAutomaticNetwork($updated);
        }
        $push = FeatherProxyService::pushQuietly();
        self::log($request, 'update_private_network', 'Updated private network: ' . $updated['name']);

        return ApiResponse::success([
            'network' => self::details(PrivateNetwork::getById($id) ?? $updated, $request->attributes->get('user')),
            'auto_joined' => $joined,
            'push' => array_values($push),
        ], 'Private network updated successfully', 200);
    }

    #[OA\Delete(path: '/api/admin/private-networks/{id}', summary: 'Delete a private network', tags: ['Admin - Private Networks'], parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))], responses: [new OA\Response(response: 200, description: 'Deleted')])]
    public function delete(Request $request, int $id): Response
    {
        $network = PrivateNetwork::getById($id);
        if (!$network) {
            return ApiResponse::error('Private network not found', 'PRIVATE_NETWORK_NOT_FOUND', 404);
        }
        if (!PrivateNetwork::delete($id)) {
            return ApiResponse::error('Failed to delete private network', 'PRIVATE_NETWORK_DELETE_FAILED', 500);
        }
        $push = FeatherProxyService::pushQuietly();
        self::log($request, 'delete_private_network', 'Deleted private network: ' . $network['name']);

        return ApiResponse::success(['push' => array_values($push)], 'Private network deleted successfully', 200);
    }

    #[OA\Post(path: '/api/admin/private-networks/{id}/servers', summary: 'Attach a server to a private network', tags: ['Admin - Private Networks'], parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))], responses: [new OA\Response(response: 200, description: 'Attached')])]
    public function attachServer(Request $request, int $id): Response
    {
        $network = PrivateNetwork::getById($id);
        if (!$network) {
            return ApiResponse::error('Private network not found', 'PRIVATE_NETWORK_NOT_FOUND', 404);
        }
        $data = json_decode($request->getContent(), true);
        $serverId = is_array($data) && is_numeric($data['server_id'] ?? null) ? (int) $data['server_id'] : 0;
        $server = $serverId > 0 ? Server::getServerById($serverId) : null;
        $actor = $request->attributes->get('user');
        if (!$server || !NodeVisibilityService::canViewNode($actor, 'wings', (int) $server['node_id'])) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }
        $alias = self::alias($data['alias'] ?? null);
        if ($alias === false) {
            return ApiResponse::error('Alias must be a DNS label: lowercase letters, digits and dashes', 'INVALID_ALIAS', 400);
        }
        if (!PrivateNetwork::getMembership($id, $serverId) && PrivateNetwork::countForServer($serverId) >= PrivateNetwork::MAX_PER_SERVER) {
            return ApiResponse::error('A server can be in at most ' . PrivateNetwork::MAX_PER_SERVER . ' private networks', 'TOO_MANY_NETWORKS', 400);
        }
        [$membership, $err] = PrivateNetwork::attach($network, $server, $alias, false, isset($actor['id']) ? (int) $actor['id'] : null);
        if ($membership === null) {
            return ApiResponse::error($err ?? 'Failed to attach server', 'PRIVATE_NETWORK_ATTACH_FAILED', 400);
        }
        $push = FeatherProxyService::pushQuietly();
        self::log($request, 'attach_private_network', 'Attached server ' . $server['name'] . ' to private network ' . $network['name']);

        return ApiResponse::success([
            'network' => self::details(PrivateNetwork::getById($id) ?? $network, $actor),
            'mesh_ready' => NodeMeshKey::isActive((int) $server['node_id']),
            'push' => array_values($push),
        ], 'Server attached successfully', 200);
    }

    #[OA\Delete(path: '/api/admin/private-networks/{id}/servers/{serverId}', summary: 'Detach a server from a private network', tags: ['Admin - Private Networks'], parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')), new OA\Parameter(name: 'serverId', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))], responses: [new OA\Response(response: 200, description: 'Detached')])]
    public function detachServer(Request $request, int $id, int $serverId): Response
    {
        $network = PrivateNetwork::getById($id);
        if (!$network) {
            return ApiResponse::error('Private network not found', 'PRIVATE_NETWORK_NOT_FOUND', 404);
        }
        if (!PrivateNetwork::getMembership($id, $serverId)) {
            return ApiResponse::error('Server is not in this network', 'NOT_A_MEMBER', 404);
        }
        PrivateNetwork::detach($id, $serverId);
        $push = FeatherProxyService::pushQuietly();
        self::log($request, 'detach_private_network', 'Detached server ' . $serverId . ' from private network ' . $network['name']);

        return ApiResponse::success([
            'network' => self::details(PrivateNetwork::getById($id) ?? $network, $request->attributes->get('user')),
            'push' => array_values($push),
        ], 'Server detached successfully', 200);
    }

    #[OA\Get(path: '/api/admin/featherproxy/nodes', summary: 'Nodes of the FeatherProxy mesh', tags: ['Admin - Private Networks'], responses: [new OA\Response(response: 200, description: 'Nodes')])]
    public function nodes(Request $request): Response
    {
        $actor = $request->attributes->get('user');
        $keys = [];
        foreach (NodeMeshKey::all() as $key) {
            $keys[$key['node_id']] = $key;
        }
        $nodes = [];
        foreach (Node::getAllNodes() as $node) {
            $nodeId = (int) $node['id'];
            if (!NodeVisibilityService::canViewNode($actor, 'wings', $nodeId)) {
                continue;
            }
            $nodes[] = [
                'id' => $nodeId,
                'uuid' => (string) $node['uuid'],
                'name' => (string) $node['name'],
                'fqdn' => (string) $node['fqdn'],
                'mesh' => $keys[$nodeId] ?? null,
                'wings_supported' => DaemonFeatureProbe::cachedForNode($node) !== null ? DaemonFeatureProbe::has($node, DaemonFeatureProbe::PRIVATE_NETWORKS) : null,
                'suggested_endpoint' => $node['fqdn'] . ':51830',
            ];
        }

        return ApiResponse::success(['nodes' => $nodes, 'revision' => FeatherProxyService::revision(), 'mesh_subnet' => Ipam::MESH_SUBNET], 'Nodes fetched successfully', 200);
    }

    #[OA\Patch(path: '/api/admin/featherproxy/nodes/{id}', summary: 'Change the FeatherProxy settings of a node', tags: ['Admin - Private Networks'], parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))], responses: [new OA\Response(response: 200, description: 'Updated')])]
    public function updateNode(Request $request, int $id): Response
    {
        $node = Node::getNodeById($id);
        if (!$node || !NodeVisibilityService::canViewNode($request->attributes->get('user'), 'wings', $id)) {
            return ApiResponse::error('Node not found', 'NODE_NOT_FOUND', 404);
        }
        $data = json_decode($request->getContent(), true);
        if (!is_array($data)) {
            return ApiResponse::error('Invalid JSON in request body', 'INVALID_JSON', 400);
        }
        $fields = [];
        if (array_key_exists('enabled', $data)) {
            $fields['enabled'] = (bool) $data['enabled'];
        }
        if (array_key_exists('endpoint', $data)) {
            $endpoint = trim((string) ($data['endpoint'] ?? ''));
            if ($endpoint !== '' && !Ipam::isEndpoint($endpoint)) {
                return ApiResponse::error('Endpoint must be host:port', 'INVALID_ENDPOINT', 400);
            }
            $fields['endpoint'] = $endpoint === '' ? null : $endpoint;
        }
        if (array_key_exists('relay', $data)) {
            $fields['relay'] = (bool) $data['relay'];
        }
        if (array_key_exists('via_node_id', $data)) {
            $via = $data['via_node_id'];
            if ($via !== null && $via !== '' && (!is_numeric($via) || (int) $via === $id || !Node::getNodeById((int) $via))) {
                return ApiResponse::error('Relay node not found', 'INVALID_RELAY', 400);
            }
            $fields['via_node_id'] = $via === null || $via === '' ? null : (int) $via;
        }
        if (array_key_exists('keepalive', $data)) {
            $keepalive = (int) $data['keepalive'];
            if ($keepalive < 0 || $keepalive > 3600) {
                return ApiResponse::error('Keepalive must be between 0 and 3600 seconds', 'INVALID_KEEPALIVE', 400);
            }
            $fields['keepalive'] = $keepalive;
        }
        if (array_key_exists('public_key', $data)) {
            $key = trim((string) ($data['public_key'] ?? ''));
            if ($key !== '' && !Ipam::isWireGuardKey($key)) {
                return ApiResponse::error('Public key must be a WireGuard key', 'INVALID_PUBLIC_KEY', 400);
            }
            $fields['public_key'] = $key === '' ? null : $key;
        }
        if (!NodeMeshKey::upsert($id, $fields)) {
            return ApiResponse::error('Failed to save node settings', 'NODE_MESH_UPDATE_FAILED', 500);
        }
        $refresh = null;
        $key = NodeMeshKey::getByNodeId($id);
        if ($key !== null && $key['enabled'] && $key['public_key'] === null) {
            $refresh = FeatherProxyService::refreshNode($node);
        }
        $push = FeatherProxyService::pushQuietly();
        self::log($request, 'update_featherproxy_node', 'Updated FeatherProxy settings of node ' . $node['name']);

        return ApiResponse::success([
            'mesh' => NodeMeshKey::getByNodeId($id),
            'refresh' => $refresh,
            'push' => array_values($push),
        ], 'Node settings saved', 200);
    }

    #[OA\Post(path: '/api/admin/featherproxy/nodes/{id}/refresh', summary: 'Read the key and version of a node\'s agent', tags: ['Admin - Private Networks'], parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))], responses: [new OA\Response(response: 200, description: 'Refreshed')])]
    public function refreshNode(Request $request, int $id): Response
    {
        $node = Node::getNodeById($id);
        if (!$node || !NodeVisibilityService::canViewNode($request->attributes->get('user'), 'wings', $id)) {
            return ApiResponse::error('Node not found', 'NODE_NOT_FOUND', 404);
        }
        $result = FeatherProxyService::refreshNode($node);
        if (!$result['ok']) {
            return ApiResponse::error('Could not reach the FeatherProxy agent: ' . ($result['error'] ?? 'unknown error'), 'FEATHERPROXY_UNREACHABLE', 502);
        }
        $push = $result['key_changed'] ? FeatherProxyService::pushQuietly() : [];

        return ApiResponse::success([
            'mesh' => NodeMeshKey::getByNodeId($id),
            'system' => $result['system'],
            'push' => array_values($push),
        ], 'Node refreshed', 200);
    }

    #[OA\Get(path: '/api/admin/featherproxy/nodes/{id}/config', summary: 'Agent configuration for a node', tags: ['Admin - Private Networks'], parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))], responses: [new OA\Response(response: 200, description: 'Configuration')])]
    public function nodeConfig(Request $request, int $id): Response
    {
        $node = Node::getNodeById($id);
        if (!$node || !NodeVisibilityService::canViewNode($request->attributes->get('user'), 'wings', $id)) {
            return ApiResponse::error('Node not found', 'NODE_NOT_FOUND', 404);
        }

        return ApiResponse::success([
            'config_yaml' => FeatherProxyService::agentConfig($node, AppUrlHelper::wingsRemoteUrl()),
            'path' => '/etc/featherproxy/config.yml',
            'wings_snippet' => "featherproxy:\n  enabled: true\n  url: http://127.0.0.1:8443\n  config_file: /etc/featherproxy/config.yml\n",
        ], 'Configuration generated', 200);
    }

    #[OA\Post(path: '/api/admin/featherproxy/push', summary: 'Push the topology to every node', tags: ['Admin - Private Networks'], responses: [new OA\Response(response: 200, description: 'Pushed')])]
    public function push(Request $request): Response
    {
        $results = FeatherProxyService::push();
        self::log($request, 'push_featherproxy', 'Pushed FeatherProxy topology to ' . count($results) . ' node(s)');

        return ApiResponse::success(['revision' => FeatherProxyService::revision(), 'push' => array_values($results)], 'Topology pushed', 200);
    }

    #[OA\Get(path: '/api/admin/featherproxy/topology', summary: 'The topology document as nodes get it', tags: ['Admin - Private Networks'], responses: [new OA\Response(response: 200, description: 'Topology')])]
    public function topology(Request $request): Response
    {
        return ApiResponse::success(['topology' => FeatherProxyService::topology()], 'Topology built', 200);
    }

    #[OA\Get(path: '/api/admin/featherproxy/proxies', summary: 'List L4 proxies', tags: ['Admin - Private Networks'], responses: [new OA\Response(response: 200, description: 'Proxies')])]
    public function proxies(Request $request): Response
    {
        $actor = $request->attributes->get('user');

        return ApiResponse::success(['proxies' => array_values(array_filter(
            PrivateNetworkProxy::all(),
            static fn ($p) => NodeVisibilityService::canViewNode($actor, 'wings', $p['node_id'])
        ))], 'Proxies fetched successfully', 200);
    }

    #[OA\Put(path: '/api/admin/featherproxy/proxies', summary: 'Create an L4 proxy', tags: ['Admin - Private Networks'], responses: [new OA\Response(response: 201, description: 'Created')])]
    public function createProxy(Request $request): Response
    {
        $data = json_decode($request->getContent(), true);
        if (!is_array($data)) {
            return ApiResponse::error('Invalid JSON in request body', 'INVALID_JSON', 400);
        }
        [$fields, $error] = PrivateNetworkProxy::validate($data);
        if ($error !== null || $fields === null) {
            return ApiResponse::error($error ?? 'Invalid proxy', 'INVALID_PROXY', 400);
        }
        $actor = $request->attributes->get('user');
        if (!Node::getNodeById($fields['node_id']) || !NodeVisibilityService::canViewNode($actor, 'wings', $fields['node_id'])) {
            return ApiResponse::error('Node not found', 'NODE_NOT_FOUND', 404);
        }
        if (!PrivateNetwork::getMembership($fields['network_id'], $fields['server_id'])) {
            return ApiResponse::error('The target server is not in that network', 'NOT_A_MEMBER', 400);
        }
        if (PrivateNetworkProxy::listenTaken($fields['node_id'], $fields['protocol'], $fields['listen_ip'], $fields['listen_port'])) {
            return ApiResponse::error('Another proxy already listens on this port', 'PROXY_PORT_TAKEN', 409);
        }
        $id = PrivateNetworkProxy::create($fields);
        if (!$id) {
            return ApiResponse::error('Failed to create proxy', 'PROXY_CREATE_FAILED', 500);
        }
        $push = FeatherProxyService::pushQuietly();
        self::log($request, 'create_featherproxy_proxy', 'Created L4 proxy on port ' . $fields['listen_port']);

        return ApiResponse::success(['proxy' => PrivateNetworkProxy::getById($id), 'push' => array_values($push)], 'Proxy created', 201);
    }

    #[OA\Delete(path: '/api/admin/featherproxy/proxies/{id}', summary: 'Delete an L4 proxy', tags: ['Admin - Private Networks'], parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))], responses: [new OA\Response(response: 200, description: 'Deleted')])]
    public function deleteProxy(Request $request, int $id): Response
    {
        $proxy = PrivateNetworkProxy::getById($id);
        if (!$proxy || !NodeVisibilityService::canViewNode($request->attributes->get('user'), 'wings', $proxy['node_id'])) {
            return ApiResponse::error('Proxy not found', 'PROXY_NOT_FOUND', 404);
        }
        PrivateNetworkProxy::delete($id);
        $push = FeatherProxyService::pushQuietly();
        self::log($request, 'delete_featherproxy_proxy', 'Deleted L4 proxy on port ' . $proxy['listen_port']);

        return ApiResponse::success(['push' => array_values($push)], 'Proxy deleted', 200);
    }

    /** Subnet checks shared by create and update. */
    public static function checkSubnet(string $subnet, int $slicePrefix, ?int $exceptId = null): ?string
    {
        if (($err = Ipam::validateNetwork($subnet, $slicePrefix)) !== null) {
            return $err;
        }
        $other = PrivateNetwork::findOverlapping($subnet, $exceptId);
        if ($other !== null) {
            return 'Subnet overlaps the network ' . $other['name'] . ' (' . $other['subnet'] . ')';
        }

        return null;
    }

    /**
     * Alias from a request: null when empty, false when not valid.
     */
    public static function alias(mixed $value): string | false | null
    {
        $alias = strtolower(trim((string) ($value ?? '')));
        if ($alias === '') {
            return null;
        }

        return Ipam::isLabel($alias) ? $alias : false;
    }

    private static function details(array $network, ?array $actor): array
    {
        $slices = PrivateNetwork::getSlices($network['id']);
        $network['members'] = array_values(array_filter(
            PrivateNetwork::getMembers($network['id']),
            static fn ($m) => NodeVisibilityService::canViewNode($actor, 'wings', $m['node_id'])
        ));
        foreach ($network['members'] as &$member) {
            $slice = $slices[$member['node_id']] ?? null;
            $member['gateway'] = $slice !== null ? Ipam::gateway($slice) : null;
            $member['hostname'] = $member['server_uuid'] . '.internal';
            $member['mesh_ready'] = NodeMeshKey::isActive($member['node_id']);
        }
        unset($member);
        $network['slices'] = [];
        foreach ($slices as $nodeId => $slice) {
            $network['slices'][] = ['node_id' => $nodeId, 'slice' => $slice, 'gateway' => Ipam::gateway($slice)];
        }
        $network['capacity'] = [
            'nodes' => Ipam::sliceCount($network['subnet'], $network['slice_prefix']),
            'per_node' => max(0, Ipam::size($network['slice_prefix']) - 3),
        ];
        if ($network['owner_id'] !== null) {
            $owner = User::getUserById($network['owner_id']);
            $network['owner'] = $owner ? ['id' => (int) $owner['id'], 'uuid' => (string) $owner['uuid'], 'username' => (string) $owner['username']] : null;
        }
        if ($network['team_id'] !== null) {
            $team = Team::getById($network['team_id']);
            $network['team'] = $team ? ['id' => (int) $team['id'], 'uuid' => (string) $team['uuid'], 'name' => (string) $team['name']] : null;
        }

        return $network;
    }

    /**
     * owner_id / team_id from an admin request. At most one of them.
     *
     * @return array{0: array{owner_id: int|null, team_id: int|null}, 1: string|null}
     */
    private static function ownerFields(array $data): array
    {
        $none = ['owner_id' => null, 'team_id' => null];
        $ownerId = isset($data['owner_id']) && $data['owner_id'] !== '' ? $data['owner_id'] : null;
        $teamId = isset($data['team_id']) && $data['team_id'] !== '' ? $data['team_id'] : null;
        // The admin user and team lists give UUIDs, so accept those as well.
        if ($ownerId === null && is_string($data['owner_uuid'] ?? null) && $data['owner_uuid'] !== '') {
            $user = User::getUserByUuid($data['owner_uuid']);
            if (!$user) {
                return [$none, 'Owner not found'];
            }
            $ownerId = (int) $user['id'];
        }
        if ($teamId === null && is_string($data['team_uuid'] ?? null) && $data['team_uuid'] !== '') {
            $team = Team::getByUuid($data['team_uuid']);
            if (!$team) {
                return [$none, 'Team not found'];
            }
            $teamId = (int) $team['id'];
        }
        if ($ownerId !== null && $teamId !== null) {
            return [$none, 'A network belongs to a user or to a team, not both'];
        }
        if ($ownerId !== null && (!is_numeric($ownerId) || !User::getUserById((int) $ownerId))) {
            return [$none, 'Owner not found'];
        }
        if ($teamId !== null && (!is_numeric($teamId) || !Team::getById((int) $teamId))) {
            return [$none, 'Team not found'];
        }

        return [['owner_id' => $ownerId !== null ? (int) $ownerId : null, 'team_id' => $teamId !== null ? (int) $teamId : null], null];
    }

    private static function checkSpellConfigurations(array $fields): ?string
    {
        foreach ($fields['spell_configuration_ids'] ?? [] as $configId) {
            if (!\App\Chat\SpellConfigurationOverride::getById($configId)) {
                return 'Spell configuration ' . $configId . ' not found';
            }
        }

        return null;
    }

    private static function log(Request $request, string $name, string $context): void
    {
        $actor = $request->attributes->get('user');
        Activity::createActivity([
            'user_uuid' => $actor['uuid'] ?? null,
            'name' => $name,
            'context' => $context,
            'ip_address' => CloudFlareRealIP::getRealIP(),
        ]);
    }
}
