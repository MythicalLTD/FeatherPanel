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
use App\Chat\Activity;
use App\Helpers\VpnGuard;
use App\Helpers\AccountBan;
use App\Helpers\ApiResponse;
use OpenApi\Attributes as OA;
use App\Config\ConfigInterface;
use PragmaRX\Google2FA\Google2FA;
use App\Middleware\AuthMiddleware;
use App\CloudFlare\CloudFlareRealIP;
use App\Helpers\SessionCookieHelper;
use App\Helpers\AccountLockoutHelper;
use App\Plugins\Events\Events\AuthEvent;
use App\Helpers\TwoFactorChallengeHelper;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

#[OA\Schema(
    schema: 'TwoFactorEnableRequest',
    type: 'object',
    required: ['code', 'secret'],
    properties: [
        new OA\Property(property: 'code', type: 'string', minLength: 6, maxLength: 6, description: '6-digit TOTP code'),
        new OA\Property(property: 'secret', type: 'string', minLength: 16, maxLength: 16, description: '16-character secret key'),
        new OA\Property(property: 'turnstile_token', type: 'string', description: 'CloudFlare Turnstile token (required if Turnstile is enabled)'),
    ]
)]
#[OA\Schema(
    schema: 'TwoFactorEnableResponse',
    type: 'object',
    properties: [
        new OA\Property(property: 'user', type: 'object', description: 'User information'),
        new OA\Property(property: 'message', type: 'string', description: 'Success message'),
    ]
)]
#[OA\Schema(
    schema: 'TwoFactorSetupResponse',
    type: 'object',
    properties: [
        new OA\Property(property: 'qr_code_url', type: 'string', description: 'QR code URL for authenticator app'),
        new OA\Property(property: 'secret', type: 'string', description: 'Secret key for manual entry'),
        new OA\Property(property: 'message', type: 'string', description: 'Success message'),
    ]
)]
#[OA\Schema(
    schema: 'TwoFactorVerifyRequest',
    type: 'object',
    required: ['email', 'code', 'challenge'],
    properties: [
        new OA\Property(property: 'email', type: 'string', format: 'email', description: 'User email address'),
        new OA\Property(property: 'code', type: 'string', minLength: 6, maxLength: 6, description: '6-digit TOTP code'),
        new OA\Property(property: 'challenge', type: 'string', minLength: 64, maxLength: 64, description: 'Challenge token from the password authentication step (TWO_FACTOR_REQUIRED)'),
    ]
)]
#[OA\Schema(
    schema: 'TwoFactorVerifyResponse',
    type: 'object',
    properties: [
        new OA\Property(property: 'user', type: 'object', description: 'User information'),
        new OA\Property(property: 'message', type: 'string', description: 'Success message'),
    ]
)]
class TwoFactorController
{
    #[OA\Put(
        path: '/api/user/auth/two-factor',
        summary: 'Enable two-factor authentication',
        description: 'Enable two-factor authentication for the authenticated user using TOTP code verification. Includes CloudFlare Turnstile validation if enabled.',
        tags: ['User - Authentication'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/TwoFactorEnableRequest')
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'Two-factor authentication enabled successfully',
                content: new OA\JsonContent(ref: '#/components/schemas/TwoFactorEnableResponse')
            ),
            new OA\Response(response: 400, description: 'Bad request - Missing required fields, invalid code length, Turnstile validation failed, or Turnstile keys not set'),
            new OA\Response(response: 401, description: 'Unauthorized - Invalid TOTP code or user is banned'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to enable 2FA'),
        ]
    )]
    public function put(Request $request): Response
    {
        $app = App::getInstance(true);
        $config = $app->getConfig();
        $data = json_decode($request->getContent(), true);
        if ($app->isDemoMode()) {
            return ApiResponse::error('Demo mode is enabled', 'DEMO_MODE_ENABLED');
        }
        global $eventManager;
        // Setting up a new authenticator changes how this account confirms
        // sensitive actions, so it needs a confirmed session first (checked
        // before the captcha so the retried request can reuse its token).
        $reauth = \App\Helpers\StepUpAuth::require($request, \App\Helpers\StepUpAuth::ACTION_ACCOUNT_SECURITY);
        if ($reauth !== null) {
            return $reauth;
        }
        if ($config->getSetting(ConfigInterface::TURNSTILE_ENABLED, 'false') == 'true') {
            if (!isset($data['turnstile_token']) || !is_scalar($data['turnstile_token']) || trim((string) $data['turnstile_token']) === '') {
                return ApiResponse::error('Captcha token is required', 'CAPTCHA_TOKEN_REQUIRED');
            }
            if (!\App\Helpers\CaptchaHelper::validate($data['turnstile_token'], CloudFlareRealIP::getRealIP())) {
                return ApiResponse::error('Captcha validation failed', 'CAPTCHA_VALIDATION_FAILED');
            }
        }

        // Validate required fields
        $requiredFields = ['code', 'secret'];
        $missingFields = [];
        foreach ($requiredFields as $field) {
            if (!isset($data[$field]) || !is_scalar($data[$field]) || trim((string) $data[$field]) === '') {
                $missingFields[] = $field;
            }
        }
        if (!empty($missingFields)) {
            return ApiResponse::error('Missing required fields: ' . implode(', ', $missingFields), 'MISSING_REQUIRED_FIELDS');
        }

        // Validate data types and format
        foreach (['code', 'secret'] as $field) {
            if (!is_string($data[$field])) {
                return ApiResponse::error(ucfirst(str_replace('_', ' ', $field)) . ' must be a string', 'INVALID_DATA_TYPE');
            }
            $data[$field] = trim($data[$field]);
        }

        // Validate data length
        $lengthRules = [
            'code' => [6, 6],
            'secret' => [16, 16],
        ];
        foreach ($lengthRules as $field => [$min, $max]) {
            $len = strlen($data[$field]);
            if ($len < $min) {
                return ApiResponse::error(ucfirst(str_replace('_', ' ', $field)) . " must be at least $min characters long", 'INVALID_DATA_LENGTH');
            }
            if ($len > $max) {
                return ApiResponse::error(ucfirst(str_replace('_', ' ', $field)) . " must be less than $max characters long", 'INVALID_DATA_LENGTH');
            }
        }

        $userInfo = AuthMiddleware::getCurrentUser($request);
        if ($userInfo === null) {
            return ApiResponse::error('You are not allowed to access this resource!', 'INVALID_ACCOUNT_TOKEN', 401);
        }

        // Verify code
        $google2fa = new Google2FA();
        if (!$google2fa->verifyKey($data['secret'], $data['code'])) {
            return ApiResponse::error('Invalid code', 'INVALID_CODE');
        }
        if (AccountBan::isActive($userInfo)) {
            return AccountBan::response($userInfo);
        }

        $update = ['two_fa_enabled' => 'true', 'two_fa_key' => $data['secret']];
        // While impersonating, the request IP belongs to the staff member.
        if (!$request->attributes->has('impersonator')) {
            $update['last_ip'] = CloudFlareRealIP::getRealIP();
        }
        User::updateUser($userInfo['uuid'], $update);

        // Enabling 2FA has to end the sessions that were opened without it, otherwise a
        // session stolen before the switch keeps working and can even mint new ones.
        // Legacy account-token cookies have no session row (currentId null): leave those alone.
        $currentSessionId = \App\Chat\UserSession::currentId();
        if ($currentSessionId !== null) {
            \App\Chat\UserSession::revokeOthers((int) $userInfo['id'], $currentSessionId);
        }

        Activity::createActivity([
            'user_uuid' => $userInfo['uuid'],
            'name' => 'two_fa_enabled',
            'context' => '2FA enabled',
            'ip_address' => CloudFlareRealIP::getRealIP(),
        ]);

        // Emit event
        global $eventManager;
        if (isset($eventManager) && $eventManager !== null) {
            $eventManager->emit(
                AuthEvent::onAuth2FAEnabled(),
                [
                    'user' => $userInfo,
                ]
            );
        }

        return ApiResponse::success(User::stripSensitiveFields($userInfo), 'Two factor authentication enabled', 200);
    }

    #[OA\Get(
        path: '/api/user/auth/two-factor',
        summary: 'Get two-factor setup',
        description: 'Get QR code URL and secret key for setting up two-factor authentication with an authenticator app.',
        tags: ['User - Authentication'],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Two-factor setup information retrieved successfully',
                content: new OA\JsonContent(ref: '#/components/schemas/TwoFactorSetupResponse')
            ),
            new OA\Response(response: 400, description: 'Bad request - Two-factor authentication already enabled'),
            new OA\Response(response: 401, description: 'Unauthorized - User not authenticated'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to generate setup information'),
        ]
    )]
    public function get(Request $request): Response
    {
        $app = App::getInstance(true);
        $config = $app->getConfig();
        $data = json_decode($request->getContent(), true);
        $userInfo = AuthMiddleware::getCurrentUser($request);
        if ($userInfo === null) {
            return ApiResponse::error('You are not allowed to access this resource!', 'INVALID_ACCOUNT_TOKEN', 401);
        }

        if ($userInfo['two_fa_enabled'] == 'true') {
            return ApiResponse::error('Two factor authentication is enabled', 'TWO_FACTOR_AUTH_ENABLED');
        }

        $google2fa = new Google2FA();
        $secret = $google2fa->generateSecretKey();
        $qrCodeUrl = $google2fa->getQRCodeUrl(
            $config->getSetting(ConfigInterface::APP_NAME, 'FeatherPanel'),
            $userInfo['email'],
            $secret
        );

        // Emit 2FA setup event
        global $eventManager;
        if (isset($eventManager) && $eventManager !== null) {
            $eventManager->emit(
                AuthEvent::onAuth2FASetup(),
                [
                    'user' => $userInfo,
                ]
            );
        }

        return ApiResponse::success([
            'qr_code_url' => $qrCodeUrl,
            'secret' => $secret,
        ], 'Here is your two factor authentication secret', 200);
    }

    #[OA\Post(
        path: '/api/user/auth/two-factor',
        summary: 'Verify two-factor code',
        description: 'Verify two-factor authentication code during login process to complete authentication.',
        tags: ['User - Authentication'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/TwoFactorVerifyRequest')
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'Two-factor authentication verified successfully',
                content: new OA\JsonContent(ref: '#/components/schemas/TwoFactorVerifyResponse')
            ),
            new OA\Response(response: 400, description: 'Bad request - Missing email, code, or challenge'),
            new OA\Response(response: 401, description: 'Unauthorized - 2FA not enabled, invalid code, or missing/invalid challenge'),
            new OA\Response(
                response: 429,
                description: 'Too many failed 2FA attempts for this account',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'error_code', type: 'string', example: 'ACCOUNT_LOCKED'),
                        new OA\Property(property: 'error_message', type: 'string'),
                        new OA\Property(
                            property: 'data',
                            type: 'object',
                            properties: [
                                new OA\Property(property: 'retry_after', type: 'integer', description: 'Seconds until lockout expires'),
                            ]
                        ),
                    ]
                )
            ),
            new OA\Response(response: 500, description: 'Internal server error - Failed to verify 2FA'),
        ]
    )]
    public function post(Request $request): Response
    {
        $data = json_decode($request->getContent(), true);

        // Find user by email (from login step)
        if (!isset($data['email']) || !isset($data['code']) || !is_string($data['email']) || !is_scalar($data['code'])) {
            return ApiResponse::error('Missing email or code', 'MISSING_REQUIRED_FIELDS');
        }
        $userInfo = User::getUserByEmail($data['email']);
        if (!$userInfo || $userInfo['two_fa_enabled'] !== 'true') {
            return ApiResponse::error('2FA not enabled', 'two_fa_NOT_ENABLED');
        }

        // Require proof that primary auth (password/passkey/email OTP) succeeded.
        // Without this, anyone could brute-force TOTP codes with only an email.
        $challenge = isset($data['challenge']) && is_string($data['challenge']) ? trim($data['challenge']) : '';
        if (!TwoFactorChallengeHelper::validate($challenge, $userInfo['uuid'])) {
            return ApiResponse::error('Invalid or expired 2FA challenge', 'INVALID_2FA_CHALLENGE', 401);
        }

        // Atomic per-account attempt gate: reserve before verifyKey so concurrent
        // requests cannot all pass a non-atomic getLockoutRemaining check.
        $lockoutId = '2fa:' . $userInfo['uuid'];
        if (!AccountLockoutHelper::reserveHardLockAttempt($lockoutId, maxAttempts: 5, lockoutSeconds: 900)) {
            $lockoutRemaining = AccountLockoutHelper::getLockoutRemaining($lockoutId);

            return ApiResponse::error(
                'Too many failed 2FA attempts. Try again in ' . ceil(max(1, $lockoutRemaining) / 60) . ' minute(s).',
                'ACCOUNT_LOCKED',
                429,
                ['retry_after' => max(1, $lockoutRemaining)]
            );
        }

        if (!\App\Helpers\TotpVerifier::verify($userInfo, (string) $data['code'])) {
            // Emit 2FA failed event
            global $eventManager;
            if (isset($eventManager) && $eventManager !== null) {
                $eventManager->emit(
                    AuthEvent::onAuth2FAFailed(),
                    [
                        'user' => $userInfo,
                        'ip_address' => CloudFlareRealIP::getRealIP(),
                    ]
                );
            }

            // Failure already counted by reserveHardLockAttempt().
            return ApiResponse::error('Invalid 2FA code', 'INVALID_CODE');
        }

        AccountLockoutHelper::clear($lockoutId);
        TwoFactorChallengeHelper::clear($challenge);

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

        // Set session/cookie and allow login
        $token = User::ensureRememberToken($userInfo['uuid'], $userInfo['remember_token'] ?? null);
        if ($token === false) {
            return ApiResponse::error('Remember token not set', 'REMEMBER_TOKEN_NOT_SET');
        }
        $userInfo['remember_token'] = $token;
        SessionCookieHelper::startSession($userInfo, $token, time() + 60 * 60 * 24 * 30);
        User::updateUser($userInfo['uuid'], ['last_ip' => CloudFlareRealIP::getRealIP()]);

        Activity::createActivity([
            'user_uuid' => $userInfo['uuid'],
            'name' => 'two_fa_verified',
            'context' => '2FA verified, user logged in',
            'ip_address' => CloudFlareRealIP::getRealIP(),
        ]);

        // Emit events
        global $eventManager;
        if (isset($eventManager) && $eventManager !== null) {
            $eventManager->emit(
                AuthEvent::onAuth2FAVerified(),
                [
                    'user' => $userInfo,
                ]
            );
            $eventManager->emit(
                AuthEvent::onAuthLoginSuccess(),
                [
                    'user' => $userInfo,
                ]
            );
        }

        return ApiResponse::success(User::stripSensitiveFields($userInfo), '2FA verified, user logged in', 200);
    }
}
