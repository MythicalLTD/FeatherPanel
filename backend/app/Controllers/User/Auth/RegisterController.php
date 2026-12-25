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
use App\Helpers\UUIDUtils;
use App\Chat\UserPreference;
use App\Helpers\ApiResponse;
use OpenApi\Attributes as OA;
use App\Config\ConfigInterface;
use App\Mail\templates\Welcome;
use App\Helpers\PanelIpBlockGuard;
use App\Helpers\UserDeviceTracker;
use App\Mail\templates\VerifyEmail;
use App\CloudFlare\CloudFlareRealIP;
use App\Helpers\SessionCookieHelper;
use App\Helpers\EmailDomainValidator;
use App\Plugins\Events\Events\AuthEvent;
use App\Services\Webhooks\WebhookPayloads;
use App\Helpers\AbuseIPDBRegistrationGuard;
use App\Helpers\UserDeviceRegistrationGuard;
use App\Services\Webhooks\WebhookDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

#[OA\Schema(
    schema: 'RegisterRequest',
    type: 'object',
    required: ['username', 'email', 'password', 'first_name', 'last_name'],
    properties: [
        new OA\Property(property: 'username', type: 'string', minLength: 3, maxLength: 64, description: 'Username (alphanumeric and underscores only)'),
        new OA\Property(property: 'email', type: 'string', format: 'email', minLength: 3, maxLength: 255, description: 'User email address'),
        new OA\Property(property: 'password', type: 'string', minLength: 8, maxLength: 255, description: 'User password'),
        new OA\Property(property: 'first_name', type: 'string', minLength: 3, maxLength: 64, description: 'User first name'),
        new OA\Property(property: 'last_name', type: 'string', minLength: 3, maxLength: 64, description: 'User last name'),
        new OA\Property(property: 'turnstile_token', type: 'string', description: 'CloudFlare Turnstile token (required if Turnstile is enabled)'),
    ]
)]
#[OA\Schema(
    schema: 'RegisterResponse',
    type: 'object',
    properties: [
        new OA\Property(property: 'user', type: 'object', description: 'User information'),
        new OA\Property(property: 'preferences', type: 'object', description: 'User preferences'),
        new OA\Property(property: 'message', type: 'string', description: 'Success message'),
    ]
)]
class RegisterController
{
    #[OA\Put(
        path: '/api/user/auth/register',
        summary: 'Register new user',
        description: 'Create a new user account with email verification and welcome email. User is automatically logged in after successful registration. Includes CloudFlare Turnstile validation if enabled.',
        tags: ['User - Authentication'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/RegisterRequest')
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'User registered successfully and automatically logged in',
                content: new OA\JsonContent(ref: '#/components/schemas/RegisterResponse')
            ),
            new OA\Response(response: 400, description: 'Bad request - Missing required fields, invalid data format, Turnstile validation failed, or Turnstile keys not set'),
            new OA\Response(response: 409, description: 'Conflict - Username or email already exists'),
            new OA\Response(response: 403, description: 'Forbidden - Registration is not enabled'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to create user'),
        ]
    )]
    public function put(Request $request): Response
    {
        $app = App::getInstance(true);
        $config = $app->getConfig();
        $data = json_decode($request->getContent(), true);

        if ($config->getSetting(ConfigInterface::TURNSTILE_ENABLED, 'false') == 'true') {
            if (!isset($data['turnstile_token']) || !is_scalar($data['turnstile_token']) || trim((string) $data['turnstile_token']) === '') {
                return ApiResponse::error('Captcha token is required', 'CAPTCHA_TOKEN_REQUIRED');
            }
            if (!\App\Helpers\CaptchaHelper::validate($data['turnstile_token'], CloudFlareRealIP::getRealIP())) {
                return ApiResponse::error('Captcha validation failed', 'CAPTCHA_VALIDATION_FAILED');
            }
        }

        if ($config->getSetting(ConfigInterface::REGISTRATION_ENABLED, 'true') == 'false') {
            return ApiResponse::error('Registration is not enabled', 'REGISTRATION_NOT_ENABLED');
        }

        $requiresEmailVerification = $config->getSetting(ConfigInterface::REGISTRATION_REQUIRE_EMAIL_VERIFICATION, 'false') === 'true';
        if ($requiresEmailVerification && $config->getSetting(ConfigInterface::SMTP_ENABLED, 'false') !== 'true') {
            return ApiResponse::error('Email verification is enabled, but SMTP is not configured.', 'EMAIL_VERIFICATION_SMTP_REQUIRED', 400);
        }

        // Validate required fields
        $requiredFields = ['username', 'email', 'password', 'first_name', 'last_name'];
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
        foreach (['username', 'email', 'first_name', 'last_name', 'password'] as $field) {
            if (!is_string($data[$field])) {
                return ApiResponse::error(ucfirst(str_replace('_', ' ', $field)) . ' must be a string', 'INVALID_DATA_TYPE');
            }
            $data[$field] = trim($data[$field]);
        }

        // Validate data length
        $lengthRules = [
            'username' => [3, 64],
            'email' => [3, 255],
            'first_name' => [3, 64],
            'last_name' => [3, 64],
            'password' => [8, 255],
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

        // Validate email format
        if (!filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
            return ApiResponse::error('Invalid email address', 'INVALID_EMAIL_ADDRESS');
        }

        $domainRejection = EmailDomainValidator::getRejection($config, $data['email']);
        if ($domainRejection !== null) {
            global $eventManager;
            if (isset($eventManager) && $eventManager !== null) {
                $eventManager->emit(
                    AuthEvent::onAuthRegistrationFailed(),
                    [
                        'email' => $data['email'],
                        'username' => $data['username'],
                        'reason' => $domainRejection['code'],
                        'ip_address' => CloudFlareRealIP::getRealIP(),
                    ]
                );
            }

            return ApiResponse::error($domainRejection['message'], $domainRejection['code'], 400);
        }

        // Validate username format (optional: only allow alphanumeric and underscores)
        if (!preg_match('/^[a-zA-Z0-9_]+$/', $data['username'])) {
            return ApiResponse::error('Username can only contain letters, numbers, and underscores', 'INVALID_USERNAME_FORMAT');
        }

        // Validate uniqueness
        if (User::getUserByUsername($data['username']) !== null) {
            // Emit registration failed event
            global $eventManager;
            if (isset($eventManager) && $eventManager !== null) {
                $eventManager->emit(
                    AuthEvent::onAuthRegistrationFailed(),
                    [
                        'email' => $data['email'],
                        'username' => $data['username'],
                        'reason' => 'USERNAME_ALREADY_EXISTS',
                        'ip_address' => CloudFlareRealIP::getRealIP(),
                    ]
                );
            }

            return ApiResponse::error('Username already exists', 'USERNAME_ALREADY_EXISTS');
        }
        if (User::getUserByEmail($data['email']) !== null) {
            // Emit registration failed event
            global $eventManager;
            if (isset($eventManager) && $eventManager !== null) {
                $eventManager->emit(
                    AuthEvent::onAuthRegistrationFailed(),
                    [
                        'email' => $data['email'],
                        'username' => $data['username'],
                        'reason' => 'EMAIL_ALREADY_EXISTS',
                        'ip_address' => CloudFlareRealIP::getRealIP(),
                    ]
                );
            }

            return ApiResponse::error('Email already exists', 'EMAIL_ALREADY_EXISTS');
        }

        $deviceLimitResponse = UserDeviceRegistrationGuard::assertRegistrationAllowed($request, $config);
        if ($deviceLimitResponse !== null) {
            global $eventManager;
            if (isset($eventManager) && $eventManager !== null) {
                $eventManager->emit(
                    AuthEvent::onAuthRegistrationFailed(),
                    [
                        'email' => $data['email'],
                        'username' => $data['username'],
                        'reason' => 'DEVICE_ACCOUNT_LIMIT',
                        'ip_address' => CloudFlareRealIP::getRealIP(),
                    ]
                );
            }

            return $deviceLimitResponse;
        }

        $clientIp = CloudFlareRealIP::getRealIP();
        $ipBanResponse = PanelIpBlockGuard::assertRegistrationAllowed($clientIp);
        if ($ipBanResponse !== null) {
            global $eventManager;
            if (isset($eventManager) && $eventManager !== null) {
                $eventManager->emit(
                    AuthEvent::onAuthRegistrationFailed(),
                    [
                        'email' => $data['email'],
                        'username' => $data['username'],
                        'reason' => PanelIpBlockGuard::ERROR_CODE,
                        'ip_address' => $clientIp,
                    ]
                );
            }

            return $ipBanResponse;
        }

        if (VpnGuard::blocksRegistration($clientIp)) {
            global $eventManager;
            if (isset($eventManager)) {
                $eventManager->emit(
                    AuthEvent::onAuthRegistrationFailed(),
                    [
                        'email' => $data['email'],
                        'username' => $data['username'],
                        'reason' => VpnGuard::ERROR_CODE,
                        'ip_address' => $clientIp,
                    ]
                );
            }

            return VpnGuard::response();
        }

        $abuseDecision = AbuseIPDBRegistrationGuard::evaluate($clientIp);
        if (AbuseIPDBRegistrationGuard::shouldBlock($abuseDecision)) {
            global $eventManager;
            if (isset($eventManager) && $eventManager !== null) {
                $eventManager->emit(
                    AuthEvent::onAuthRegistrationFailed(),
                    [
                        'email' => $data['email'],
                        'username' => $data['username'],
                        'reason' => $abuseDecision['code'] ?? 'IP_REPUTATION_BLOCKED',
                        'ip_address' => $clientIp,
                        'abuse_confidence_score' => $abuseDecision['score'] ?? null,
                    ]
                );
            }

            return ApiResponse::error(
                $abuseDecision['message'] ?? 'Registration blocked due to IP reputation',
                $abuseDecision['code'] ?? 'IP_REPUTATION_BLOCKED',
                403
            );
        }

        $policyError = \App\Services\Security\SecurityPolicy::validatePassword((string) $data['password']);
        if ($policyError !== null) {
            return ApiResponse::error($policyError, 'PASSWORD_POLICY_VIOLATION', 422);
        }
        $tempPassword = $data['password'];
        $emailVerificationToken = $requiresEmailVerification ? bin2hex(random_bytes(32)) : null;
        // Create user
        $userInfo = [
            'username' => $data['username'],
            'email' => $data['email'],
            'password' => \App\Helpers\PasswordHasher::hash($data['password']),
            'first_name' => $data['first_name'],
            'last_name' => $data['last_name'],
            'uuid' => UUIDUtils::generateV4(),
            'remember_token' => User::generateAccountToken(),
            'first_ip' => $clientIp,
            'last_ip' => $clientIp,
            'mail_verify' => $emailVerificationToken,
        ];
        $user = User::createUser($userInfo);
        // If user creation fails, return an error
        if ($user == false) {
            // Emit registration failed event
            global $eventManager;
            if (isset($eventManager) && $eventManager !== null) {
                $eventManager->emit(
                    AuthEvent::onAuthRegistrationFailed(),
                    [
                        'email' => $data['email'],
                        'username' => $data['username'],
                        'reason' => 'FAILED_TO_CREATE_USER',
                        'ip_address' => CloudFlareRealIP::getRealIP(),
                    ]
                );
            }

            return ApiResponse::error('Failed to create user', 'FAILED_TO_CREATE_USER');
        }

        if ($user == 1) {
            User::updateUser($userInfo['uuid'], [
                'role_id' => \App\Helpers\RoleSafeguards::rootRoleId() ?? 4,
            ]);
        }

        AbuseIPDBRegistrationGuard::applyAutoBanIfNeeded($userInfo['uuid'], $abuseDecision);

        // Fetch the complete user data from database (includes all fields with defaults)
        $createdUser = User::getUserByUuid($userInfo['uuid']);
        if (!$createdUser) {
            return ApiResponse::error('Failed to retrieve created user', 'USER_RETRIEVAL_FAILED', 500);
        }
        WebhookDispatcher::dispatch('user.created', static fn (): array => [
            'user' => WebhookPayloads::user($createdUser),
            'source' => 'register',
            'actor' => null,
        ]);

        $wasAutoBanned = ($createdUser['banned'] ?? 'false') === 'true';

        Welcome::send([
            'email' => $data['email'],
            'subject' => 'Welcome to ' . $config->getSetting(ConfigInterface::APP_NAME, 'FeatherPanel'),
            'app_name' => $config->getSetting(ConfigInterface::APP_NAME, 'FeatherPanel'),
            'app_url' => $config->getSetting(ConfigInterface::APP_URL, 'https://featherpanel.mythical.systems'),
            'first_name' => $data['first_name'],
            'last_name' => $data['last_name'],
            'username' => $data['username'],
            'password' => $tempPassword,
            'app_support_url' => $config->getSetting(ConfigInterface::APP_SUPPORT_URL, 'https://discord.mythical.systems'),
            'uuid' => $userInfo['uuid'],
            'enabled' => $config->getSetting(ConfigInterface::SMTP_ENABLED, 'false'),
        ]);

        if ($requiresEmailVerification) {
            $verifyUrl = rtrim($config->getSetting(ConfigInterface::APP_URL, 'https://featherpanel.mythical.systems'), '/') . '/auth/verify-email?token=' . urlencode((string) $emailVerificationToken);
            VerifyEmail::send([
                'subject' => 'Verify your email for ' . $config->getSetting(ConfigInterface::APP_NAME, 'FeatherPanel'),
                'app_name' => $config->getSetting(ConfigInterface::APP_NAME, 'FeatherPanel'),
                'app_url' => $config->getSetting(ConfigInterface::APP_URL, 'https://featherpanel.mythical.systems'),
                'first_name' => $data['first_name'],
                'last_name' => $data['last_name'],
                'email' => $data['email'],
                'username' => $data['username'],
                'app_support_url' => $config->getSetting(ConfigInterface::APP_SUPPORT_URL, 'https://discord.mythical.systems'),
                'verify_url' => $verifyUrl,
                'uuid' => $userInfo['uuid'],
                'enabled' => $config->getSetting(ConfigInterface::SMTP_ENABLED, 'false'),
            ]);
        }

        Activity::createActivity([
            'user_uuid' => $createdUser['uuid'],
            'name' => 'register',
            'context' => 'User registered',
            'ip_address' => CloudFlareRealIP::getRealIP(),
        ]);

        UserDeviceTracker::trackFromRequest($request, $createdUser);

        if (!$requiresEmailVerification && !$wasAutoBanned) {
            // Automatically log in the user after registration
            // Set session/cookie
            if (isset($createdUser['remember_token'])) {
                $token = $createdUser['remember_token'];
                SessionCookieHelper::startSession($createdUser, $token, time() + 60 * 60 * 24 * 30);
                User::updateUser($createdUser['uuid'], ['last_ip' => CloudFlareRealIP::getRealIP()]);

                // Create login activity (user is automatically logged in)
                Activity::createActivity([
                    'user_uuid' => $createdUser['uuid'],
                    'name' => 'login',
                    'context' => 'User logged in automatically after registration',
                    'ip_address' => CloudFlareRealIP::getRealIP(),
                ]);
            }
        }

        // Emit events
        global $eventManager;
        if (isset($eventManager) && $eventManager !== null) {
            $eventManager->emit(
                AuthEvent::onAuthRegisterSuccess(),
                [
                    'user' => $createdUser,
                ]
            );
            if (!$requiresEmailVerification && !$wasAutoBanned) {
                // Also emit login success event since user is automatically logged in
                $eventManager->emit(
                    AuthEvent::onAuthLoginSuccess(),
                    [
                        'user' => $createdUser,
                    ]
                );
            }
        }

        // Load user preferences
        $preferences = UserPreference::getPreferences($createdUser['uuid']);

        if ($wasAutoBanned) {
            return ApiResponse::error(
                'Your account was created but suspended due to IP reputation. Contact support if you believe this is a mistake.',
                'IP_REPUTATION_AUTO_BANNED',
                403
            );
        }

        if ($requiresEmailVerification) {
            return ApiResponse::success([
                'requires_email_verification' => true,
            ], 'Registration successful. Please check your email and verify your account before logging in.', 200);
        }

        // Return user info and preferences (same format as login)
        return ApiResponse::success([
            'user' => User::stripSensitiveFields($createdUser),
            'preferences' => $preferences,
            'requires_email_verification' => false,
        ], 'User registered successfully and logged in', 200);
    }
}
