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
use App\Chat\Role;
use App\Chat\User;
use App\Chat\Activity;
use App\Chat\SsoToken;
use App\Helpers\VpnGuard;
use App\Helpers\AccountBan;
use App\Chat\UserPreference;
use App\Helpers\ApiResponse;
use OpenApi\Attributes as OA;
use App\Config\ConfigInterface;
use App\Helpers\UserDeviceTracker;
use App\CloudFlare\CloudFlareRealIP;
use App\Helpers\SessionCookieHelper;
use App\Helpers\AccountLockoutHelper;
use App\Plugins\Events\Events\AuthEvent;
use App\Helpers\PasswordResetTokenHelper;
use App\Helpers\TwoFactorChallengeHelper;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\RedirectResponse;

#[OA\Schema(
    schema: 'LoginRequest',
    type: 'object',
    required: ['username_or_email', 'password'],
    properties: [
        new OA\Property(property: 'username_or_email', type: 'string', minLength: 3, maxLength: 255, description: 'User email address or username'),
        new OA\Property(property: 'password', type: 'string', minLength: 8, maxLength: 255, description: 'User password'),
        new OA\Property(property: 'turnstile_token', type: 'string', description: 'CloudFlare Turnstile token (required if Turnstile is enabled)'),
    ]
)]
#[OA\Schema(
    schema: 'LoginResponse',
    type: 'object',
    properties: [
        new OA\Property(property: 'user', type: 'object', description: 'User information'),
        new OA\Property(property: 'preferences', type: 'object', description: 'User preferences'),
        new OA\Property(property: 'message', type: 'string', description: 'Success message'),
    ]
)]
#[OA\Schema(
    schema: 'TwoFactorRequiredResponse',
    type: 'object',
    properties: [
        new OA\Property(property: 'email', type: 'string', description: 'User email address'),
        new OA\Property(property: 'challenge', type: 'string', description: 'Short-lived token proving password auth succeeded; required for /two-factor'),
        new OA\Property(property: 'message', type: 'string', description: '2FA required message'),
    ]
)]
class LoginController
{
    #[OA\Put(
        path: '/api/user/auth/login',
        summary: 'Login user',
        description: 'Authenticate user with username or email and password. Includes CloudFlare Turnstile validation if enabled. Returns 2FA requirement if enabled.',
        tags: ['User - Authentication'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/LoginRequest')
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'User logged in successfully or two-factor authentication required',
                content: new OA\JsonContent(
                    oneOf: [
                        new OA\Schema(ref: '#/components/schemas/LoginResponse'),
                        new OA\Schema(ref: '#/components/schemas/TwoFactorRequiredResponse'),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Missing required fields, invalid username or email format, Turnstile validation failed, or Turnstile keys not set'),
            new OA\Response(response: 401, description: 'Unauthorized - Invalid credentials, user is banned, or authentication otherwise rejected'),
            new OA\Response(response: 500, description: 'Internal server error - Remember token not set'),
        ]
    )]
    public function put(Request $request): Response
    {
        $app = App::getInstance(true);
        $config = $app->getConfig();
        $data = json_decode($request->getContent(), true);

        // Handle Discord OAuth login
        $discordToken = $data['discord_token'] ?? null;
        if ($discordToken !== null && !is_string($discordToken)) {
            return ApiResponse::error('Invalid or expired Discord token', 'INVALID_DISCORD_TOKEN', 400);
        }
        if ($discordToken) {
            $discordController = new DiscordController();
            $userInfo = $discordController->authenticateWithToken($discordToken, $request);

            if (!$userInfo) {
                return ApiResponse::error('Invalid or expired Discord token', 'INVALID_DISCORD_TOKEN', 400);
            }

            // Same ban, deletion and 2FA rules as every other sign-in method
            return $this->completeExternalLogin($userInfo);
        }

        // Handle Google / GitHub / OIDC sign-in handoff (same ban, deletion and 2FA rules as password login)
        $ssoLoginToken = $data['sso_login_token'] ?? null;
        if ($ssoLoginToken !== null) {
            $handoff = is_string($ssoLoginToken) ? SsoController::consumeHandoff($ssoLoginToken, $request) : null;
            $userInfo = $handoff !== null ? User::getUserByUuid((string) $handoff['user_uuid']) : null;
            if ($userInfo === null) {
                return ApiResponse::error('Invalid or expired sign-in token', 'INVALID_SSO_LOGIN_TOKEN', 400);
            }
            $gate = $this->externalLoginGate($userInfo);
            if ($gate !== null) {
                return $gate;
            }
            SsoController::audit($userInfo['uuid'], 'sso_login', 'Signed in with ' . SsoController::label((string) $handoff['provider']));

            return $this->completeLogin($userInfo);
        }

        // Handle SSO token login
        $ssoToken = $data['sso_token'] ?? null;
        if ($ssoToken !== null && !is_string($ssoToken)) {
            return ApiResponse::error('Invalid or expired SSO token', 'INVALID_SSO_TOKEN', 400);
        }
        if ($ssoToken) {
            $record = SsoToken::getValidToken($ssoToken);
            if ($record === null || !isset($record['user_uuid'])) {
                return ApiResponse::error('Invalid or expired SSO token', 'INVALID_SSO_TOKEN', 400);
            }

            // Single-use token: mark as used
            SsoToken::markTokenUsed((int) $record['id']);

            $userInfo = User::getUserByUuid($record['user_uuid']);
            if (!$userInfo) {
                return ApiResponse::error('User not found for SSO token', 'SSO_USER_NOT_FOUND', 404);
            }

            return $this->completeLogin($userInfo);
        }

        if ($config->getSetting(ConfigInterface::TURNSTILE_ENABLED, 'false') == 'true') {
            if (!isset($data['turnstile_token']) || !is_scalar($data['turnstile_token']) || trim((string) $data['turnstile_token']) === '') {
                return ApiResponse::error('Captcha token is required', 'CAPTCHA_TOKEN_REQUIRED');
            }
            if (!\App\Helpers\CaptchaHelper::validate($data['turnstile_token'], CloudFlareRealIP::getRealIP())) {
                return ApiResponse::error('Captcha validation failed', 'CAPTCHA_VALIDATION_FAILED');
            }
        }

        // Validate required fields - support both 'email' (legacy) and 'username_or_email'
        $usernameOrEmail = $data['username_or_email'] ?? $data['email'] ?? null;
        if (!$usernameOrEmail || !isset($data['password'])) {
            $missingFields = [];
            if (!$usernameOrEmail) {
                $missingFields[] = 'username_or_email';
            }
            if (!isset($data['password'])) {
                $missingFields[] = 'password';
            }
            if (!empty($missingFields)) {
                return ApiResponse::error('Missing required fields: ' . implode(', ', $missingFields), 'MISSING_REQUIRED_FIELDS');
            }
        }

        // Validate data types
        if (!is_string($usernameOrEmail)) {
            return ApiResponse::error('Username or email must be a string', 'INVALID_DATA_TYPE');
        }
        if (!is_string($data['password'])) {
            return ApiResponse::error('Password must be a string', 'INVALID_DATA_TYPE');
        }

        $usernameOrEmail = trim($usernameOrEmail);
        $data['password'] = trim($data['password']);

        // Validate data length
        if (strlen($usernameOrEmail) < 3) {
            return ApiResponse::error('Username or email must be at least 3 characters long', 'INVALID_DATA_LENGTH');
        }
        if (strlen($usernameOrEmail) > 255) {
            return ApiResponse::error('Username or email must be less than 255 characters long', 'INVALID_DATA_LENGTH');
        }
        if (strlen($data['password']) < 8) {
            return ApiResponse::error('Password must be at least 8 characters long', 'INVALID_DATA_LENGTH');
        }
        if (strlen($data['password']) > 255) {
            return ApiResponse::error('Password must be less than 255 characters long', 'INVALID_DATA_LENGTH');
        }

        // Validate format - must be either valid email or valid username
        $isEmail = filter_var($usernameOrEmail, FILTER_VALIDATE_EMAIL);
        $isUsername = preg_match('/^[a-zA-Z0-9_]+$/', $usernameOrEmail);
        if (!$isEmail && !$isUsername) {
            return ApiResponse::error('Invalid username or email address format', 'INVALID_USERNAME_OR_EMAIL');
        }

        // Try to get user by email first, then by username
        $userInfo = null;
        if ($isEmail) {
            $userInfo = User::getUserByEmail($usernameOrEmail);
        }
        if ($userInfo == null) {
            $userInfo = User::getUserByUsername($usernameOrEmail);
        }
        if ($userInfo == null) {
            // Emit login failed event
            global $eventManager;
            if (isset($eventManager) && $eventManager !== null) {
                $eventManager->emit(
                    AuthEvent::onAuthLoginFailed(),
                    [
                        'username_or_email' => $usernameOrEmail,
                        'reason' => 'USER_NOT_FOUND',
                        'ip_address' => CloudFlareRealIP::getRealIP(),
                    ]
                );
            }

            // Run a dummy password check against a fixed hash so that the
            // response timing for "unknown user" is close to the "wrong password"
            // path below, and return the same generic error/code in both cases
            // to avoid leaking whether an account exists (account enumeration).
            \App\Helpers\PasswordHasher::verify((string) $data['password'], \App\Helpers\PasswordHasher::timingDummyHash());

            return ApiResponse::error('Invalid username, email address, or password', 'INVALID_CREDENTIALS');
        }
        if (($userInfo['deleted'] ?? 'false') === 'true') {
            return ApiResponse::error('Account is deleted', 'ACCOUNT_DELETED', 403);
        }

        // Per-account escalating delay (not a hard lockout): slows credential
        // stuffing across rotating IPs without denying the account owner.
        // Always continue to password_verify so a correct password still wins.
        $lockoutId = 'login:' . $userInfo['uuid'];
        $throttleDelay = AccountLockoutHelper::getEscalatingDelaySeconds($lockoutId);
        if ($throttleDelay > 0) {
            sleep($throttleDelay);
        }

        // When OIDC has disabled local login, only allow local login for admins (before password check to avoid leaking valid-credential signal)
        if ($config->getSetting(ConfigInterface::OIDC_DISABLE_LOCAL_LOGIN, 'false') === 'true') {
            if (!\App\Helpers\PermissionHelper::hasPermission($userInfo['uuid'], \App\Permissions::ADMIN_ROOT)) {
                return ApiResponse::error('Local login is disabled', 'LOCAL_LOGIN_DISABLED', 403);
            }
        }

        if (!\App\Helpers\PasswordHasher::verify((string) $data['password'], (string) $userInfo['password'])) {
            // Emit login failed event
            global $eventManager;
            if (isset($eventManager) && $eventManager !== null) {
                $eventManager->emit(
                    AuthEvent::onAuthLoginFailed(),
                    [
                        'user' => $userInfo,
                        'reason' => 'INVALID_PASSWORD',
                        'ip_address' => CloudFlareRealIP::getRealIP(),
                    ]
                );
            }

            // Count failures for escalating delay; do not hard-lock the account.
            AccountLockoutHelper::recordFailure($lockoutId, hardLock: false);

            return ApiResponse::error('Invalid username, email address, or password', 'INVALID_CREDENTIALS');
        }

        // Successful password check: clear any prior failure count for this account.
        AccountLockoutHelper::clear($lockoutId);

        // After the password check: only the account owner may learn about the ban.
        if (AccountBan::isActive($userInfo)) {
            // Emit login failed event
            global $eventManager;
            if (isset($eventManager) && $eventManager !== null) {
                $eventManager->emit(
                    AuthEvent::onAuthLoginFailed(),
                    [
                        'user' => $userInfo,
                        'reason' => 'USER_BANNED',
                        'ip_address' => CloudFlareRealIP::getRealIP(),
                    ]
                );
            }

            return AccountBan::response($userInfo);
        }

        // Older hashes (for example bcrypt) are upgraded to the current algorithm in place.
        if (\App\Helpers\PasswordHasher::upgradeAfterLogin($userInfo, (string) $data['password'])) {
            $userInfo = User::getUserByUuid((string) $userInfo['uuid']) ?? $userInfo;
        }

        $requiresEmailVerification = $config->getSetting(ConfigInterface::REGISTRATION_REQUIRE_EMAIL_VERIFICATION, 'false') === 'true';
        $isEmailVerified = PasswordResetTokenHelper::isEmailVerified($userInfo['mail_verify'] ?? null);
        if ($requiresEmailVerification && !$isEmailVerified) {
            return ApiResponse::error('Email verification is required before login. Please verify your email first.', 'EMAIL_NOT_VERIFIED', 403);
        }

        // 2FA logic
        if (isset($userInfo['two_fa_enabled']) && $userInfo['two_fa_enabled'] == 'true') {
            // Do NOT set session/cookie yet
            $challenge = TwoFactorChallengeHelper::issue($userInfo['uuid']);
            if ($challenge === null) {
                return ApiResponse::error(
                    'Two-factor authentication is temporarily unavailable. Please try again shortly.',
                    '2FA_UNAVAILABLE',
                    503
                );
            }

            return ApiResponse::error('2FA required', 'TWO_FACTOR_REQUIRED', 401, [
                'email' => $userInfo['email'],
                'challenge' => $challenge,
            ]);
        }

        // Use the common login completion method
        return $this->completeLogin($userInfo);
    }

