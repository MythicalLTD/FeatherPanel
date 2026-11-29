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

namespace App\Plugins;

use App\Helpers\ApiResponse;
use App\Helpers\PermissionHelper;
use App\Helpers\SubuserPermissionChecker;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Permissions declared by addons in conf.yml (`permissions` and `subuser_permissions`).
 *
 * Nodes are stored as plugin.{identifier}.{name}.
 */
class PluginPermissions
{
    /** @var array{admin: list<array<string, mixed>>, subuser: list<array<string, mixed>>}|null */
    private static ?array $cache = null;

    public static function resetCache(): void
    {
        self::$cache = null;
    }

    public static function node(string $identifier, string $name): string
    {
        $name = self::normalizeName($name);

        return 'plugin.' . $identifier . '.' . $name;
    }

    /**
     * @return list<array{constant: string, value: string, category: string, description: string, plugin: string, name: string}>
     */
    public static function adminCatalog(?array $identifiers = null): array
    {
        return self::catalog('admin', $identifiers);
    }

    /**
     * @return list<array{constant: string, value: string, category: string, description: string, plugin: string, name: string, group: string}>
     */
    public static function subuserCatalog(?array $identifiers = null): array
    {
        return self::catalog('subuser', $identifiers);
    }

    /**
     * Merge addon nodes into Permissions::getAll() items.
     *
     * @param list<array<string, mixed>> $existing
     *
     * @return list<array<string, mixed>>
     */
    public static function mergeAdminCatalog(array $existing): array
    {
        $known = [];
        foreach ($existing as $item) {
            if (isset($item['value']) && is_string($item['value'])) {
                $known[$item['value']] = true;
            }
        }
        foreach (self::adminCatalog() as $item) {
            if (!isset($known[$item['value']])) {
                $existing[] = $item;
                $known[$item['value']] = true;
            }
        }

        return $existing;
    }

    /**
     * Merge addon nodes into SubuserPermissions::getGroupedPermissions().
     *
     * @param array<string, mixed> $grouped
     *
     * @return array<string, array{permissions: list<string>}>
     */
    public static function mergeSubuserGrouped(array $grouped): array
    {
        foreach (self::subuserCatalog() as $item) {
            $key = $item['group'];
            $current = $grouped[$key] ?? null;
            $permissions = [];
            if (is_array($current) && isset($current['permissions']) && is_array($current['permissions'])) {
                foreach ($current['permissions'] as $permission) {
                    if (is_string($permission) && $permission !== '') {
                        $permissions[] = $permission;
                    }
                }
            }
            if (!in_array($item['value'], $permissions, true)) {
                $permissions[] = $item['value'];
            }
            $grouped[$key] = ['permissions' => array_values($permissions)];
        }

        return $grouped;
    }

    public static function userHasAdminPermission(Request $request, string $identifier, string $name): bool
    {
        $user = $request->attributes->get('user');
        if (!is_array($user) || empty($user['uuid'])) {
            return false;
        }

        return PermissionHelper::hasPermission((string) $user['uuid'], self::node($identifier, $name));
    }

    /**
     * @param array<string, mixed> $server
     */
    public static function userHasSubuserPermission(Request $request, array $server, string $identifier, string $name): bool
    {
        $user = $request->attributes->get('user');
        if (!is_array($user) || empty($user['id']) || empty($server['id'])) {
            return false;
        }

        return SubuserPermissionChecker::hasPermission((int) $user['id'], (int) $server['id'], self::node($identifier, $name));
    }

    public static function denyAdminUnless(Request $request, string $identifier, string $name): ?Response
    {
        if (self::userHasAdminPermission($request, $identifier, $name)) {
            return null;
        }

        return ApiResponse::error('You do not have permission to perform this action', 'PERMISSION_DENIED', 403);
    }

    /**
     * @param array<string, mixed> $server
     */
    public static function denySubuserUnless(Request $request, array $server, string $identifier, string $name): ?Response
    {
        if (self::userHasSubuserPermission($request, $server, $identifier, $name)) {
            return null;
        }

        return ApiResponse::error('You do not have permission to perform this action', 'PERMISSION_DENIED', 403);
    }

    /**
     * Parse a conf.yml config into permission entries.
     *
     * @param array<string, mixed> $config
     *
     * @return array{admin: list<array<string, mixed>>, subuser: list<array<string, mixed>>}
     */
    public static function fromConfig(string $identifier, array $config): array
    {
        $admin = self::parseList($identifier, $config['permissions'] ?? $config['plugin']['permissions'] ?? [], 'admin');
        $subuser = self::parseList($identifier, $config['subuser_permissions'] ?? $config['plugin']['subuser_permissions'] ?? [], 'subuser');

        return ['admin' => $admin, 'subuser' => $subuser];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function catalog(string $kind, ?array $identifiers = null): array
    {
        $all = self::loadAll();
        if ($identifiers === null) {
            return $all[$kind];
        }

        $wanted = array_flip($identifiers);
        $out = [];
        foreach ($all[$kind] as $item) {
            if (isset($wanted[$item['plugin']])) {
                $out[] = $item;
            }
        }

        return $out;
    }

    /**
     * @return array{admin: list<array<string, mixed>>, subuser: list<array<string, mixed>>}
     */
    private static function loadAll(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }

        $admin = [];
        $subuser = [];
        foreach (PluginFrontendScanner::listPluginIdentifiers() as $identifier) {
            if (!PluginState::isEnabled($identifier)) {
                continue;
            }
            $config = PluginHelper::getPluginConfig($identifier);
            if ($config === []) {
                continue;
            }
            $parsed = self::fromConfig($identifier, $config);
            $admin = array_merge($admin, $parsed['admin']);
            $subuser = array_merge($subuser, $parsed['subuser']);
        }

        self::$cache = ['admin' => $admin, 'subuser' => $subuser];

        return self::$cache;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function parseList(string $identifier, mixed $list, string $kind): array
    {
        if (!is_array($list)) {
            return [];
        }

        $display = PluginFrontendScanner::pluginDisplayName($identifier);
        $out = [];
        foreach ($list as $entry) {
            if (is_string($entry) && $entry !== '') {
                $entry = ['name' => $entry];
            }
            if (!is_array($entry) || empty($entry['name']) || !is_string($entry['name'])) {
                continue;
            }
            $name = self::normalizeName($entry['name']);
            if ($name === '' || preg_match('/^[a-z0-9_.:-]+$/', $name) !== 1) {
                continue;
            }
            $value = self::node($identifier, $name);
            $label = isset($entry['display_name']) && is_string($entry['display_name']) && $entry['display_name'] !== ''
                ? $entry['display_name']
                : $name;
            $description = isset($entry['description']) && is_string($entry['description']) ? $entry['description'] : $label;
            $group = isset($entry['group']) && is_string($entry['group']) && $entry['group'] !== ''
                ? $entry['group']
                : 'plugin:' . $identifier;
            $out[] = [
                'constant' => strtoupper(str_replace(['.', '-', ':'], '_', $value)),
                'value' => $value,
                'category' => $kind === 'subuser' ? $group : ('Plugin: ' . $display),
                'description' => $description,
                'plugin' => $identifier,
                'name' => $name,
                'group' => $group,
                'display_name' => $label,
            ];
        }

        return $out;
    }

    private static function normalizeName(string $name): string
    {
        $name = trim($name);
        if (str_starts_with($name, 'plugin.')) {
            $parts = explode('.', $name, 3);
            $name = $parts[2] ?? $name;
        }

        return ltrim($name, '.');
    }
}
