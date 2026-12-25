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

namespace App\Controllers\User\Auth;

use App\App;
use App\Chat\User;
use App\Helpers\VpnGuard;
use App\Chat\LdapProvider;
use App\Helpers\AccountBan;
use App\Helpers\ApiResponse;
use OpenApi\Attributes as OA;
use App\Config\ConfigInterface;
use App\Helpers\LdapAuthenticator;
use App\CloudFlare\CloudFlareRealIP;
use App\Helpers\AccountLockoutHelper;
use App\Helpers\EmailDomainValidator;
use App\Plugins\Events\Events\AuthEvent;
use App\Services\Webhooks\WebhookPayloads;
use App\Services\Webhooks\WebhookDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

#[OA\Schema(
    schema: 'LdapLoginRequest',
    type: 'object',
    required: ['provider_uuid', 'username', 'password'],
    properties: [
        new OA\Property(property: 'provider_uuid', type: 'string', description: 'LDAP provider UUID'),
        new OA\Property(property: 'username', type: 'string', minLength: 1, maxLength: 255, description: 'LDAP username'),
        new OA\Property(property: 'password', type: 'string', minLength: 1, maxLength: 255, description: 'LDAP password'),
        new OA\Property(property: 'turnstile_token', type: 'string', description: 'CloudFlare Turnstile token (required if Turnstile is enabled)'),
    ]
)]
class LdapController
{
    #[OA\Put(
        path: '/api/user/auth/ldap/login',
        summary: 'Login via LDAP',
        description: 'Authenticate user against LDAP directory. Supports auto-provisioning if enabled.',
        tags: ['User - Authentication'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/LdapLoginRequest')
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'User logged in successfully',
                content: new OA\JsonContent(ref: '#/components/schemas/LoginResponse')
            ),
            new OA\Response(response: 400, description: 'Bad request - Missing required fields or invalid data'),
            new OA\Response(response: 401, description: 'Unauthorized - Invalid credentials or LDAP authentication failed'),
            new OA\Response(response: 403, description: 'Forbidden - Provider disabled or auto-provisioning disabled'),
            new OA\Response(response: 404, description: 'Not found - Provider not found'),
            new OA\Response(response: 500, description: 'Internal server error'),
        ]
    )]
    public function login(Request $request): Response
    {
        $app = App::getInstance(true);
        $config = $app->getConfig();
        $data = json_decode($request->getContent(), true);

        // Turnstile validation
        if ($config->getSetting(ConfigInterface::TURNSTILE_ENABLED, 'false') == 'true') {
            if (!isset($data['turnstile_token']) || !is_scalar($data['turnstile_token']) || trim((string) $data['turnstile_token']) === '') {
                return ApiResponse::error('Captcha token is required', 'CAPTCHA_TOKEN_REQUIRED');
            }
            if (!\App\Helpers\CaptchaHelper::validate($data['turnstile_token'], CloudFlareRealIP::getRealIP())) {
                return ApiResponse::error('Captcha validation failed', 'CAPTCHA_VALIDATION_FAILED');
            }
        }

        // Validate required fields
        if (!isset($data['provider_uuid']) || !isset($data['username']) || !isset($data['password'])) {
            $missingFields = [];
            if (!isset($data['provider_uuid'])) {
                $missingFields[] = 'provider_uuid';
            }
            if (!isset($data['username'])) {
                $missingFields[] = 'username';
            }
            if (!isset($data['password'])) {
                $missingFields[] = 'password';
            }

            return ApiResponse::error('Missing required fields: ' . implode(', ', $missingFields), 'MISSING_REQUIRED_FIELDS');
        }

        if (!is_scalar($data['provider_uuid']) || !is_scalar($data['username']) || !is_scalar($data['password'])) {
            return ApiResponse::error('Provider UUID, username, and password must be strings', 'INVALID_DATA');
        }

        $providerUuid = trim((string) $data['provider_uuid']);
        $username = trim((string) $data['username']);
        $password = (string) $data['password']; // Don't trim password

        // Validate data
        if (empty($providerUuid) || empty($username) || empty($password)) {
            return ApiResponse::error('Provider UUID, username, and password cannot be empty', 'INVALID_DATA');
        }

        // Get LDAP provider
        $provider = LdapProvider::getProviderByUuid($providerUuid);
        if (!$provider) {
            return ApiResponse::error('LDAP provider not found', 'PROVIDER_NOT_FOUND', 404);
        }

        if (($provider['enabled'] ?? 'false') !== 'true') {
            return ApiResponse::error('LDAP provider is disabled', 'PROVIDER_DISABLED', 403);
        }

        // FP-14: per-account throttle/lockout for LDAP logins, exactly like the
        // password login (the route rate limit is not enough, it can be bypassed
        // by rotating IPs). Never denies the account owner, it only delays.
        $lockoutId = 'ldap-login:' . $providerUuid . ':' . strtolower($username);
        $throttleDelay = AccountLockoutHelper::getEscalatingDelaySeconds($lockoutId);
        if ($throttleDelay > 0) {
            sleep($throttleDelay);
        }

        // Authenticate against LDAP
        $ldap = new LdapAuthenticator($provider);
        $ldapUser = $ldap->authenticate($username, $password);

        if (!$ldapUser) {
            // Emit login failed event
            global $eventManager;
            if (isset($eventManager) && $eventManager !== null) {
                $eventManager->emit(
                    AuthEvent::onAuthLoginFailed(),
                    [
                        'username' => $username,
                        'provider' => $provider['name'],
                        'reason' => 'LDAP_AUTH_FAILED',
                        'error' => $ldap->getLastError(),
                        'ip_address' => CloudFlareRealIP::getRealIP(),
                    ]
                );
            }

            // Count the failure (soft throttle, no hard lockout) and keep the
            // details out of the response: it must not be distinguishable from
            // "user exists, wrong password" (account enumeration).
            AccountLockoutHelper::recordFailure($lockoutId, hardLock: false);
            $app->getLogger()->warning(
                'LDAP authentication failed for provider ' . $provider['name'] . ' (user "' . $username . '"): '
                . ($ldap->getLastError() ?? 'Unknown error')
            );

            return ApiResponse::error('Invalid username or password', 'INVALID_CREDENTIALS', 401);
        }

        // Check if user exists in database
        $userInfo = User::getUserByLdapProviderAndDn($providerUuid, $ldapUser['dn']);

        if (!$userInfo) {
            // Auto-provision user if enabled
            if (($provider['auto_provision'] ?? 'false') !== 'true') {
                // LDAP credentials were valid but there is no panel account and
                // auto-provisioning is off. Answer exactly like a failed login so
                // the response cannot be used to enumerate LDAP users.
                AccountLockoutHelper::recordFailure($lockoutId, hardLock: false);
                $app->getLogger()->warning(
                    'LDAP login rejected: no panel account for DN "' . $ldapUser['dn'] . '" (provider '
                    . $provider['name'] . ') and auto-provisioning is disabled'
                );

                return ApiResponse::error('Invalid username or password', 'INVALID_CREDENTIALS', 401);
            }

            if (VpnGuard::blocksRegistration()) {
                return VpnGuard::response();
            }

            // Create new user
            $userInfo = $this->provisionUser($ldapUser, $provider);
            if (!$userInfo) {
                return ApiResponse::error('Failed to provision user', 'USER_PROVISION_FAILED', 500);
            }
        } else {
            // Sync attributes if enabled
            if (($provider['sync_attributes'] ?? 'false') === 'true') {
                $this->syncUserAttributes($userInfo, $ldapUser);
                $userInfo = User::getUserByUuid((string) $userInfo['uuid']) ?? $userInfo;
            }
        }

        // Check if user is banned
        if (AccountBan::isActive($userInfo)) {
            global $eventManager;
            if ($eventManager !== null) {
                $eventManager->emit(
                    AuthEvent::onAuthLoginFailed(),
                    [
                        'user' => $userInfo,
                        'reason' => 'USER_BANNED',
                        'ip_address' => CloudFlareRealIP::getRealIP(),
                    ]
                );
            }

            return AccountBan::response($userInfo, 401);
        }

        // Successful LDAP login: clear the failure counter for this account.
        AccountLockoutHelper::clear($lockoutId);

        // Complete login using the shared method from LoginController (ban, deletion and 2FA rules included)
        $loginController = new LoginController();

        return $loginController->completeExternalLogin($userInfo);
    }

    /**
     * Link an LDAP directory identity to the authenticated account.
     */
    public function link(Request $request): Response
    {
        $currentUser = $request->attributes->get('user');
        if (!$currentUser || empty($currentUser['uuid'])) {
            return ApiResponse::error('Unauthorized', 'UNAUTHORIZED', 401);
        }

        $data = json_decode($request->getContent(), true);
        if (!is_array($data)) {
            return ApiResponse::error('Invalid request data', 'INVALID_REQUEST_DATA', 400);
        }

        $providerUuid = isset($data['provider_uuid']) ? trim((string) $data['provider_uuid']) : '';
        $username = isset($data['username']) ? trim((string) $data['username']) : '';
        $password = isset($data['password']) ? (string) $data['password'] : '';

        if ($providerUuid === '' || $username === '' || $password === '') {
            return ApiResponse::error(
                'Provider UUID, username, and password are required',
                'MISSING_REQUIRED_FIELDS',
                400
            );
        }

        $provider = LdapProvider::getProviderByUuid($providerUuid);
        if (!$provider) {
            return ApiResponse::error('LDAP provider not found', 'PROVIDER_NOT_FOUND', 404);
        }

        if (($provider['enabled'] ?? 'false') !== 'true') {
            return ApiResponse::error('LDAP provider is disabled', 'PROVIDER_DISABLED', 403);
        }

        $ldap = new LdapAuthenticator($provider);
        $ldapUser = $ldap->authenticate($username, $password);
        if (!$ldapUser) {
            return ApiResponse::error(
                'LDAP authentication failed: ' . ($ldap->getLastError() ?? 'Unknown error'),
                'LDAP_AUTH_FAILED',
                401
            );
        }

        $linkedUser = User::getUserByLdapProviderAndDn($providerUuid, $ldapUser['dn']);
        if ($linkedUser && $linkedUser['uuid'] !== $currentUser['uuid']) {
            return ApiResponse::error('LDAP account is already linked to another user', 'LDAP_ALREADY_LINKED', 409);
        }

        $updated = User::updateUser($currentUser['uuid'], [
            'ldap_provider_uuid' => $providerUuid,
            'ldap_dn' => $ldapUser['dn'],
        ]);

        if (!$updated) {
            return ApiResponse::error('Failed to link LDAP account', 'LDAP_LINK_FAILED', 500);
        }

        return ApiResponse::success([
            'provider_uuid' => $providerUuid,
            'dn' => $ldapUser['dn'],
        ], 'LDAP account linked successfully', 200);
    }

    /**
     * Unlink LDAP from the authenticated account.
     */
    public function unlink(Request $request): Response
    {
        $currentUser = $request->attributes->get('user');
        if (!$currentUser || empty($currentUser['uuid'])) {
            return ApiResponse::error('Unauthorized', 'UNAUTHORIZED', 401);
        }

        $updated = User::updateUser($currentUser['uuid'], [
            'ldap_provider_uuid' => null,
            'ldap_dn' => null,
        ]);

        if (!$updated) {
            return ApiResponse::error('Failed to unlink LDAP account', 'LDAP_UNLINK_FAILED', 500);
        }

        return ApiResponse::success([], 'LDAP account unlinked successfully', 200);
    }

    /**
     * Provision a new user from LDAP data.
     */
    private function provisionUser(array $ldapUser, array $provider): ?array
    {
        $app = App::getInstance(true);
        $logger = $app->getLogger();

        try {
            if (empty($ldapUser['email'])) {
                $logger->error('LDAP: User provisioning failed - no email address. DN: ' . ($ldapUser['dn'] ?? 'unknown') . ', Username: ' . ($ldapUser['username'] ?? 'unknown') . ', Provider: ' . ($provider['name'] ?? 'unknown') . '. Enable "Generate Email if Missing" option in LDAP provider settings.');

                return null;
            }

            $domainRejection = EmailDomainValidator::getRejection($app->getConfig(), $ldapUser['email']);
            if ($domainRejection !== null) {
                $logger->warning(
                    'LDAP: User provisioning rejected by email domain policy. Email: '
                    . $ldapUser['email'] . ', DN: ' . ($ldapUser['dn'] ?? 'unknown') . ', Reason: ' . $domainRejection['code']
                );

                return null;
            }

            // Check if email already exists
            $existingUser = User::getUserByEmail($ldapUser['email']);
            if ($existingUser) {
                $logger->info('LDAP: Linking existing user to LDAP provider. User UUID: ' . $existingUser['uuid'] . ', Email: ' . $ldapUser['email'] . ', DN: ' . $ldapUser['dn'] . ', Provider: ' . $provider['name']);

                // Link existing user to LDAP
                User::updateUser($existingUser['uuid'], [
                    'ldap_provider_uuid' => $provider['uuid'],
                    'ldap_dn' => $ldapUser['dn'],
                ]);

                return User::getUserByUuid($existingUser['uuid']);
            }

            // Generate username if not provided
            $username = $ldapUser['username'] ?? explode('@', $ldapUser['email'])[0];

            // Ensure username is unique
            $baseUsername = $username;
            $counter = 1;
            while (User::getUserByUsername($username)) {
                $username = $baseUsername . $counter;
                ++$counter;
            }

            // Create user - first_name and last_name are REQUIRED by User::createUser
            $uuid = User::generateUuid();
            $userData = [
                'uuid' => $uuid,
                'username' => $username,
                'email' => $ldapUser['email'],
                'password' => \App\Helpers\PasswordHasher::hash(bin2hex(random_bytes(32))), // Random password (won't be used)
                'remember_token' => bin2hex(random_bytes(32)),
                'first_name' => $ldapUser['first_name'] ?? $username, // Default to username if not provided
                'last_name' => $ldapUser['last_name'] ?? 'User', // Default to 'User' if not provided
                'ldap_provider_uuid' => $provider['uuid'],
                'ldap_dn' => $ldapUser['dn'],
                'banned' => 'false',
                'two_fa_enabled' => 'false',
            ];

            $logger->info('LDAP: Creating new user from LDAP authentication. Username: ' . $username . ', Email: ' . $ldapUser['email'] . ', DN: ' . $ldapUser['dn'] . ', Provider: ' . $provider['name']);

            $userId = User::createUser($userData);
            if (!$userId) {
                $logger->error('LDAP: User creation failed - database insert returned false. Username: ' . $username . ', Email: ' . $ldapUser['email'] . ', DN: ' . $ldapUser['dn']);

                return null;
            }

            $logger->info('LDAP: User provisioned successfully. User ID: ' . $userId . ', UUID: ' . $uuid . ', Username: ' . $username . ', Email: ' . $ldapUser['email']);

            WebhookDispatcher::dispatch('user.created', static fn (): array => [
                'user' => WebhookPayloads::user(User::getUserByUuid($uuid)),
                'source' => 'ldap',
                'actor' => null,
            ]);

            return User::getUserByUuid($uuid);
        } catch (\Exception $e) {
            $logger->error('LDAP: User provisioning exception - ' . $e->getMessage() . '. DN: ' . ($ldapUser['dn'] ?? 'unknown') . ', Email: ' . ($ldapUser['email'] ?? 'unknown'));

            return null;
        }
    }

    /**
     * Sync user attributes from LDAP.
     */
    private function syncUserAttributes(array $userInfo, array $ldapUser): void
    {
        $updates = [];

        if (!empty($ldapUser['email']) && $ldapUser['email'] !== $userInfo['email']) {
            $app = App::getInstance(true);
            $domainRejection = EmailDomainValidator::getRejection($app->getConfig(), $ldapUser['email']);
            if ($domainRejection !== null) {
                $app->getLogger()->warning(
                    'LDAP: Skipped email sync domain policy. User UUID: ' . ($userInfo['uuid'] ?? 'unknown')
                    . ', Attempted email: ' . $ldapUser['email'] . ', Reason: ' . $domainRejection['code']
                );
            } else {
                // Only update email if it's not already taken by another user
                $existingUser = User::getUserByEmail($ldapUser['email']);
                if (!$existingUser || $existingUser['uuid'] === $userInfo['uuid']) {
                    $updates['email'] = $ldapUser['email'];
                }
            }
        }

        if (!empty($ldapUser['first_name']) && $ldapUser['first_name'] !== ($userInfo['first_name'] ?? null)) {
            $updates['first_name'] = $ldapUser['first_name'];
        }

        if (!empty($ldapUser['last_name']) && $ldapUser['last_name'] !== ($userInfo['last_name'] ?? null)) {
            $updates['last_name'] = $ldapUser['last_name'];
        }

        if (!empty($updates)) {
            User::updateUser($userInfo['uuid'], $updates);
        }
    }
}
