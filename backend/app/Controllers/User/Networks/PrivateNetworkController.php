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

namespace App\Controllers\User\Networks;

use App\Chat\Team;
use App\Chat\TeamActivity;
use App\Chat\PrivateNetwork;
use App\Helpers\ApiResponse;
use OpenApi\Attributes as OA;
use App\Services\FeatherProxy\Ipam;
use App\Services\FeatherProxy\NetworkAccess;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use App\Services\FeatherProxy\FeatherProxyService;

/**
 * A user's own private networks and the networks of the teams where they may manage networks.
 */
class PrivateNetworkController
{
    /** Personal networks one user may own. */
    public const MAX_PER_USER = 10;

    /** Networks one team may own. */
    public const MAX_PER_TEAM = 25;

    #[OA\Get(path: '/api/user/private-networks', summary: 'My private networks', tags: ['User - Private Networks'], responses: [new OA\Response(response: 200, description: 'Networks')])]
    public function index(Request $request): Response
    {
        $userId = self::userId($request);
        $teamIds = NetworkAccess::managedTeamIds($userId);
        $networks = [];
        foreach (PrivateNetwork::listForUser($userId, $teamIds) as $network) {
            $networks[] = self::publicFields($network);
        }

        return ApiResponse::success([
            'networks' => $networks,
            'teams' => NetworkAccess::managedTeams($userId),
            'limits' => ['personal' => self::MAX_PER_USER, 'team' => self::MAX_PER_TEAM],
        ], 'Private networks retrieved', 200);
    }

    #[OA\Get(path: '/api/user/private-networks/{uuid}', summary: 'Show one of my private networks', tags: ['User - Private Networks'], parameters: [new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string'))], responses: [new OA\Response(response: 200, description: 'Network')])]
    public function show(Request $request, string $uuid): Response
    {
        $network = $this->manageable($request, $uuid);
        if ($network instanceof Response) {
            return $network;
        }
        $out = self::publicFields($network);
        $out['rules'] = $network['rules'];
        $slices = PrivateNetwork::getSlices($network['id']);
        $out['members'] = array_map(static fn (array $m) => [
            'server_uuid_short' => $m['server_uuid_short'],
            'server_name' => $m['server_name'],
            'alias' => $m['alias'],
            'ip' => $m['ip'],
            'automatic' => $m['automatic'],
            'gateway' => isset($slices[$m['node_id']]) ? Ipam::gateway($slices[$m['node_id']]) : null,
            'hostname' => $m['server_uuid'] . '.internal',
        ], PrivateNetwork::getMembers($network['id']));

        return ApiResponse::success(['network' => $out], 'Private network retrieved', 200);
    }

    #[OA\Put(path: '/api/user/private-networks', summary: 'Create a private network', tags: ['User - Private Networks'], responses: [new OA\Response(response: 201, description: 'Created')])]
    public function create(Request $request): Response
    {
        $userId = self::userId($request);
        $data = json_decode($request->getContent(), true);
        if (!is_array($data)) {
            return ApiResponse::error('Invalid JSON in request body', 'INVALID_JSON', 400);
        }
        // Users choose the name, slug, description, policy and rules; addressing and automatic
        // membership stay with admins.
        $data = array_intersect_key($data, array_flip(['name', 'slug', 'description', 'policy', 'rules', 'team_uuid']));
        [$fields, $error] = PrivateNetwork::validate($data);
        if ($error !== null || $fields === null) {
            return ApiResponse::error($error ?? 'Invalid private network', 'INVALID_PRIVATE_NETWORK', 400);
        }
        $ownerId = $userId;
        $teamId = null;
        $team = null;
        if (!empty($data['team_uuid'])) {
            $team = Team::getByUuid((string) $data['team_uuid']);
            if (!$team || !in_array((int) $team['id'], NetworkAccess::managedTeamIds($userId), true)) {
                return ApiResponse::error('Team not found', 'TEAM_NOT_FOUND', 404);
            }
            $ownerId = null;
            $teamId = (int) $team['id'];
        }
        $count = 0;
        foreach (PrivateNetwork::all() as $existing) {
            if (($teamId !== null && $existing['team_id'] === $teamId) || ($teamId === null && $existing['owner_id'] === $userId)) {
                ++$count;
            }
        }
        $max = $teamId !== null ? self::MAX_PER_TEAM : self::MAX_PER_USER;
        if ($count >= $max) {
            return ApiResponse::error('You can have at most ' . $max . ' private networks here', 'TOO_MANY_PRIVATE_NETWORKS', 400);
        }
        if (PrivateNetwork::getBySlug($fields['slug'])) {
            $fields['slug'] = Ipam::toLabel(substr($fields['slug'], 0, 50) . '-' . bin2hex(random_bytes(3)));
        }
        $fields['subnet'] = Ipam::nextSubnet(PrivateNetwork::allSubnets());
        $fields['slice_prefix'] = Ipam::DEFAULT_SLICE_PREFIX;
        if ($fields['subnet'] === null) {
            return ApiResponse::error('No free address range is left for a new network', 'NO_FREE_SUBNET', 400);
        }
        $id = PrivateNetwork::create(array_merge($fields, ['owner_id' => $ownerId, 'team_id' => $teamId]));
        if (!$id) {
            return ApiResponse::error('Failed to create private network', 'PRIVATE_NETWORK_CREATE_FAILED', 500);
        }
        if ($team !== null) {
            TeamActivity::log((int) $team['id'], $userId, 'team.network.create', ['name' => $fields['name']]);
        }
        $network = PrivateNetwork::getById($id);

        return ApiResponse::success(['network' => $network ? self::publicFields($network) : null], 'Private network created', 201);
    }

