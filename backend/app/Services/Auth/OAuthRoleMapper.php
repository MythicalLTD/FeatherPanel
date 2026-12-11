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

namespace App\Services\Auth;

use App\App;
use App\Chat\Role;
use App\Chat\User;
use App\Chat\Activity;
use App\Chat\OAuthRoleMapping;
use App\Helpers\RoleSafeguards;
use App\CloudFlare\CloudFlareRealIP;

/**
 * Applies OAuth / OIDC claim to role rules on login.
 *
 * Claim paths use dots to walk nested objects (realm_access.roles). A claim that holds a list
 * (groups: ["panel-admin"]) matches when any entry equals the rule value. A rule value of "*"
 * matches any non empty claim. The enabled rule with the highest priority wins.
 */
class OAuthRoleMapper
{
    public const MAX_DEPTH = 10;

    /**
     * Every scalar value at a claim path, as strings.
     *
     * @param array<mixed> $claims
     *
     * @return list<string>
     */
    public static function claimValues(array $claims, string $path): array
    {
        $path = trim($path);
        if ($path === '') {
            return [];
        }
        // A claim name that itself contains dots (for example a namespaced URL claim) wins.
        if (array_key_exists($path, $claims)) {
            return self::flatten($claims[$path]);
        }

        $nodes = [$claims];
        $segments = explode('.', $path);
        if (count($segments) > self::MAX_DEPTH) {
            return [];
        }
        foreach ($segments as $segment) {
            $next = [];
            foreach ($nodes as $node) {
                if (!is_array($node)) {
                    continue;
                }
                if (array_key_exists($segment, $node)) {
                    $next[] = $node[$segment];
                    continue;
                }
                // Walk into lists of objects: teams.name over [{"name": "a"}, {"name": "b"}].
                if (array_is_list($node)) {
                    foreach ($node as $item) {
                        if (is_array($item) && array_key_exists($segment, $item)) {
                            $next[] = $item[$segment];
                        }
                    }
                }
            }
            if ($next === []) {
                return [];
            }
            $nodes = $next;
        }

        $values = [];
        foreach ($nodes as $node) {
            array_push($values, ...self::flatten($node));
        }

        return array_values(array_unique($values));
    }

    /**
     * The best enabled rule matching the claims, or null.
     *
     * @param array<mixed> $claims
     * @param list<array<string, mixed>>|null $rules defaults to the stored rules for the provider
     *
     * @return array<string, mixed>|null
     */
    public static function match(string $provider, array $claims, ?array $rules = null): ?array
    {
        $rules ??= OAuthRoleMapping::enabledForProvider($provider);
        foreach ($rules as $rule) {
            if (empty($rule['enabled'])) {
                continue;
            }
            $ruleProvider = (string) ($rule['provider'] ?? '*');
            if ($ruleProvider !== '*' && $ruleProvider !== $provider) {
                continue;
            }
            $values = self::claimValues($claims, (string) $rule['claim_key']);
            if ($values === []) {
                continue;
            }
            $expected = (string) $rule['claim_value'];
            if ($expected === '*' || in_array($expected, $values, true)) {
                return $rule;
            }
        }

        return null;
    }

    /**
     * Assign the mapped role to a user after an OAuth / OIDC login. New users always get the
     * mapped role; existing users only when the rule has sync_on_login. The change is skipped
     * when it would remove the last active root account. Returns the new role id, or null when
     * nothing changed.
     *
     * @param array<string, mixed> $user
     * @param array<mixed> $claims
     */
    public static function apply(array $user, string $provider, array $claims, bool $isNewUser): ?int
    {
        try {
            $rule = self::match($provider, $claims);
            if ($rule === null) {
                return null;
            }
            if (!$isNewUser && empty($rule['sync_on_login'])) {
                return null;
            }
            $roleId = (int) $rule['role_id'];
            if ($roleId <= 0 || (int) ($user['role_id'] ?? 0) === $roleId || Role::getById($roleId) === null) {
                return null;
            }
            if (RoleSafeguards::userChangeLocksOut($user, $roleId, false)) {
                App::getInstance(true)->getLogger()->warning(
                    'OAuth role mapping ' . $rule['id'] . ' skipped for user ' . ($user['uuid'] ?? '?') . ': it would remove the last root account'
                );

                return null;
            }
            if (!User::updateUser((string) $user['uuid'], ['role_id' => $roleId])) {
                return null;
            }
            Activity::createActivity([
                'user_uuid' => (string) $user['uuid'],
                'name' => 'oauth_role_mapped',
                'context' => 'Role set to #' . $roleId . ' by OAuth role mapping #' . $rule['id'] . ' (' . $provider . ')',
                'ip_address' => CloudFlareRealIP::getRealIP(),
            ]);

            return $roleId;
        } catch (\Throwable $e) {
            App::getInstance(true)->getLogger()->error('OAuth role mapping failed: ' . $e->getMessage());

            return null;
        }
    }

    /**
     * @return list<string>
     */
    private static function flatten(mixed $value, int $depth = 0): array
    {
        if ($depth > self::MAX_DEPTH) {
            return [];
        }
        if (is_string($value)) {
            return $value === '' ? [] : [$value];
        }
        if (is_int($value) || is_float($value)) {
            return [(string) $value];
        }
        if (is_bool($value)) {
            return [$value ? 'true' : 'false'];
        }
        if (is_array($value) && array_is_list($value)) {
            $out = [];
            foreach ($value as $item) {
                array_push($out, ...self::flatten($item, $depth + 1));
            }

            return $out;
        }

        return [];
    }
}
