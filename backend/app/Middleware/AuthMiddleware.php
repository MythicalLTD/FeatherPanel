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

namespace App\Middleware;

use App\App;
use App\Chat\User;
use App\Chat\ApiClient;
use App\Helpers\AccountBan;
use App\Helpers\ApiResponse;
use App\Helpers\ApiKeyScopes;
use App\Config\ConfigInterface;
use App\Helpers\IpAddressMatcher;
use App\Helpers\PermissionHelper;
use App\Helpers\ApiKeyPermissions;
use App\Helpers\UserDeviceTracker;
use App\CloudFlare\CloudFlareRealIP;
use App\Helpers\ApiClientForeignIpNotifier;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthMiddleware implements MiddlewareInterface
{
    public const PUBLIC_KEY_AUTH_LEGACY = 'legacy';
    public const PUBLIC_KEY_AUTH_OFF = 'false';

    public function handle(Request $request, callable $next): Response
    {
        // A scoped API key restriction only ever applies to the request that set it.
        PermissionHelper::restrictToApiKey('', null);

        // First try remember token authentication (for web sessions)
        if (isset($_COOKIE['remember_token'])) {
            $userInfo = User::getUserByRememberToken($_COOKIE['remember_token']);
            if ($userInfo == null) {
                return ApiResponse::error('You are not allowed to access this resource!', 'INVALID_ACCOUNT_TOKEN', 400, []);
            }
            if (AccountBan::isActive($userInfo)) {
                return AccountBan::response($userInfo);
            }
            if (($userInfo['deleted'] ?? 'false') === 'true') {
                return ApiResponse::error('Account is deleted', 'ACCOUNT_DELETED', 403, []);
            }

            $realIp = CloudFlareRealIP::getRealIP();
            // Avoid a SHOW COLUMNS + UPDATE on every request when the IP has not changed
            if (($userInfo['last_ip'] ?? null) !== $realIp) {
                User::updateUser($userInfo['uuid'], ['last_ip' => $realIp]);
                $userInfo['last_ip'] = $realIp;
            }
            UserDeviceTracker::trackFromRequest($request, $userInfo);
            // Attach user info to the request attributes for downstream use
            $request->attributes->set('user', $userInfo);
            \App\Runtime\RequestContext::setUserUuid(isset($userInfo['uuid']) ? (string) $userInfo['uuid'] : null);
            $request->attributes->set('auth_type', 'session');

            // Impersonation: swap in the target for this request, keep the admin for audit.
            if (isset($_COOKIE[\App\Helpers\Impersonation::COOKIE])) {
                $impersonation = \App\Helpers\Impersonation::resolve($userInfo);
                // The router matches the decoded path, so compare the same form.
                $path = rawurldecode($request->getPathInfo());
                if ($path === '/api/user/auth/logout') {
                    // Ending the session also ends impersonation; log with the target when known.
                    \App\Helpers\Impersonation::stop($userInfo, is_array($impersonation) ? $impersonation['target'] : null);
                } elseif ($impersonation === null) {
                    \App\Helpers\Impersonation::stop($userInfo, null);
                } else {
                    if (\App\Helpers\Impersonation::isBlockedAction($request->getMethod(), $path)) {
                        $blocked = ApiResponse::error(
                            'This action is not allowed while impersonating another user. Stop impersonating first.',
                            'IMPERSONATION_ACTION_BLOCKED',
                            403
                        );
                        $request->attributes->set('user', $impersonation['target']);
                        \App\Runtime\RequestContext::setUserUuid(isset($impersonation['target']['uuid']) ? (string) $impersonation['target']['uuid'] : null);
                        $request->attributes->set('impersonator', $userInfo);
                        \App\Runtime\RequestContext::setImpersonation($userInfo, $impersonation['target']);
                        try {
                            \App\Helpers\Impersonation::logRequest($request, $blocked);
                        } catch (\Throwable) {
                        }

                        return $blocked;
                    }
                    $request->attributes->set('user', $impersonation['target']);
                    \App\Runtime\RequestContext::setUserUuid(isset($impersonation['target']['uuid']) ? (string) $impersonation['target']['uuid'] : null);
                    $request->attributes->set('impersonator', $userInfo);
                    \App\Runtime\RequestContext::setImpersonation($userInfo, $impersonation['target']);
                }
            }
        } else {
            // Check for Authorization header (Bearer token for API keys)
            $authHeader = $request->headers->get('Authorization');
            if ($authHeader && preg_match('/Bearer\s(\S+)/', $authHeader, $matches)) {
                $bearerToken = $matches[1];
                $apiClient = null;

                // The private key is the credential. Signing in with the public key is only
                // kept for keys created before v1.6.0 (public_key_auth = 1), so existing
                // integrations keep working while they move to the private key.
                $apiClient = ApiClient::getApiClientByPrivateKey($bearerToken);

                if ($apiClient == null) {
                    $publicKeyClient = ApiClient::getApiClientByPublicKey($bearerToken);
                    if ($publicKeyClient !== null) {
                        if (!self::publicKeyBearerAllowed($publicKeyClient, self::publicKeyAuthMode())) {
                            return ApiResponse::error(
                                'The public key of this API client cannot be used as a Bearer token. Use the private key.',
                                'PUBLIC_API_KEY_NOT_ALLOWED',
                                401,
                                []
                            );
                        }

                        $apiClient = $publicKeyClient;
                        $request->attributes->set('api_client_public_key_auth', true);
                        try {
                            App::getInstance(true)->getLogger()->warning(
                                'Deprecated: API client signed in with its public key, switch it to the private key - client: '
                                . ($apiClient['id'] ?? 'unknown')
                            );
                            ApiClient::markPublicKeyAuthUsed(
                                (int) ($apiClient['id'] ?? 0),
                                isset($apiClient['public_key_auth_last_used_at']) ? (string) $apiClient['public_key_auth_last_used_at'] : null
                            );
                        } catch (\Throwable) {
                            // Bookkeeping must never block the request.
                        }
                    }
                }

                if ($apiClient == null) {
                    return ApiResponse::error('Invalid API key', 'INVALID_API_KEY', 401, []);
                }

                // Optional expiry (API keys v2). Keys without expires_at never expire.
                if (ApiKeyPermissions::isExpired($apiClient['expires_at'] ?? null)) {
                    return ApiResponse::error('This API key has expired', 'API_KEY_EXPIRED', 401, []);
                }

                // Get the user associated with this API client
                $userInfo = User::getUserByUuid($apiClient['user_uuid']);
                if ($userInfo == null) {
                    return ApiResponse::error('API client user not found', 'USER_NOT_FOUND', 404, []);
                }
                if (AccountBan::isActive($userInfo)) {
                    return AccountBan::response($userInfo);
                }
                if (($userInfo['deleted'] ?? 'false') === 'true') {
                    return ApiResponse::error('Account is deleted', 'ACCOUNT_DELETED', 403, []);
                }

                $clientIp = CloudFlareRealIP::getRealIP();
                $allowedIps = $apiClient['allowed_ips'] ?? null;
                if (
                    $allowedIps !== null && trim((string) $allowedIps) !== ''
                    && !IpAddressMatcher::clientMatchesAllowedList($clientIp, $allowedIps)
                ) {
                    ApiClientForeignIpNotifier::notifyIfEnabled($apiClient, $userInfo, $clientIp);

                    return ApiResponse::error(
                        'This API key cannot be used from your IP address',
                        'API_KEY_IP_NOT_ALLOWED',
                        403,
                        []
                    );
                }

                // Attach user info and API client info to the request attributes
                $request->attributes->set('user', $userInfo);
                \App\Runtime\RequestContext::setUserUuid(isset($userInfo['uuid']) ? (string) $userInfo['uuid'] : null);
                $request->attributes->set('api_client', $apiClient);
                $decodedPermissions = null;
                if (array_key_exists('permissions', $apiClient) && $apiClient['permissions'] !== null) {
                    $decoded = json_decode((string) $apiClient['permissions'], true);
                    $decodedPermissions = is_array($decoded) ? $decoded : [];
                }
                $request->attributes->set('api_client_permissions', $decodedPermissions);
                $request->attributes->set('auth_type', 'api_key');

                // Scoped keys (the Calagopus/OAuth2 app flow stores admin/user/server
                // buckets) must not reach an area they hold no scope for. Keys without
                // any stored scopes keep full access, exactly as before.
                $scopeDenied = self::apiClientScopeDenied($request, $decodedPermissions);
                if ($scopeDenied !== null) {
                    return $scopeDenied;
                }

                // API keys v2: a key with a panel permission list only keeps those nodes
                // (intersected with the owner's role on every check). Keys without a list
                // (panel_permissions = NULL, every key created before v2) keep full access.
                $panelPermissions = ApiKeyPermissions::decode($apiClient['panel_permissions'] ?? null);
                $request->attributes->set('api_client_panel_permissions', $panelPermissions);
                PermissionHelper::restrictToApiKey((string) $userInfo['uuid'], $panelPermissions);
                if ($panelPermissions !== null) {
                    $areaDenied = ApiKeyPermissions::areaDenied($request, $panelPermissions);
                    if ($areaDenied !== null) {
                        return $areaDenied;
                    }
                }

                try {
                    ApiClient::markUsed(
                        (int) ($apiClient['id'] ?? 0),
                        $clientIp,
                        isset($apiClient['last_used_at']) ? (string) $apiClient['last_used_at'] : null,
                        isset($apiClient['last_used_ip']) ? (string) $apiClient['last_used_ip'] : null
                    );
                } catch (\Throwable) {
                    // Bookkeeping must never block the request.
                }
            } else {
                return ApiResponse::error('You are not allowed to access this resource!', 'INVALID_ACCOUNT_TOKEN', 400, []);
            }
        }

        $user = $request->attributes->get('user');
        if (is_array($user) && isset($user['uuid'])) {
            \App\Telemetry\SentryTelemetry::setUser((string) $user['uuid']);
            // The row was just loaded: permission checks in this request reuse its role.
            PermissionHelper::rememberUser($user);

            $security = self::securityResponse($request, $user);
            if ($security !== null) {
                return $security;
            }

            $maintenance = self::maintenanceResponse($request, $user);
            if ($maintenance !== null) {
                return $maintenance;
            }
        }

        $response = $next($request);

        if ($request->attributes->get('api_client_public_key_auth') === true) {
            // Tell clients that still send the public key to switch to the private key.
            $response->headers->set('Deprecation', 'true');
            $response->headers->set('X-FeatherPanel-Auth-Notice', 'public-key-bearer-deprecated; use the private key');
        }

        // Audit every mutating request made while impersonating (admin X as user Y).
        if ($request->attributes->has('impersonator')) {
            try {
                \App\Helpers\Impersonation::logRequest($request, $response);
            } catch (\Throwable) {
                // Audit logging must never break the response.
            }
        }

        return $response;
    }

    /**
     * Get the authenticated user from the request (if available).
     */
    public static function getCurrentUser(Request $request): ?array
    {
        return $request->attributes->get('user');
    }

    /**
     * Get the API client from the request (if authenticated via API key).
     */
    public static function getCurrentApiClient(Request $request): ?array
    {
        return $request->attributes->get('api_client');
    }

    /**
     * Get the authentication type from the request.
     */
    public static function getAuthType(Request $request): ?string
    {
        return $request->attributes->get('auth_type');
    }

    /**
     * Check if the request is authenticated via API key.
     */
    public static function isApiKeyAuth(Request $request): bool
    {
        return $request->attributes->get('auth_type') === 'api_key';
    }

    /**
     * Check if the request is authenticated via session.
     */
    public static function isSessionAuth(Request $request): bool
    {
        return $request->attributes->get('auth_type') === 'session';
    }

    /**
     * Panel-wide switch for public-key Bearer sign-in (api_clients_allow_public_key_auth).
     *
     * "legacy" (default): only keys created before v1.6.0 may still sign in with their
     * public key. "false": no key may. The old value "true" is read as "legacy", so new
     * keys never accept their public key as a credential.
     */
    public static function publicKeyAuthMode(): string
    {
        try {
            $value = App::getInstance(true)->getConfig()->getSetting(
                ConfigInterface::API_CLIENTS_ALLOW_PUBLIC_KEY_AUTH,
                self::PUBLIC_KEY_AUTH_LEGACY
            );
        } catch (\Throwable) {
            return self::PUBLIC_KEY_AUTH_OFF;
        }

        return self::normalizePublicKeyAuthMode($value);
    }

    /**
     * Map a stored setting value to "legacy" or "false".
     */
    public static function normalizePublicKeyAuthMode(?string $value): string
    {
        return strtolower(trim((string) $value)) === self::PUBLIC_KEY_AUTH_OFF
            ? self::PUBLIC_KEY_AUTH_OFF
            : self::PUBLIC_KEY_AUTH_LEGACY;
    }

    /**
     * Whether this API client may sign in with its public key as Bearer token.
     *
     * @param array<string, mixed> $apiClient
     */
    public static function publicKeyBearerAllowed(array $apiClient, string $mode): bool
    {
        if ($mode !== self::PUBLIC_KEY_AUTH_LEGACY) {
            return false;
        }

        return (int) ($apiClient['public_key_auth'] ?? 0) === 1;
    }

    /**
     * Reject an API key on a panel area it has no scope for.
     *
     * Scopes are stored as {admin: [...], user: [...], server: [...]} by the Calagopus
     * and OAuth2 API flows. The Calagopus compat layer checks its own bucket per
     * endpoint; every other route has to be gated here, otherwise a key issued for
     * "servers only" could rewrite the account, read the admin API or mint new keys.
     * Keys without stored scopes are legacy full-access keys and stay unchanged.
     *
     * @param array<string, mixed>|null $scopes
     */
    private static function apiClientScopeDenied(Request $request, ?array $scopes): ?Response
    {
        if ($scopes === null || $scopes === []) {
            return null;
        }
        // The router matches the decoded path, so compare the same form.
        $path = rawurldecode($request->getPathInfo());
        if (str_starts_with($path, '/api/client')) {
            // Calagopus compat API: scopes are enforced per endpoint inside the controller.
            return null;
        }

        if (str_starts_with($path, '/api/admin')) {
            $bucket = 'admin';
        } elseif (preg_match('#^/api/user/(servers|vm-instances|webspaces)(/|$)#', $path) === 1) {
            $bucket = 'server';
        } elseif (str_starts_with($path, '/api/user')) {
            $bucket = 'user';
        } else {
            return null;
        }

        $allowed = ApiKeyScopes::bucket($scopes, $bucket);
        if (in_array('*', $allowed, true)) {
            return null;
        }

        $requiredScope = $bucket;
        if ($bucket === 'admin') {
            // Every admin route declares the permission node it needs. A scoped key
            // only reaches the routes whose node its admin scopes cover, never the
            // whole admin area because it holds one admin scope.
            $permission = $request->attributes->get('permission');
            $permission = is_string($permission) ? $permission : '';
            if ($permission !== '' && ApiKeyScopes::adminAllows($scopes, $permission)) {
                return null;
            }
            if ($permission !== '') {
                $requiredScope = 'admin.' . $permission;
            }
        }
        // user / server: scoped keys reach the native /api/user routes only with "*".
        // Finer user/server scopes are enforced per endpoint by the /api/client compat API.

        try {
            App::getInstance(true)->getLogger()->warning(
                'API client denied: scope "' . $requiredScope . '" missing for ' . $request->getMethod() . ' ' . $path
            );
        } catch (\Throwable) {
        }

        return ApiResponse::error(
            'This API key has no "' . $requiredScope . '" scope for this endpoint.',
            'API_KEY_SCOPE_DENIED',
            403,
            ['required_scope' => $requiredScope]
        );
    }

    /**
     * Maintenance mode: block everyone without admin dashboard access, except the
     * session and auth endpoints the frontend needs to show the notice and log out.
     */
    private static function maintenanceResponse(Request $request, array $user): ?Response
    {
        $config = App::getInstance(true)->getConfig();
        if ($config->getSetting(ConfigInterface::MAINTENANCE_MODE_ENABLED, 'false') !== 'true') {
            return null;
        }
        $path = $request->getPathInfo();
        foreach (['/api/user/session', '/api/user/auth/', '/api/user/status'] as $allowed) {
            if ($path === $allowed || str_starts_with($path, rtrim($allowed, '/') . '/')) {
                return null;
            }
        }
        if (PermissionHelper::hasPermission((string) $user['uuid'], \App\Permissions::ADMIN_DASHBOARD_VIEW)) {
            return null;
        }
        $message = trim((string) $config->getSetting(ConfigInterface::MAINTENANCE_MODE_MESSAGE, ''));

        return ApiResponse::error(
            $message !== '' ? $message : 'The panel is under maintenance. Please try again later.',
            'MAINTENANCE_MODE',
            503,
            ['maintenance' => true]
        );
    }

    /**
     * Security center rules for signed-in users: IP allow list and required 2FA setup.
     * Session and auth endpoints stay open so the user can set up 2FA or log out.
     */
    private static function securityResponse(Request $request, array $user): ?Response
    {
        $policy = \App\Services\Security\SecurityPolicy::class;
        if (!$policy::ipAllowed($user, CloudFlareRealIP::getRealIP())) {
            return ApiResponse::error('Access from this IP address is not allowed', 'IP_NOT_ALLOWED', 403);
        }
        if ($request->attributes->get('auth_type') !== 'session' || $request->attributes->has('impersonator') || !$policy::requiresTwoFactor($user)) {
            return null;
        }
        $path = $request->getPathInfo();
        if ($path === '/api/user/session' || str_starts_with($path, '/api/user/auth/')) {
            return null;
        }

        return ApiResponse::error('Your role requires two-factor authentication. Set it up to continue.', 'TWO_FACTOR_SETUP_REQUIRED', 403);
    }
}