    #[OA\Patch(path: '/api/user/private-networks/{uuid}', summary: 'Update one of my private networks', tags: ['User - Private Networks'], parameters: [new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string'))], responses: [new OA\Response(response: 200, description: 'Updated')])]
    public function update(Request $request, string $uuid): Response
    {
        $network = $this->manageable($request, $uuid);
        if ($network instanceof Response) {
            return $network;
        }
        $data = json_decode($request->getContent(), true);
        if (!is_array($data) || $data === []) {
            return ApiResponse::error('No data provided', 'NO_DATA_PROVIDED', 400);
        }
        $data = array_intersect_key($data, array_flip(['name', 'slug', 'description', 'policy', 'rules']));
        [$fields, $error] = PrivateNetwork::validate($data, true);
        if ($error !== null || $fields === null) {
            return ApiResponse::error($error ?? 'Invalid private network', 'INVALID_PRIVATE_NETWORK', 400);
        }
        if (isset($fields['slug']) && $fields['slug'] !== $network['slug'] && PrivateNetwork::getBySlug($fields['slug'])) {
            return ApiResponse::error('A private network with this slug already exists', 'PRIVATE_NETWORK_SLUG_TAKEN', 409);
        }
        if (!PrivateNetwork::update($network['id'], $fields)) {
            return ApiResponse::error('Failed to update private network', 'PRIVATE_NETWORK_UPDATE_FAILED', 500);
        }
        FeatherProxyService::pushQuietly();
        $updated = PrivateNetwork::getById($network['id']) ?? $network;

        return ApiResponse::success(['network' => self::publicFields($updated)], 'Private network updated', 200);
    }

    #[OA\Delete(path: '/api/user/private-networks/{uuid}', summary: 'Delete one of my private networks', tags: ['User - Private Networks'], parameters: [new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string'))], responses: [new OA\Response(response: 200, description: 'Deleted')])]
    public function delete(Request $request, string $uuid): Response
    {
        $network = $this->manageable($request, $uuid);
        if ($network instanceof Response) {
            return $network;
        }
        if (!PrivateNetwork::delete($network['id'])) {
            return ApiResponse::error('Failed to delete private network', 'PRIVATE_NETWORK_DELETE_FAILED', 500);
        }
        if ($network['team_id'] !== null) {
            TeamActivity::log($network['team_id'], self::userId($request), 'team.network.delete', ['name' => $network['name']]);
        }
        FeatherProxyService::pushQuietly();

        return ApiResponse::success([], 'Private network deleted', 200);
    }

    private function manageable(Request $request, string $uuid): array | Response
    {
        $network = PrivateNetwork::getByUuid($uuid);
        if (!$network || !NetworkAccess::canManage(self::userId($request), $network)) {
            return ApiResponse::error('Private network not found', 'PRIVATE_NETWORK_NOT_FOUND', 404);
        }

        return $network;
    }

    private static function userId(Request $request): int
    {
        $user = $request->attributes->get('user');

        return (int) ($user['id'] ?? 0);
    }

    private static function publicFields(array $network): array
    {
        return [
            'uuid' => $network['uuid'],
            'name' => $network['name'],
            'slug' => $network['slug'],
            'domain' => $network['domain'],
            'description' => $network['description'],
            'subnet' => $network['subnet'],
            'policy' => $network['policy'],
            'rule_count' => count($network['rules']),
            'scope' => $network['team_id'] !== null ? 'team' : 'personal',
            'team_name' => $network['team_name'] ?? null,
            'member_count' => $network['member_count'] ?? count(PrivateNetwork::getMembers($network['id'])),
            'created_at' => $network['created_at'],
        ];
    }
}
