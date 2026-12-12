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

namespace App\Controllers\User\Dashboard;

use App\Chat\Server;
use App\Helpers\ApiResponse;
use App\Chat\UserServerGroup;
use App\Helpers\FeatureFlags;
use OpenApi\Attributes as OA;
use App\Helpers\ServerGateway;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Dashboard server groups stored on the panel, so they are the same on every device.
 */
class ServerGroupsController
{
    #[OA\Get(path: '/api/user/server-groups', summary: 'List my server groups', tags: ['User - Server Groups'], responses: [new OA\Response(response: 200, description: 'Groups')])]
    public function index(Request $request): Response
    {
        $disabled = FeatureFlags::check(FeatureFlags::SERVER_GROUPS);
        if ($disabled !== null) {
            return $disabled;
        }

        $user = $request->attributes->get('user');

        return ApiResponse::success(['groups' => $this->present($user)], 'Server groups fetched successfully', 200);
    }

    #[OA\Post(path: '/api/user/server-groups', summary: 'Create a server group', tags: ['User - Server Groups'], responses: [new OA\Response(response: 201, description: 'Created'), new OA\Response(response: 422, description: 'Invalid data')])]
    public function store(Request $request): Response
    {
        $disabled = FeatureFlags::check(FeatureFlags::SERVER_GROUPS);
        if ($disabled !== null) {
            return $disabled;
        }

        $user = $request->attributes->get('user');
        $body = $this->body($request);
        if ($body === null) {
            return ApiResponse::error('Invalid JSON body', 'INVALID_JSON', 400);
        }
        $name = $this->validName($body['name'] ?? null);
        if ($name === null) {
            return ApiResponse::error('Group name is required (max 100 characters)', 'INVALID_GROUP_NAME', 422);
        }
        $color = $body['color'] ?? null;
        if (!$this->validColor($color)) {
            return ApiResponse::error('Color must be a hex color such as #22c55e', 'INVALID_GROUP_COLOR', 422);
        }
        if (UserServerGroup::countForUser((int) $user['id']) >= UserServerGroup::MAX_GROUPS) {
            return ApiResponse::error('You can create up to ' . UserServerGroup::MAX_GROUPS . ' groups', 'SERVER_GROUP_LIMIT', 422);
        }
        $id = UserServerGroup::create((int) $user['id'], $name, $color === '' ? null : $color);
        if (isset($body['servers']) && is_array($body['servers'])) {
            $serverIds = $this->resolveServers($user, $body['servers']);
            if ($serverIds instanceof Response) {
                UserServerGroup::delete($id, (int) $user['id']);

                return $serverIds;
            }
            UserServerGroup::setServers($id, $serverIds);
        }

        return ApiResponse::success(['group' => $this->presentOne($user, $id), 'groups' => $this->present($user)], 'Server group created successfully', 201);
    }

    #[OA\Patch(path: '/api/user/server-groups/{id}', summary: 'Rename, recolor or move a server group', tags: ['User - Server Groups'], parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))], responses: [new OA\Response(response: 200, description: 'Updated'), new OA\Response(response: 404, description: 'Not found')])]
    public function update(Request $request, int $id): Response
    {
        $disabled = FeatureFlags::check(FeatureFlags::SERVER_GROUPS);
        if ($disabled !== null) {
            return $disabled;
        }

        $user = $request->attributes->get('user');
        if (UserServerGroup::findForUser($id, (int) $user['id']) === null) {
            return ApiResponse::error('Server group not found', 'SERVER_GROUP_NOT_FOUND', 404);
        }
        $body = $this->body($request);
        if ($body === null) {
            return ApiResponse::error('Invalid JSON body', 'INVALID_JSON', 400);
        }
        $fields = [];
        if (array_key_exists('name', $body)) {
            $name = $this->validName($body['name']);
            if ($name === null) {
                return ApiResponse::error('Group name is required (max 100 characters)', 'INVALID_GROUP_NAME', 422);
            }
            $fields['name'] = $name;
        }
        if (array_key_exists('color', $body)) {
            if (!$this->validColor($body['color'])) {
                return ApiResponse::error('Color must be a hex color such as #22c55e', 'INVALID_GROUP_COLOR', 422);
            }
            $fields['color'] = $body['color'] === '' ? null : $body['color'];
        }
        if (array_key_exists('sort_order', $body)) {
            if (!is_int($body['sort_order']) || $body['sort_order'] < 0 || $body['sort_order'] > 100000) {
                return ApiResponse::error('sort_order must be a positive number', 'INVALID_SORT_ORDER', 422);
            }
            $fields['sort_order'] = $body['sort_order'];
        }
        UserServerGroup::update($id, (int) $user['id'], $fields);

        return ApiResponse::success(['group' => $this->presentOne($user, $id), 'groups' => $this->present($user)], 'Server group updated successfully', 200);
    }

