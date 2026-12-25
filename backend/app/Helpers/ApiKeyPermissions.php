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
use Symfony\Component\HttpFoundation\Response;

/**
 * API keys v2: optional per-key panel permissions (featherpanel_apikeys_client.panel_permissions).
 *
 * panel_permissions = NULL keeps the legacy behaviour: the key has the full access of its
 * owner, exactly as every key created before v2. A JSON list makes the key "scoped": it may
 * only use the listed permission nodes, and only while the owner's role still holds them
 * (effective access = key list AND owner role). The four "apikey.*" area permissions open
 * the owner's own account and server APIs, which are not guarded by panel permission nodes.
 *
 * This is separate from the Calagopus/OAuth2 scope buckets stored in the "permissions"
 * column (see ApiKeyScopes); both rules apply when both are set.
 */
class ApiKeyPermissions
{
    /** Full account API (/api/user/*, except servers, VDS and web spaces). */
    public const AREA_ACCOUNT = 'apikey.account';
    /** Read-only account API (GET/HEAD only). */
    public const AREA_ACCOUNT_READ = 'apikey.account.read';
    /** Own servers, VDS and web spaces (/api/user/servers, /api/user/vm-instances, /api/user/webspaces, /api/client). */
    public const AREA_SERVERS = 'apikey.servers';
    /** Read-only access to own servers, VDS and web spaces (GET/HEAD only). */
    public const AREA_SERVERS_READ = 'apikey.servers.read';

    public const AREA_CATEGORY = 'API Key Access';

    /** Max number of nodes a key may list. */
    public const MAX_PERMISSIONS = 500;

    /**
     * @var array<string, string>
     */
    public const AREA_DESCRIPTIONS = [
        self::AREA_ACCOUNT => 'Full access to the account API (profile, SSH keys, tickets, notifications and more)',
        self::AREA_ACCOUNT_READ => 'Read-only access to the account API',
        self::AREA_SERVERS => 'Full access to your own servers, VDS and web spaces',
        self::AREA_SERVERS_READ => 'Read-only access to your own servers, VDS and web spaces',
    ];

    /**
     * Decode a stored panel_permissions value. NULL means a legacy full-access key. A value
     * that is set but cannot be read as a list yields an empty list, so a damaged row fails
     * closed instead of turning into full access.
     *
     * @return list<string>|null
     */
    public static function decode(mixed $stored): ?array
    {
        if ($stored === null) {
            return null;
        }
        if (is_array($stored)) {
            $decoded = $stored;
        } else {
            $decoded = json_decode((string) $stored, true);
        }
        if (!is_array($decoded) || !array_is_list($decoded)) {
            return [];
        }

        $nodes = [];
        foreach ($decoded as $node) {
            if (is_string($node) && $node !== '') {
                $nodes[] = $node;
            }
        }

        return array_values(array_unique($nodes));
    }

    /**
     * Whether a key's list covers the node (admin.root in the list covers every node).
     *
     * @param list<string> $keyPermissions
     */
    public static function keyAllows(array $keyPermissions, string $permission): bool
    {
        if ($permission === '') {
            return false;
        }

        return in_array($permission, $keyPermissions, true) || in_array(Permissions::ADMIN_ROOT, $keyPermissions, true);
    }

    /**
     * @return list<string>
     */
    public static function areaPermissions(): array
    {
        return array_keys(self::AREA_DESCRIPTIONS);
    }

    /**
     * Every node a key may list: the core panel permissions, any extra (plugin) nodes and the
     * API key area permissions.
     *
     * @return array<string, array{value: string, category: string, description: string}>
     */
    public static function catalog(array $extraNodes = []): array
    {
        $catalog = [];
        foreach (self::AREA_DESCRIPTIONS as $value => $description) {
            $catalog[$value] = ['value' => $value, 'category' => self::AREA_CATEGORY, 'description' => $description];
        }
        foreach (Permissions::getAll() as $permission) {
            $value = (string) ($permission['value'] ?? '');
            if ($value === '') {
                continue;
            }
            $catalog[$value] = [
                'value' => $value,
                'category' => (string) ($permission['category'] ?? 'Other'),
                'description' => (string) ($permission['description'] ?? ''),
            ];
        }
        foreach ($extraNodes as $node) {
            if (is_string($node) && $node !== '' && !isset($catalog[$node])) {
                $catalog[$node] = ['value' => $node, 'category' => 'Other', 'description' => $node];
            }
        }

        return $catalog;
    }