    /**
     * Finish a sign-in that was proven by another system (Discord, LDAP, ...).
     *
     * Applies the same ban, deletion and two-factor rules as the password form
     * before a session is created.
     */
    public function completeExternalLogin(array $userInfo, ?string $redirectTo = null): Response
    {
        $gate = $this->externalLoginGate($userInfo);
        if ($gate !== null) {
            return $gate;
        }

        return $this->completeLogin($userInfo, $redirectTo);
    }

    /**
     * Return an error response when the account may not sign in yet, or null to continue.
     */
    public function externalLoginGate(array $userInfo): ?Response
    {
        if (AccountBan::isActive($userInfo)) {
            return AccountBan::response($userInfo);
        }
        if (($userInfo['deleted'] ?? 'false') === 'true') {
            return ApiResponse::error('Account is deleted', 'ACCOUNT_DELETED', 403);
        }
        if (($userInfo['two_fa_enabled'] ?? 'false') === 'true') {
            $challenge = TwoFactorChallengeHelper::issue((string) $userInfo['uuid']);
            if ($challenge === null) {
                return ApiResponse::error('Two-factor authentication is temporarily unavailable. Please try again shortly.', '2FA_UNAVAILABLE', 503);
            }

            return ApiResponse::error('2FA required', 'TWO_FACTOR_REQUIRED', 401, [
                'email' => $userInfo['email'],
                'challenge' => $challenge,
            ]);
        }

        return null;
    }