    #[OA\Delete(path: '/api/user/server-groups/{id}', summary: 'Delete a server group', description: 'Servers stay untouched; only the group goes.', tags: ['User - Server Groups'], parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))], responses: [new OA\Response(response: 200, description: 'Deleted'), new OA\Response(response: 404, description: 'Not found')])]
    public function destroy(Request $request, int $id): Response
    {
        $disabled = FeatureFlags::check(FeatureFlags::SERVER_GROUPS);
        if ($disabled !== null) {
            return $disabled;
        }

        $user = $request->attributes->get('user');
        if (!UserServerGroup::delete($id, (int) $user['id'])) {
            return ApiResponse::error('Server group not found', 'SERVER_GROUP_NOT_FOUND', 404);
        }

        return ApiResponse::success(['groups' => $this->present($user)], 'Server group deleted successfully', 200);
    }

    #[OA\Put(path: '/api/user/server-groups/{id}/servers', summary: 'Replace the servers of a group', tags: ['User - Server Groups'], parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))], responses: [new OA\Response(response: 200, description: 'Updated')])]
    public function setServers(Request $request, int $id): Response
    {
        $disabled = FeatureFlags::check(FeatureFlags::SERVER_GROUPS);
        if ($disabled !== null) {
            return $disabled;
        }

        $user = $request->attributes->get('user');
        if (UserServerGroup::findForUser($id, (int) $user['id']) === null) {
            return ApiResponse::error('Server group not found', 'SERVER_GROUP_NOT_FOUND', 404);
        }
        $body = $this->body($request);
        if ($body === null || !isset($body['servers']) || !is_array($body['servers'])) {
            return ApiResponse::error('servers must be a list of server identifiers', 'INVALID_SERVERS', 422);
        }
        $serverIds = $this->resolveServers($user, $body['servers']);
        if ($serverIds instanceof Response) {
            return $serverIds;
        }
        UserServerGroup::setServers($id, $serverIds);

        return ApiResponse::success(['group' => $this->presentOne($user, $id), 'groups' => $this->present($user)], 'Server group updated successfully', 200);
    }

    #[OA\Post(path: '/api/user/server-groups/{id}/servers', summary: 'Add a server to a group', tags: ['User - Server Groups'], parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))], responses: [new OA\Response(response: 200, description: 'Added')])]
    public function attach(Request $request, int $id): Response
    {
        $disabled = FeatureFlags::check(FeatureFlags::SERVER_GROUPS);
        if ($disabled !== null) {
            return $disabled;
        }

        $user = $request->attributes->get('user');
        if (UserServerGroup::findForUser($id, (int) $user['id']) === null) {
            return ApiResponse::error('Server group not found', 'SERVER_GROUP_NOT_FOUND', 404);
        }
        $body = $this->body($request);
        $serverIds = $this->resolveServers($user, [$body['server'] ?? null]);
        if ($serverIds instanceof Response) {
            return $serverIds;
        }
        if (UserServerGroup::serverCount($id) >= UserServerGroup::MAX_SERVERS_PER_GROUP) {
            return ApiResponse::error('A group can hold up to ' . UserServerGroup::MAX_SERVERS_PER_GROUP . ' servers', 'SERVER_GROUP_FULL', 422);
        }
        UserServerGroup::attach($id, $serverIds[0]);

        return ApiResponse::success(['group' => $this->presentOne($user, $id), 'groups' => $this->present($user)], 'Server added to group', 200);
    }

    #[OA\Delete(path: '/api/user/server-groups/{id}/servers/{server}', summary: 'Remove a server from a group', tags: ['User - Server Groups'], parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')), new OA\Parameter(name: 'server', in: 'path', required: true, schema: new OA\Schema(type: 'string'))], responses: [new OA\Response(response: 200, description: 'Removed')])]
    public function detach(Request $request, int $id, string $server): Response
    {
        $disabled = FeatureFlags::check(FeatureFlags::SERVER_GROUPS);
        if ($disabled !== null) {
            return $disabled;
        }

        $user = $request->attributes->get('user');
        if (UserServerGroup::findForUser($id, (int) $user['id']) === null) {
            return ApiResponse::error('Server group not found', 'SERVER_GROUP_NOT_FOUND', 404);
        }
        $row = $this->findServer($server);
        if ($row !== null) {
            UserServerGroup::detach($id, (int) $row['id']);
        }

        return ApiResponse::success(['group' => $this->presentOne($user, $id), 'groups' => $this->present($user)], 'Server removed from group', 200);
    }