    /**
     * Nodes this user may put on a key: the area permissions (they only reach the user's own
     * resources) plus every panel node their role holds (all of them for admin.root). When the
     * request itself is made with a scoped key, the result is limited to that key's list too.
     *
     * @param list<string> $roleNodes the owner's current role nodes
     * @param list<string>|null $callerKeyPermissions the list of the scoped key making the request
     *
     * @return array<string, array{value: string, category: string, description: string}>
     */
    public static function grantable(array $roleNodes, ?array $callerKeyPermissions = null): array
    {
        $isRoot = in_array(Permissions::ADMIN_ROOT, $roleNodes, true);
        $grantable = [];
        foreach (self::catalog($roleNodes) as $value => $entry) {
            $isArea = in_array($value, self::areaPermissions(), true);
            if (!$isArea && !$isRoot && !in_array($value, $roleNodes, true)) {
                continue;
            }
            if ($callerKeyPermissions !== null && !self::keyAllows($callerKeyPermissions, $value)) {
                continue;
            }
            $grantable[$value] = $entry;
        }

        return $grantable;
    }

    /**
     * Group grantable entries by category (area permissions first).
     *
     * @param array<string, array{value: string, category: string, description: string}> $entries
     *
     * @return list<array{category: string, permissions: list<array{value: string, description: string}>}>
     */
    public static function categorize(array $entries): array
    {
        $groups = [];
        foreach ($entries as $entry) {
            $groups[$entry['category']][] = ['value' => $entry['value'], 'description' => $entry['description']];
        }
        $result = [];
        if (isset($groups[self::AREA_CATEGORY])) {
            $result[] = ['category' => self::AREA_CATEGORY, 'permissions' => $groups[self::AREA_CATEGORY]];
            unset($groups[self::AREA_CATEGORY]);
        }
        foreach ($groups as $category => $permissions) {
            $result[] = ['category' => (string) $category, 'permissions' => $permissions];
        }

        return $result;
    }

    /**
     * Validate a requested permission list.
     *
     * @param array<string, array{value: string, category: string, description: string}> $grantable
     *
     * @return array{ok: true, permissions: list<string>}|array{ok: false, code: string, message: string, status: int, invalid: list<string>}
     */
    public static function validateRequested(mixed $input, array $grantable, array $catalog): array
    {
        if (!is_array($input) || !array_is_list($input)) {
            return ['ok' => false, 'code' => 'INVALID_API_KEY_PERMISSIONS', 'message' => 'permissions must be a list of permission nodes', 'status' => 400, 'invalid' => []];
        }
        $nodes = [];
        foreach ($input as $node) {
            if (!is_string($node)) {
                return ['ok' => false, 'code' => 'INVALID_API_KEY_PERMISSIONS', 'message' => 'permissions must be a list of permission nodes', 'status' => 400, 'invalid' => []];
            }
            $node = trim($node);
            if ($node !== '') {
                $nodes[] = $node;
            }
        }
        $nodes = array_values(array_unique($nodes));
        if ($nodes === []) {
            return ['ok' => false, 'code' => 'API_KEY_PERMISSIONS_EMPTY', 'message' => 'Select at least one permission for a scoped API key', 'status' => 400, 'invalid' => []];
        }
        if (count($nodes) > self::MAX_PERMISSIONS) {
            return ['ok' => false, 'code' => 'INVALID_API_KEY_PERMISSIONS', 'message' => 'Too many permissions', 'status' => 400, 'invalid' => []];
        }
        $unknown = array_values(array_filter($nodes, static fn (string $n): bool => !isset($catalog[$n])));
        if ($unknown !== []) {
            return ['ok' => false, 'code' => 'UNKNOWN_API_KEY_PERMISSION', 'message' => 'Unknown permission: ' . implode(', ', array_slice($unknown, 0, 10)), 'status' => 400, 'invalid' => $unknown];
        }
        $notGrantable = array_values(array_filter($nodes, static fn (string $n): bool => !isset($grantable[$n])));
        if ($notGrantable !== []) {
            return ['ok' => false, 'code' => 'API_KEY_PERMISSION_NOT_GRANTABLE', 'message' => 'You cannot grant permissions you do not have: ' . implode(', ', array_slice($notGrantable, 0, 10)), 'status' => 403, 'invalid' => $notGrantable];
        }

        return ['ok' => true, 'permissions' => $nodes];
    }