    /**
     * Complete login process - set session, log activity, emit event, and return user data.
     *
     * This method is public so that other authentication flows (e.g. OAuth/OIDC)
     * can reuse the same session and activity logic.
     */
    public function completeLogin(array $userInfo, ?string $redirectTo = null): Response
    {
        $app = App::getInstance(true);

        $vpnResponse = VpnGuard::denyLogin($userInfo);
        if ($vpnResponse !== null) {
            return $vpnResponse;
        }

        // Logging in cancels a pending self-service account deletion request
        if (\App\Services\User\UserDeletionService::hasPendingDeletion($userInfo)) {
            \App\Services\User\UserDeletionService::cancelPendingDeletion($userInfo);
            $userInfo['deletion_requested_at'] = null;
            $userInfo['deletion_scheduled_at'] = null;
            $userInfo['deletion_mode'] = null;
        }

        // Security center: panel IP allow list, then a heads-up email for a new sign-in IP.
        $loginIp = CloudFlareRealIP::getRealIP();
        if (!\App\Services\Security\SecurityPolicy::ipAllowed($userInfo, $loginIp)) {
            return ApiResponse::error('Signing in from this IP address is not allowed', 'IP_NOT_ALLOWED', 403);
        }
        \App\Services\Security\SecurityPolicy::maybeSendNewLoginAlert($userInfo, $loginIp, $_SERVER['HTTP_USER_AGENT'] ?? null);

        // Session cookie requires a non-empty remember_token; older rows may have NULL/empty.
        $token = User::ensureRememberToken($userInfo['uuid'], $userInfo['remember_token'] ?? null);
        if ($token === false) {
            return ApiResponse::error('Remember token not set', 'REMEMBER_TOKEN_NOT_SET');
        }
        $userInfo['remember_token'] = $token;
        SessionCookieHelper::startSession($userInfo, $token, time() + 60 * 60 * 24 * 30);
        User::updateUser($userInfo['uuid'], ['last_ip' => CloudFlareRealIP::getRealIP()]);
        UserDeviceTracker::trackFromGlobals($userInfo);

        Activity::createActivity([
            'user_uuid' => $userInfo['uuid'],
            'name' => 'login',
            'context' => 'User logged in',
            'ip_address' => CloudFlareRealIP::getRealIP(),
        ]);

        // Emit event
        global $eventManager;
        if (isset($eventManager) && $eventManager !== null) {
            $eventManager->emit(
                AuthEvent::onAuthLoginSuccess(),
                [
                    'user' => $userInfo,
                ]
            );
        }

        // Unset stuff thats dangerous
        $userInfo = User::stripSensitiveFields($userInfo);

        if ($app->isDemoMode()) {
            $userInfo['first_ip'] = $app->getIPIntoFBIFormat();
            $userInfo['last_ip'] = $app->getIPIntoFBIFormat();
        }

        // Attach role so clients that hydrate from the login payload match /user/session. CUz it was broken and didn't load shit XD
        $roleId = $userInfo['role_id'] ?? null;
        $role = null;
        if ($roleId && is_numeric($roleId)) {
            $role = Role::getById((int) $roleId);
        }
        $userInfo['role'] = [
            'name' => $role ? ($role['name'] ?? $roleId) : $roleId,
            'display_name' => $role ? ($role['display_name'] ?? 'User') : 'User',
            'custom_badge' => $role ? ($role['custom_badge'] ?? null) : null,
            'badge_icon' => $role ? ($role['badge_icon'] ?? null) : null,
            'color' => $role ? ($role['color'] ?? '#666666') : '#666666',
        ];

        // Load user preferences
        $preferences = UserPreference::getPreferences($userInfo['uuid']);

        if (is_string($redirectTo) && $redirectTo !== '') {
            return new RedirectResponse($redirectTo);
        }

        return ApiResponse::success([
            'user' => $userInfo,
            'preferences' => $preferences,
        ], 'User logged in successfully', 200);
    }
}
