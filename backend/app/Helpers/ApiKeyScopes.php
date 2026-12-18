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

namespace App\Helpers;

use App\Permissions;
use Symfony\Component\HttpFoundation\Request;

/**
 * Scopes stored on an API key (the Calagopus/OAuth2 app flow stores admin/user/server buckets).
 *
 * A key with no stored scopes (permissions = null) keeps the full access of its owner.
 * A scoped key may only reach what its scopes name: holding one scope in a bucket
 * never unlocks the whole bucket.
 */
class ApiKeyScopes
{
    /**
     * Calagopus admin scope => panel permission nodes it covers.
     *
     * @var array<string, list<string>>
     */
    public const ADMIN_SCOPE_MAP = [
        'servers.read' => [Permissions::ADMIN_SERVERS_VIEW],
    ];

    /**
     * Stored scopes for the API key behind this request, or null when the request is
     * not made with an API key or the key has no stored scopes (unrestricted).
     *
     * @return array<string, mixed>|null
     */
    public static function fromRequest(Request $request): ?array
    {
        if ($request->attributes->get('auth_type') !== 'api_key') {
            return null;
        }
        $apiClient = $request->attributes->get('api_client');
        if (!is_array($apiClient) || !array_key_exists('permissions', $apiClient) || $apiClient['permissions'] === null) {
            return null;
        }

        $scopes = $request->attributes->get('api_client_permissions');
        if (!is_array($scopes)) {
            $decoded = json_decode((string) $apiClient['permissions'], true);
            $scopes = is_array($decoded) ? $decoded : [];
        }

        return $scopes;
    }

    /**
     * @param array<string, mixed> $scopes
     *
     * @return list<string>
     */
    public static function bucket(array $scopes, string $bucket): array
    {
        $values = $scopes[$bucket] ?? [];
        if (!is_array($values)) {
            return [];
        }

        return array_values(array_filter($values, static fn ($value): bool => is_string($value) && $value !== ''));
    }

    /**
     * Whether a scoped key's admin bucket covers the given route permission node.
     *
     * @param array<string, mixed> $scopes
     */
    public static function adminAllows(array $scopes, string $permission): bool
    {
        if ($permission === '') {
            return false;
        }

        foreach (self::bucket($scopes, 'admin') as $scope) {
            if ($scope === '*' || $scope === $permission) {
                return true;
            }
            if (in_array($permission, self::ADMIN_SCOPE_MAP[$scope] ?? [], true)) {
                return true;
            }
        }

        return false;
    }
}