    /**
     * Parse an expires_at input into a UTC "Y-m-d H:i:s" string.
     *
     * @return array{ok: true, value: string|null}|array{ok: false, message: string}
     */
    public static function parseExpiresAt(mixed $input, ?int $now = null): array
    {
        if ($input === null || $input === '') {
            return ['ok' => true, 'value' => null];
        }
        if (!is_string($input) || strlen($input) > 64) {
            return ['ok' => false, 'message' => 'expires_at must be an ISO 8601 date or null'];
        }
        try {
            // A date without a zone is read as UTC; an explicit zone or offset wins.
            $date = new \DateTimeImmutable(trim($input), new \DateTimeZone('UTC'));
        } catch (\Throwable) {
            return ['ok' => false, 'message' => 'expires_at must be an ISO 8601 date or null'];
        }
        $utc = $date->setTimezone(new \DateTimeZone('UTC'));
        if ($utc->getTimestamp() <= ($now ?? time())) {
            return ['ok' => false, 'message' => 'expires_at must be in the future'];
        }
        if ((int) $utc->format('Y') > 9999) {
            return ['ok' => false, 'message' => 'expires_at is too far in the future'];
        }

        return ['ok' => true, 'value' => $utc->format('Y-m-d H:i:s')];
    }

    /**
     * Whether a stored expires_at (UTC) has passed. NULL never expires.
     */
    public static function isExpired(mixed $expiresAt, ?int $now = null): bool
    {
        if ($expiresAt === null || $expiresAt === '') {
            return false;
        }
        $ts = strtotime((string) $expiresAt . ' UTC');
        if ($ts === false) {
            return true; // unreadable value: fail closed
        }

        return $ts <= ($now ?? time());
    }

    /**
     * Reject a scoped (v2) key on an area of the API its list does not open.
     *
     * Admin routes are left to the per-route permission node check (PermissionHelper applies
     * the key list). The owner's own account and servers are opened by the apikey.* area
     * permissions; the read variants allow GET/HEAD only.
     *
     * @param list<string> $keyPermissions
     */
    public static function areaDenied(Request $request, array $keyPermissions): ?Response
    {
        // The router matches the decoded path, so compare the same form.
        $path = rawurldecode($request->getPathInfo());
        if (str_starts_with($path, '/api/admin')) {
            return null;
        }

        if (preg_match('#^/api/user/(servers|vm-instances|webspaces)(/|$)#', $path) === 1 || str_starts_with($path, '/api/client')) {
            $full = self::AREA_SERVERS;
            $read = self::AREA_SERVERS_READ;
        } elseif (str_starts_with($path, '/api/user')) {
            $full = self::AREA_ACCOUNT;
            $read = self::AREA_ACCOUNT_READ;
        } else {
            return null;
        }

        if (in_array($full, $keyPermissions, true)) {
            return null;
        }
        $method = strtoupper($request->getMethod());
        $readOnly = in_array($method, ['GET', 'HEAD', 'OPTIONS'], true);
        if ($readOnly && in_array($read, $keyPermissions, true)) {
            return null;
        }

        $required = $readOnly ? $read : $full;

        return ApiResponse::error(
            'This API key does not have the "' . $required . '" permission for this endpoint.',
            'API_KEY_PERMISSION_DENIED',
            403,
            ['required_permission' => $required]
        );
    }
}
