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
use App\Helpers\ApiResponse;
use OpenApi\Attributes as OA;
use App\Config\ConfigInterface;
use App\CloudFlare\CloudFlareRealIP;
use App\Mail\templates\ForgotPassword;
use App\Plugins\Events\Events\AuthEvent;
use App\Helpers\PasswordResetTokenHelper;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

#[OA\Schema(
    schema: 'ForgotPasswordRequest',
    type: 'object',
    required: ['email'],
    properties: [
        new OA\Property(property: 'email', type: 'string', format: 'email', minLength: 3, maxLength: 255, description: 'User email address'),
        new OA\Property(property: 'turnstile_token', type: 'string', description: 'CloudFlare Turnstile token (required if Turnstile is enabled)'),
    ]
)]
#[OA\Schema(
    schema: 'ForgotPasswordResponse',
    type: 'object',
    properties: [
        new OA\Property(property: 'message', type: 'string', description: 'Success message'),
    ]
)]
class ForgotPasswordController
{
    #[OA\Put(
        path: '/api/user/auth/forgot-password',
        summary: 'Request password reset',
        description: 'Send a password reset email to the user. Includes CloudFlare Turnstile validation if enabled.',
        tags: ['User - Authentication'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/ForgotPasswordRequest')
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'Generic success whether or not the email belongs to an account, including when User::updateUser() fails (anti-enumeration). Reset email is queued asynchronously when an account exists.',
                content: new OA\JsonContent(ref: '#/components/schemas/ForgotPasswordResponse')
            ),
            new OA\Response(response: 400, description: 'Bad request - Missing required fields, invalid email format, Turnstile validation failed, or Turnstile keys not set'),
        ]
    )]
    public function put(Request $request): Response
    {
        $timingStart = hrtime(true);
        $app = App::getInstance(true);
        $config = $app->getConfig();
        $data = json_decode($request->getContent(), true);
        global $eventManager;
        if ($config->getSetting(ConfigInterface::TURNSTILE_ENABLED, 'false') == 'true') {
            if (!isset($data['turnstile_token']) || !is_scalar($data['turnstile_token']) || trim((string) $data['turnstile_token']) === '') {
                return ApiResponse::error('Captcha token is required', 'CAPTCHA_TOKEN_REQUIRED');
            }
            if (!\App\Helpers\CaptchaHelper::validate($data['turnstile_token'], CloudFlareRealIP::getRealIP())) {
                return ApiResponse::error('Captcha validation failed', 'CAPTCHA_VALIDATION_FAILED');
            }
        }

        // Validate required fields
        $requiredFields = ['email'];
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
        foreach (['email'] as $field) {
            if (!is_string($data[$field])) {
                return ApiResponse::error(ucfirst(str_replace('_', ' ', $field)) . ' must be a string', 'INVALID_DATA_TYPE');
            }
            $data[$field] = trim($data[$field]);
        }

        // Validate data length
        $lengthRules = [
            'email' => [3, 255],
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

        // Generic response message used regardless of whether the account exists.
        // Returning a distinct error for unknown emails allows trivial account
        // enumeration (see security audit), so we always respond the same way
        // and only perform the reset side-effects when the account is real.
        // Bounded floor keeps unknown-email timing closer to the existing-account
        // path (DB update + async mail queue) without waiting on SMTP delivery.
        $genericSuccess = function () use ($timingStart): Response {
            self::padResponseTiming($timingStart);

            return ApiResponse::success(null, 'If an account with that email exists, we have sent a password reset link', 200);
        };

        // Login user
        $userInfo = User::getUserByEmail($data['email']);
        if ($userInfo == null) {
            // Emit forgot password failed event
            global $eventManager;
            if (isset($eventManager) && $eventManager !== null) {
                $eventManager->emit(
                    AuthEvent::onAuthForgotPasswordFailed(),
                    [
                        'email' => $data['email'],
                        'reason' => 'EMAIL_DOES_NOT_EXIST',
                        'ip_address' => CloudFlareRealIP::getRealIP(),
                    ]
                );
            }

            // Cheap work approximating token generation + queued mail path cost
            // so unknown emails are not trivially faster than existing accounts.
            bin2hex(random_bytes(32));
            hash('sha256', $data['email'] . microtime(true));

            // Do not reveal whether the email exists: respond identically to the
            // success path instead of returning EMAIL_DOES_NOT_EXIST.
            return $genericSuccess();
        }
        $resetToken = PasswordResetTokenHelper::issueToken();

        // FP-18: the reset token lives in the same column that the login evaluates
        // as "email verified" flag. It is stored with the "fpreset:" prefix so it is
        // never taken for an email verification token, and so a completed reset can
        // keep an unverified address unverified.
        $storedMailVerify = PasswordResetTokenHelper::mailVerifyForNewRequest($userInfo['mail_verify'] ?? null, $resetToken);

        if (User::updateUser($userInfo['uuid'], ['mail_verify' => $storedMailVerify])) {
            // Queue reset email asynchronously (MailQueue) - do not wait for SMTP.
            $appUrl = $config->getSetting(ConfigInterface::APP_URL, 'https://featherpanel.mythical.systems');
            if (!preg_match('#^https?://#i', $appUrl)) {
                $appUrl = 'https://' . ltrim($appUrl, '/');
            }
            $resetUrl = rtrim($appUrl, '/') . '/auth/reset-password?token=' . $resetToken;

            ForgotPassword::send([
                'email' => $userInfo['email'],
                'subject' => 'Reset Password Request',
                'app_name' => $config->getSetting(ConfigInterface::APP_NAME, 'WorkBestGames'),
                'app_url' => $config->getSetting(ConfigInterface::APP_URL, 'https://featherpanel.mythical.systems'),
                'first_name' => $userInfo['first_name'],
                'last_name' => $userInfo['last_name'],
                'username' => $userInfo['username'],
                'app_support_url' => $config->getSetting(ConfigInterface::APP_SUPPORT_URL, 'https://discord.mythical.systems'),
                'uuid' => $userInfo['uuid'],
                'enabled' => $config->getSetting(ConfigInterface::SMTP_ENABLED, 'false'),
                'reset_url' => $resetUrl,
            ]);

            // Emit event
            if (isset($eventManager) && $eventManager !== null) {
                $eventManager->emit(
                    AuthEvent::onAuthForgotPassword(),
                    [
                        'user' => $userInfo,
                        'reset_url' => $resetUrl,
                        'ip_address' => CloudFlareRealIP::getRealIP(),
                        'reset_token' => $resetToken,
                    ]
                );
            }
            Activity::createActivity([
                'user_uuid' => $userInfo['uuid'],
                'name' => 'forgot_password',
                'context' => 'User requested password reset',
                'ip_address' => CloudFlareRealIP::getRealIP(),
            ]);

            return $genericSuccess();
        }

        // Even on internal failure, do not leak account existence via a different
        // response than the generic one.
        return $genericSuccess();
    }

    /**
     * Pad response time to a small floor so unknown-email and existing-account
     * paths are closer in wall-clock time (anti-enumeration). Does not wait for SMTP.
     */
    private static function padResponseTiming(int $startedHrtime): void
    {
        $minNs = 40_000_000; // 40ms floor
        $elapsed = hrtime(true) - $startedHrtime;
        if ($elapsed < $minNs) {
            usleep((int) (($minNs - $elapsed) / 1000));
        }
    }
}
