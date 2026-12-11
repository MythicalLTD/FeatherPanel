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

use App\Chat\Role;
use App\Chat\Activity;
use App\Chat\OidcProvider;
use App\Helpers\DemoGuard;
use App\Helpers\ApiResponse;
use OpenApi\Attributes as OA;
use App\Chat\OAuthRoleMapping;
use App\Helpers\RoleSafeguards;
use App\CloudFlare\CloudFlareRealIP;
use App\Controllers\User\Auth\SsoController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * OAuth / OIDC claim to role mapping rules.
 */
class OAuthRoleMappingsController
{
    #[OA\Get(
        path: '/api/admin/oauth-role-mappings',
        summary: 'List OAuth role mappings',
        description: 'Rules that map an OAuth / OIDC claim value to a panel role, plus the providers and roles the caller can pick.',
        tags: ['Admin - OAuth Role Mappings'],
        responses: [new OA\Response(response: 200, description: 'Mappings')]
    )]
    public function index(Request $request): Response
    {
        $actor = $request->attributes->get('user');
        $mappings = array_map(static function (array $mapping) use ($actor): array {
            $mapping['manageable'] = RoleSafeguards::actorMayManageRole($actor, (int) $mapping['role_id']);

            return $mapping;
        }, OAuthRoleMapping::all());

        $roles = [];
        foreach (Role::getAllRoles() as $role) {
            $roles[] = [
                'id' => (int) $role['id'],
                'name' => (string) $role['name'],
                'display_name' => (string) ($role['display_name'] ?? $role['name']),
                'color' => (string) ($role['color'] ?? ''),
                'assignable' => RoleSafeguards::actorMayManageRole($actor, (int) $role['id']),
            ];
        }

        return ApiResponse::success([
            'mappings' => $mappings,
            'providers' => $this->providerOptions(),
            'roles' => $roles,
        ], 'OAuth role mappings fetched successfully', 200);
    }

    #[OA\Post(
        path: '/api/admin/oauth-role-mappings',
        summary: 'Create an OAuth role mapping',
        tags: ['Admin - OAuth Role Mappings'],
        responses: [new OA\Response(response: 201, description: 'Created'), new OA\Response(response: 422, description: 'Invalid data'), new OA\Response(response: 403, description: 'Role outranks the caller')]
    )]
    public function create(Request $request): Response
    {
        if (($demoDeny = DemoGuard::denyIfDemo()) !== null) {
            return $demoDeny;
        }
        $actor = $request->attributes->get('user');
        $data = $this->validate($request, null);
        if ($data instanceof Response) {
            return $data;
        }
        if (!RoleSafeguards::actorMayManageRole($actor, $data['role_id'])) {
            return ApiResponse::error(RoleSafeguards::message(RoleSafeguards::ROLE_OUTRANKS_ACTOR), RoleSafeguards::ROLE_OUTRANKS_ACTOR, 403);
        }
        $id = OAuthRoleMapping::create($data);
        $this->audit($actor, 'oauth_role_mapping_created', 'Created OAuth role mapping #' . $id . ' (' . $data['claim_key'] . ' = ' . $data['claim_value'] . ')');

        return ApiResponse::success(['mapping' => OAuthRoleMapping::find($id)], 'OAuth role mapping created successfully', 201);
    }

    #[OA\Patch(
        path: '/api/admin/oauth-role-mappings/{id}',
        summary: 'Update an OAuth role mapping',
        tags: ['Admin - OAuth Role Mappings'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [new OA\Response(response: 200, description: 'Updated'), new OA\Response(response: 404, description: 'Not found')]
    )]
    public function update(Request $request, int $id): Response
    {
        if (($demoDeny = DemoGuard::denyIfDemo()) !== null) {
            return $demoDeny;
        }
        $actor = $request->attributes->get('user');
        $existing = OAuthRoleMapping::find($id);
        if ($existing === null) {
            return ApiResponse::error('OAuth role mapping not found', 'OAUTH_ROLE_MAPPING_NOT_FOUND', 404);
        }
        if (!RoleSafeguards::actorMayManageRole($actor, (int) $existing['role_id'])) {
            return ApiResponse::error(RoleSafeguards::message(RoleSafeguards::ROLE_OUTRANKS_ACTOR), RoleSafeguards::ROLE_OUTRANKS_ACTOR, 403);
        }
        $data = $this->validate($request, $existing);
        if ($data instanceof Response) {
            return $data;
        }
        if (!RoleSafeguards::actorMayManageRole($actor, $data['role_id'])) {
            return ApiResponse::error(RoleSafeguards::message(RoleSafeguards::ROLE_OUTRANKS_ACTOR), RoleSafeguards::ROLE_OUTRANKS_ACTOR, 403);
        }
        OAuthRoleMapping::update($id, $data);
        $this->audit($actor, 'oauth_role_mapping_updated', 'Updated OAuth role mapping #' . $id);

        return ApiResponse::success(['mapping' => OAuthRoleMapping::find($id)], 'OAuth role mapping updated successfully', 200);
    }

    #[OA\Delete(
        path: '/api/admin/oauth-role-mappings/{id}',
        summary: 'Delete an OAuth role mapping',
        tags: ['Admin - OAuth Role Mappings'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [new OA\Response(response: 200, description: 'Deleted'), new OA\Response(response: 404, description: 'Not found')]
    )]
    public function delete(Request $request, int $id): Response
    {
        if (($demoDeny = DemoGuard::denyIfDemo()) !== null) {
            return $demoDeny;
        }
        $actor = $request->attributes->get('user');
        $existing = OAuthRoleMapping::find($id);
        if ($existing === null) {
            return ApiResponse::error('OAuth role mapping not found', 'OAUTH_ROLE_MAPPING_NOT_FOUND', 404);
        }
        if (!RoleSafeguards::actorMayManageRole($actor, (int) $existing['role_id'])) {
            return ApiResponse::error(RoleSafeguards::message(RoleSafeguards::ROLE_OUTRANKS_ACTOR), RoleSafeguards::ROLE_OUTRANKS_ACTOR, 403);
        }
        OAuthRoleMapping::delete($id);
        $this->audit($actor, 'oauth_role_mapping_deleted', 'Deleted OAuth role mapping #' . $id);

        return ApiResponse::success([], 'OAuth role mapping deleted successfully', 200);
    }

    /**
     * @param array<string, mixed>|null $existing
     *
     * @return array{provider: string, claim_key: string, claim_value: string, role_id: int, priority: int, sync_on_login: bool, enabled: bool}|Response
     */
    private function validate(Request $request, ?array $existing): array | Response
    {
        $body = json_decode($request->getContent(), true);
        if (!is_array($body)) {
            return ApiResponse::error('Invalid JSON body', 'INVALID_JSON', 400);
        }
        $pick = static fn (string $key, mixed $default) => array_key_exists($key, $body) ? $body[$key] : ($existing[$key] ?? $default);

        $provider = $pick('provider', '*');
        $claimKey = $pick('claim_key', '');
        $claimValue = $pick('claim_value', '');
        $roleId = $pick('role_id', 0);
        $priority = $pick('priority', 0);
        $sync = $pick('sync_on_login', false);
        $enabled = $pick('enabled', true);

        if (!is_string($provider) || !in_array($provider, array_column($this->providerOptions(), 'value'), true)) {
            return ApiResponse::error('Unknown provider', 'INVALID_OAUTH_PROVIDER', 422);
        }
        if (!is_string($claimKey) || !preg_match('/^[A-Za-z0-9_\-:\/.]{1,191}$/', trim($claimKey)) || str_contains(trim($claimKey), '..')) {
            return ApiResponse::error('Claim path may only use letters, numbers, _ - : / and dots (max 191 characters)', 'INVALID_CLAIM_KEY', 422);
        }
        if (!is_string($claimValue) || trim($claimValue) === '' || mb_strlen(trim($claimValue)) > 255) {
            return ApiResponse::error('Claim value is required (max 255 characters)', 'INVALID_CLAIM_VALUE', 422);
        }
        if (!is_numeric($roleId) || (int) $roleId <= 0 || Role::getById((int) $roleId) === null) {
            return ApiResponse::error('Role not found', 'ROLE_NOT_FOUND', 422);
        }
        if (!is_numeric($priority) || (int) $priority < -100000 || (int) $priority > 100000) {
            return ApiResponse::error('Priority must be a number between -100000 and 100000', 'INVALID_PRIORITY', 422);
        }
        if (!is_bool($sync) || !is_bool($enabled)) {
            return ApiResponse::error('sync_on_login and enabled must be booleans', 'INVALID_DATA_TYPE', 422);
        }

        return [
            'provider' => $provider,
            'claim_key' => trim($claimKey),
            'claim_value' => trim($claimValue),
            'role_id' => (int) $roleId,
            'priority' => (int) $priority,
            'sync_on_login' => $sync,
            'enabled' => $enabled,
        ];
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    private function providerOptions(): array
    {
        $options = [['value' => '*', 'label' => '*']];
        foreach (SsoController::PROVIDERS as $provider) {
            $options[] = ['value' => $provider, 'label' => SsoController::label($provider)];
        }
        foreach (OidcProvider::getAllProviders() as $provider) {
            $options[] = ['value' => 'oidc:' . $provider['uuid'], 'label' => 'OIDC: ' . $provider['name']];
        }

        return $options;
    }

    /**
     * @param array<string, mixed>|null $actor
     */
    private function audit(?array $actor, string $name, string $context): void
    {
        Activity::createActivity([
            'user_uuid' => $actor['uuid'] ?? null,
            'name' => $name,
            'context' => $context,
            'ip_address' => CloudFlareRealIP::getRealIP(),
        ]);
    }
}