    #[OA\Put(path: '/api/user/server-groups/order', summary: 'Reorder my server groups', tags: ['User - Server Groups'], responses: [new OA\Response(response: 200, description: 'Reordered')])]
    public function reorder(Request $request): Response
    {
        $disabled = FeatureFlags::check(FeatureFlags::SERVER_GROUPS);
        if ($disabled !== null) {
            return $disabled;
        }

        $user = $request->attributes->get('user');
        $body = $this->body($request);
        if ($body === null || !isset($body['ids']) || !is_array($body['ids']) || count($body['ids']) > UserServerGroup::MAX_GROUPS) {
            return ApiResponse::error('ids must be a list of group ids', 'INVALID_GROUP_ORDER', 422);
        }
        $ids = [];
        foreach ($body['ids'] as $id) {
            if (!is_int($id) || $id <= 0) {
                return ApiResponse::error('ids must be a list of group ids', 'INVALID_GROUP_ORDER', 422);
            }
            $ids[] = $id;
        }
        UserServerGroup::reorder((int) $user['id'], $ids);

        return ApiResponse::success(['groups' => $this->present($user)], 'Server groups reordered', 200);
    }

    /**
     * @param array<string, mixed> $user
     *
     * @return list<array<string, mixed>>
     */
    private function present(array $user): array
    {
        $out = [];
        $access = [];
        foreach (UserServerGroup::forUser((int) $user['id']) as $group) {
            $servers = [];
            foreach ($group['servers'] as $row) {
                $uuid = (string) $row['uuid'];
                $access[$uuid] ??= ServerGateway::canUserAccessServer((string) $user['uuid'], $uuid, $user);
                if (!$access[$uuid]) {
                    continue;
                }
                $servers[] = ['id' => (int) $row['id'], 'uuid' => $uuid, 'uuid_short' => (string) $row['uuidShort'], 'name' => (string) $row['name']];
            }
            unset($group['user_id']);
            $group['servers'] = $servers;
            $group['server_uuids'] = array_column($servers, 'uuid_short');
            $out[] = $group;
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $user
     *
     * @return array<string, mixed>|null
     */
    private function presentOne(array $user, int $id): ?array
    {
        foreach ($this->present($user) as $group) {
            if ($group['id'] === $id) {
                return $group;
            }
        }

        return null;
    }

    /**
     * Server ids for identifiers (uuidShort or uuid) the user can access.
     *
     * @param array<string, mixed> $user
     * @param array<mixed> $identifiers
     *
     * @return list<int>|Response
     */
    private function resolveServers(array $user, array $identifiers): array | Response
    {
        if (count($identifiers) > UserServerGroup::MAX_SERVERS_PER_GROUP) {
            return ApiResponse::error('A group can hold up to ' . UserServerGroup::MAX_SERVERS_PER_GROUP . ' servers', 'SERVER_GROUP_FULL', 422);
        }
        $ids = [];
        foreach ($identifiers as $identifier) {
            if (!is_string($identifier) || $identifier === '') {
                return ApiResponse::error('Server identifiers must be strings', 'INVALID_SERVERS', 422);
            }
            $server = $this->findServer($identifier);
            if ($server === null || !ServerGateway::canUserAccessServer((string) $user['uuid'], (string) $server['uuid'], $user, $server)) {
                return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
            }
            $ids[] = (int) $server['id'];
        }

        return array_values(array_unique($ids));
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findServer(string $identifier): ?array
    {
        $identifier = strtolower(trim($identifier));
        if (preg_match('/^[a-f0-9]{8}$/', $identifier)) {
            return Server::getServerByUuidShort($identifier) ?: null;
        }
        if (preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/', $identifier)) {
            return Server::getServerByUuid($identifier) ?: null;
        }

        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function body(Request $request): ?array
    {
        $body = json_decode($request->getContent(), true);

        return is_array($body) ? $body : null;
    }

    private function validName(mixed $name): ?string
    {
        if (!is_string($name)) {
            return null;
        }
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');

        return $name === '' || mb_strlen($name) > 100 ? null : $name;
    }

    private function validColor(mixed $color): bool
    {
        return $color === null || $color === '' || (is_string($color) && preg_match('/^#[0-9a-fA-F]{3,8}$/', $color) === 1);
    }
}
