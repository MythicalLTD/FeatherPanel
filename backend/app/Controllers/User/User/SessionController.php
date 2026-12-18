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

namespace App\Controllers\User\User;

use App\App;
use App\Chat\Role;
use App\Chat\User;
use App\Chat\Ticket;
use App\Permissions;
use App\Chat\Activity;
use App\Chat\MailList;
use App\Chat\ApiClient;
use App\Chat\MailQueue;
use App\Chat\TicketStatus;
use App\Chat\TicketMessage;
use App\Helpers\TimeHelper;
use App\Chat\TicketCategory;
use App\Chat\TicketPriority;
use App\Chat\UserDataExport;
use App\Chat\UserPreference;
use App\Helpers\ApiResponse;
use OpenApi\Attributes as OA;
use App\Helpers\CaptchaHelper;
use App\Config\ConfigInterface;
use App\Helpers\PermissionHelper;
use App\Helpers\UploadedFileType;
use App\Middleware\AuthMiddleware;
use App\CloudFlare\CloudFlareRealIP;
use App\Helpers\EmailDomainValidator;
use App\Plugins\Events\Events\AuthEvent;
use App\Plugins\Events\Events\UserEvent;
use App\Plugins\Events\Events\TicketEvent;
use App\Helpers\Validation\RequestValidator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use App\Services\Notifications\ExternalNotifier;
use App\Services\Servers\UserServerAccessRevoker;

#[OA\Schema(
    schema: 'SessionUpdateRequest',
    type: 'object',
    properties: [
        new OA\Property(property: 'username', type: 'string', minLength: 3, maxLength: 32, description: 'Username (alphanumeric and underscores only)'),
        new OA\Property(property: 'email', type: 'string', format: 'email', minLength: 3, maxLength: 255, description: 'User email address'),
        new OA\Property(property: 'first_name', type: 'string', minLength: 1, maxLength: 64, description: 'User first name'),
        new OA\Property(property: 'last_name', type: 'string', minLength: 1, maxLength: 64, description: 'User last name'),
        new OA\Property(property: 'password', type: 'string', minLength: 8, maxLength: 255, description: 'User password'),
        new OA\Property(property: 'avatar', type: 'string', format: 'uri', description: 'Avatar URL (must start with https://)'),
        new OA\Property(property: 'ticket_signature', type: 'string', maxLength: 5000, description: 'Ticket signature (supports Markdown)'),        new OA\Property(property: 'two_fa_enabled', type: 'boolean', description: 'Two-factor authentication enabled status'),
        new OA\Property(property: 'turnstile_token', type: 'string', description: 'CloudFlare Turnstile token (required if Turnstile is enabled)'),
    ]
)]
#[OA\Schema(
    schema: 'SessionUpdateResponse',
    type: 'object',
    properties: [
        new OA\Property(property: 'message', type: 'string', description: 'Success message'),
    ]
)]
#[OA\Schema(
    schema: 'SessionResponse',
    type: 'object',
    properties: [
        new OA\Property(property: 'user_info', type: 'object', description: 'User information'),
        new OA\Property(property: 'permissions', type: 'array', items: new OA\Items(type: 'string'), description: 'User permissions'),
        new OA\Property(property: 'preferences', ref: '#/components/schemas/UserPreferences', description: 'User preferences'),
    ]
)]
#[OA\Schema(
    schema: 'UserPreferences',
    type: 'object',
    description: 'User preferences stored as localStorage key-value pairs',
    properties: [
        new OA\Property(property: 'timezone', type: 'string', nullable: true, description: 'IANA timezone identifier used for date rendering; null means browser default'),
        new OA\Property(property: 'favorite_server_uuids', type: 'array', items: new OA\Items(type: 'string', format: 'uuid'), description: 'Pinned server UUIDs (max 50)'),
        new OA\Property(property: 'hide_server_ips', type: 'boolean', description: 'Mask server IP addresses in the panel UI for this account only'),
    ],
    additionalProperties: true
)]
#[OA\Schema(
    schema: 'PreferencesResponse',
    type: 'object',
    properties: [
        new OA\Property(property: 'preferences', ref: '#/components/schemas/UserPreferences', description: 'User preferences object'),
    ]
)]
#[OA\Schema(
    schema: 'SignApiKeyRequest',
    type: 'object',
    properties: [
        new OA\Property(property: 'api_key', type: 'string', description: 'API key to sign'),
    ]
)]
#[OA\Schema(
    schema: 'SignApiKeyResponse',
    type: 'object',
    properties: [
        new OA\Property(property: 'signature', type: 'string', description: 'Signature'),
        new OA\Property(property: 'api_key', type: 'string', description: 'API key'),
    ]
)]
class SessionController
{
    /** Most preference keys one PATCH /api/user/preferences may set. */
    private const MAX_PREFERENCE_KEYS_PER_UPDATE = 50;

    #[OA\Patch(
        path: '/api/user/session',
        summary: 'Update user session',
        description: 'Update user profile information including username, email, password, avatar, and 2FA settings. Includes CloudFlare Turnstile validation if enabled.',
        tags: ['User - Session'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/SessionUpdateRequest')
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'Session updated successfully',
                content: new OA\JsonContent(ref: '#/components/schemas/SessionUpdateResponse')
            ),
            new OA\Response(response: 400, description: 'Bad request - Invalid authentication token, request data, field validation, Turnstile validation failed, or Turnstile keys not set'),
            new OA\Response(response: 409, description: 'Conflict - Username or email already exists'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to update session'),
        ]
    )]
    public function put(Request $request): Response
    {
        $app = App::getInstance(true);
        $config = $app->getConfig();
        $data = json_decode($request->getContent(), true);

        // The password, e-mail and 2FA are what the confirmation step checks, so
        // changing them needs a confirmed session (a stolen session cannot swap them).
        // Checked before the captcha so the retried request can still use its token.
        $current = AuthMiddleware::getCurrentUser($request);
        if (is_array($data) && $current !== null) {
            $securityChange = (isset($data['password']) && is_scalar($data['password']) && (string) $data['password'] !== '')
                || (isset($data['email']) && is_scalar($data['email']) && (string) $data['email'] !== (string) ($current['email'] ?? ''))
                || (($data['two_fa_enabled'] ?? null) === false && ($current['two_fa_enabled'] ?? 'false') === 'true');
            if ($securityChange) {
                $reauth = \App\Helpers\StepUpAuth::require($request, \App\Helpers\StepUpAuth::ACTION_ACCOUNT_SECURITY);
                if ($reauth !== null) {
                    return $reauth;
                }
            }
        }

        if ($config->getSetting(ConfigInterface::TURNSTILE_ENABLED, 'false') == 'true') {
            if (!isset($data['turnstile_token']) || !is_scalar($data['turnstile_token']) || trim((string) $data['turnstile_token']) === '') {
                return ApiResponse::error('Captcha token is required', 'CAPTCHA_TOKEN_REQUIRED');
            }
            if (!CaptchaHelper::validate($data['turnstile_token'], CloudFlareRealIP::getRealIP())) {
                return ApiResponse::error('Captcha validation failed', 'CAPTCHA_VALIDATION_FAILED');
            }
            // Remove turnstile_token from data after validation (it's not a user field)
            unset($data['turnstile_token']);
        }

        $user = AuthMiddleware::getCurrentUser($request);
        if ($user == null) {
            return ApiResponse::error('You are not allowed to access this resource!', 'INVALID_ACCOUNT_TOKEN', 400, []);
        }

        // Data was already decoded above, no need to decode again
        if (!is_array($data) || $data === []) {
            return ApiResponse::error('Invalid request data', 'INVALID_REQUEST_DATA', 400, []);
        }

        $validData = [
            'username',
            'email',
            'first_name',
            'last_name',
            'password',
            'avatar',
            'ticket_signature',
            'two_fa_enabled',
        ];
        // Unknown fields are rejected (checked before validation, which drops them)
        foreach (array_keys($data) as $key) {
            if (!in_array($key, $validData, true)) {
                return ApiResponse::error('Invalid field: ' . $key, 'INVALID_FIELD', 400);
            }
        }

        // Types and lengths. The password is never trimmed (the validator skips it);
        // two_fa_enabled keeps its strict boolean check below.
        $data = RequestValidator::data($data, [
            'username' => 'sometimes|filled|string|min:3|max:32|single_line',
            'email' => 'sometimes|filled|string|min:3|max:255|single_line',
            'first_name' => 'sometimes|filled|string|max:64|single_line',
            'last_name' => 'sometimes|filled|string|max:64|single_line',
            'password' => 'sometimes|filled|string|min:8|max:255',
            'avatar' => 'sometimes|nullable|string|max:255|single_line',
            'ticket_signature' => 'sometimes|nullable|string|max_bytes:65535|no_control_chars',
            'two_fa_enabled' => 'sometimes',
        ]);
        if ($data instanceof Response) {
            return $data;
        }

        // Validate two_fa_enabled field
        if (isset($data['two_fa_enabled'])) {
            if (!is_bool($data['two_fa_enabled'])) {
                return ApiResponse::error('two_fa_enabled must be a boolean value', 'INVALID_2FA_VALUE');
            }
            // Enabling must go through PUT /api/user/auth/two-factor, which stores the secret after
            // verifying a code. Turning the flag on here without a secret locks the account out.
            if ($data['two_fa_enabled'] && ($user['two_fa_enabled'] ?? 'false') !== 'true') {
                return ApiResponse::error('Use the two-factor setup to enable 2FA', 'INVALID_2FA_VALUE', 400);
            }
            // Security center: a user the 2FA requirement applies to cannot switch it off.
            if (
                !$data['two_fa_enabled'] && ($user['two_fa_enabled'] ?? 'false') === 'true'
                && !$request->attributes->has('impersonator')
                && \App\Services\Security\SecurityPolicy::twoFactorApplies($user)
            ) {
                return ApiResponse::error('Your role requires two-factor authentication, so it cannot be turned off', 'TWO_FACTOR_REQUIRED_BY_POLICY', 403);
            }
            $data['two_fa_enabled'] = $data['two_fa_enabled'] ? 'true' : 'false';
        }

        // Check if avatar change is allowed
        if (isset($data['avatar'])) {
            if ($config->getSetting(ConfigInterface::USER_ALLOW_AVATAR_CHANGE, 'true') == 'false') {
                return ApiResponse::error('You are not allowed to change your avatar!', 'AVATAR_CHANGE_NOT_ALLOWED', 403, []);
            }

            // Validate avatar URL (only if it's a URL, not a file upload)
            if (!empty($data['avatar'])) {
                // Check if it's a URL (starts with http) or a local path (starts with /)
                if (!str_starts_with(strtolower($data['avatar']), 'http') && !str_starts_with($data['avatar'], '/')) {
                    return ApiResponse::error('Avatar must be a valid URL or local path', 'INVALID_AVATAR_PATH');
                }
            }
        }

        // Check if username change is allowed
        if (isset($data['username'])) {
            if ($config->getSetting(ConfigInterface::USER_ALLOW_USERNAME_CHANGE, 'true') == 'false') {
                return ApiResponse::error('You are not allowed to change your username!', 'USERNAME_CHANGE_NOT_ALLOWED', 403, []);
            }
        }

        // Check if email change is allowed
        if (isset($data['email'])) {
            if ($config->getSetting(ConfigInterface::USER_ALLOW_EMAIL_CHANGE, 'true') == 'false') {
                return ApiResponse::error('You are not allowed to change your email!', 'EMAIL_CHANGE_NOT_ALLOWED', 403, []);
            }
        }

        // Check if first name change is allowed
        if (isset($data['first_name'])) {
            if ($config->getSetting(ConfigInterface::USER_ALLOW_FIRST_NAME_CHANGE, 'true') == 'false') {
                return ApiResponse::error('You are not allowed to change your first name!', 'FIRST_NAME_CHANGE_NOT_ALLOWED', 403, []);
            }
        }

        // Check if last name change is allowed
        if (isset($data['last_name'])) {
            if ($config->getSetting(ConfigInterface::USER_ALLOW_LAST_NAME_CHANGE, 'true') == 'false') {
                return ApiResponse::error('You are not allowed to change your last name!', 'LAST_NAME_CHANGE_NOT_ALLOWED', 403, []);
            }
        }

        if ($data === []) {
            return ApiResponse::error('At least one valid field must be provided', 'NO_FIELDS_PROVIDED', 400);
        }
        // Same charset as registration; login only accepts usernames matching it.
        if (isset($data['username']) && $data['username'] !== $user['username'] && (!is_string($data['username']) || !preg_match('/^[a-zA-Z0-9_]+$/', $data['username']))) {
            return ApiResponse::error('Username can only contain letters, numbers, and underscores', 'INVALID_USERNAME_FORMAT');
        }
        // Validate email format
        if (isset($data['email'])) {
            if (!filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
                return ApiResponse::error('Invalid email address', 'INVALID_EMAIL_ADDRESS');
            }
            // Only check for duplicate email if it's different from the current user's email
            if ($data['email'] !== $user['email']) {
                $domainRejection = EmailDomainValidator::getRejection($config, $data['email']);
                if ($domainRejection !== null) {
                    return ApiResponse::error($domainRejection['message'], $domainRejection['code'], 400);
                }
                $existingUser = User::getUserByEmail($data['email']);
                // Lookups are case-insensitive, so a case-only change finds the current user itself.
                if ($existingUser && ($existingUser['uuid'] ?? null) !== $user['uuid']) {
                    return ApiResponse::error('Email already exists', 'EMAIL_ALREADY_EXISTS', 409);
                }
            }
        }

        if (isset($data['username'])) {
            // Only check for duplicate username if it's different from the current user's username
            if ($data['username'] !== $user['username']) {
                $existingUser = User::getUserByUsername($data['username']);
                if ($existingUser && ($existingUser['uuid'] ?? null) !== $user['uuid']) {
                    return ApiResponse::error('Username already exists', 'USERNAME_ALREADY_EXISTS', 409);
                }
            }
        }
        $passwordChanging = isset($data['password']);
        $emailChanging = isset($data['email']) && $data['email'] !== ($user['email'] ?? null);

        // Hash password if provided
        if ($passwordChanging) {
            $policyError = \App\Services\Security\SecurityPolicy::validatePassword((string) $data['password']);
            if ($policyError !== null) {
                return ApiResponse::error($policyError, 'PASSWORD_POLICY_VIOLATION', 422);
            }
            $data['password'] = \App\Helpers\PasswordHasher::hash($data['password']);
            $data['remember_token'] = User::generateAccountToken();
        }

        if ($app->isDemoMode()) {
            if ($user['id'] === 1) {
                return ApiResponse::error('Unmanaged actions are not permitted in demo mode', 'UNMANAGED_ACTIONS_NOT_PERMITTED', 400);
            }

            if ($user['id'] === 2) {
                return ApiResponse::error('Unmanaged actions are not permitted in demo mode', 'UNMANAGED_ACTIONS_NOT_PERMITTED', 400);
            }
        }

        $userQuery = User::updateUser($user['uuid'], $data);
        if (!$userQuery) {
            return ApiResponse::error('Failed to update user', 'FAILED_TO_UPDATE_USER', 500);
        }

        // A new password also ends the user's open console and SFTP sessions.
        if (isset($data['remember_token'])) {
            UserServerAccessRevoker::revokeEverywhere($user);
        }

        // Emit event
        global $eventManager;
        if (isset($eventManager) && $eventManager !== null) {
            $eventManager->emit(
                UserEvent::onUserUpdate(),
                ['user_uuid' => $user['uuid']]
            );
            if ($passwordChanging) {
                $eventManager->emit(
                    AuthEvent::onAuthPasswordChanged(),
                    [
                        'user_uuid' => $user['uuid'],
                        'user' => $user,
                        'ip_address' => CloudFlareRealIP::getRealIP(),
                    ]
                );
            }
            if ($emailChanging) {
                $eventManager->emit(
                    AuthEvent::onAuthEmailChanged(),
                    [
                        'user_uuid' => $user['uuid'],
                        'old_email' => $user['email'] ?? null,
                        'new_email' => $data['email'],
                        'ip_address' => CloudFlareRealIP::getRealIP(),
                    ]
                );
            }
        }

        return ApiResponse::success($data, 'Session created', 200);
    }

    #[OA\Get(
        path: '/api/user/session',
        summary: 'Get user session',
        description: 'Retrieve current user session information including user details, permissions, activities, and mail data.',
        tags: ['User - Session'],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Session information retrieved successfully',
                content: new OA\JsonContent(ref: '#/components/schemas/SessionResponse')
            ),
            new OA\Response(response: 400, description: 'Bad request - Invalid authentication token'),
            new OA\Response(response: 401, description: 'Unauthorized - User not authenticated'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to retrieve session'),
        ]
    )]
    public function get(Request $request): Response
    {
        $app = App::getInstance(true);
        $user = AuthMiddleware::getCurrentUser($request);
        if ($user == null) {
            return ApiResponse::error('You are not allowed to access this resource!', 'INVALID_ACCOUNT_TOKEN', 400, []);
        }
        // Same (request-memoised) lookup the permission checks below use.
        $permissions = PermissionHelper::effectiveNodesForUser($user);

        // Load role information for the current user
        $roleId = $user['role_id'] ?? null;
        $role = null;
        if ($roleId && is_numeric($roleId)) {
            $role = Role::getById((int) $roleId);
        }
        $user['role'] = [
            'name' => $role ? ($role['name'] ?? $roleId) : $roleId,
            'display_name' => $role ? ($role['display_name'] ?? 'User') : 'User',
            'custom_badge' => $role ? ($role['custom_badge'] ?? null) : null,
            'badge_icon' => $role ? ($role['badge_icon'] ?? null) : null,
            'color' => $role ? ($role['color'] ?? '#666666') : '#666666',
        ];

        // Security center: the frontend sends users whose role needs 2FA to the setup page.
        $impersonator = $request->attributes->get('impersonator');
        $user['two_fa_required'] = !is_array($impersonator) && \App\Services\Security\SecurityPolicy::requiresTwoFactor($user);
        $graceUntil = is_array($impersonator) ? null : \App\Services\Security\SecurityPolicy::twoFactorGraceRemaining($user);
        $user['two_fa_grace_until'] = $graceUntil !== null ? gmdate('Y-m-d H:i:s', $graceUntil) : null;

        $user = User::stripSensitiveFields($user);
        $user['impersonated_by'] = is_array($impersonator) ? ['uuid' => $impersonator['uuid'], 'username' => $impersonator['username']] : null;

        if ($app->isDemoMode()) {
            $user['first_ip'] = $app->getIPIntoFBIFormat();
            $user['last_ip'] = $app->getIPIntoFBIFormat();
        }

        $sessionData = [
            'user_info' => $user,
            'permissions' => $permissions,
            'preferences' => [],
            'impersonator' => is_array($impersonator) ? ['uuid' => $impersonator['uuid'], 'username' => $impersonator['username']] : null,
        ];

        if (
            PermissionHelper::hasPermission($user['uuid'], Permissions::ADMIN_TICKETS_VIEW)
            && $app->getConfig()->getSetting(ConfigInterface::TICKET_SYSTEM_ENABLED, 'false') === 'true'
        ) {
            $openCount = Ticket::getGlobalOpenTicketsCount();
            $sessionData['admin_ticket_stats'] = [
                'open_count' => $openCount,
                'has_open_tickets' => $openCount > 0,
            ];
        }

        return ApiResponse::success($sessionData, 'Session retrieved', 200);
    }

    #[OA\Post(
        path: '/api/user/data-request',
        summary: 'Request account data export',
        description: 'Create a support ticket requesting a personal data export for the authenticated user.',
        tags: ['User - Session'],
        responses: [
            new OA\Response(response: 201, description: 'Data request ticket created successfully'),
            new OA\Response(response: 400, description: 'Bad request - Missing ticket configuration'),
            new OA\Response(response: 401, description: 'Unauthorized - User not authenticated'),
            new OA\Response(response: 403, description: 'Forbidden - Ticket system disabled or open ticket limit reached'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to create request'),
        ]
    )]
    public function requestDataExport(Request $request): Response
    {
        $app = App::getInstance(true);
        $config = $app->getConfig();
        $data = json_decode($request->getContent(), true);
        if (!is_array($data)) {
            $data = [];
        }

        if ($config->getSetting(ConfigInterface::TICKET_SYSTEM_ENABLED, 'true') !== 'true') {
            return ApiResponse::error('Ticket system is disabled', 'TICKET_SYSTEM_DISABLED', 403);
        }

        if ($config->getSetting(ConfigInterface::TURNSTILE_ENABLED, 'false') === 'true') {
            if (!isset($data['turnstile_token']) || trim((string) $data['turnstile_token']) === '') {
                return ApiResponse::error('Captcha token is required', 'CAPTCHA_TOKEN_REQUIRED', 400);
            }
            if (!CaptchaHelper::validate((string) $data['turnstile_token'], CloudFlareRealIP::getRealIP())) {
                return ApiResponse::error('Captcha validation failed', 'CAPTCHA_VALIDATION_FAILED', 400);
            }
        }

        $user = AuthMiddleware::getCurrentUser($request);
        if ($user == null) {
            return ApiResponse::error('You are not allowed to access this resource!', 'INVALID_ACCOUNT_TOKEN', 400, []);
        }

        if (UserDataExport::hasRecentRequestForUser((string) $user['uuid'], 24)) {
            return ApiResponse::error(
                'You can request your personal data once every 24 hours. Please try again later.',
                'DATA_EXPORT_RATE_LIMITED',
                429
            );
        }

        $maxOpenTickets = (int) $config->getSetting(ConfigInterface::TICKET_SYSTEM_MAX_OPEN_TICKETS, '10');
        if ($maxOpenTickets > 0 && Ticket::getOpenTicketsCount($user['uuid']) >= $maxOpenTickets) {
            return ApiResponse::error(
                "You have reached the maximum number of open tickets ({$maxOpenTickets}). Please close or wait for resolution of existing tickets before creating a new one.",
                'MAX_OPEN_TICKETS_REACHED',
                403
            );
        }

        $categories = TicketCategory::getAll('privacy', 1, 0);
        if (empty($categories)) {
            $categories = TicketCategory::getAll('data', 1, 0);
        }
        if (empty($categories)) {
            $categories = TicketCategory::getAll(null, 1, 0);
        }
        if (empty($categories)) {
            return ApiResponse::error('No ticket categories configured', 'NO_CATEGORIES', 500);
        }

        $priorities = TicketPriority::getAll('normal', 1, 0);
        if (empty($priorities)) {
            $priorities = TicketPriority::getAll('medium', 1, 0);
        }
        if (empty($priorities)) {
            $priorities = TicketPriority::getAll('low', 1, 0);
        }
        if (empty($priorities)) {
            $priorities = TicketPriority::getAll(null, 1, 0);
        }
        if (empty($priorities)) {
            return ApiResponse::error('No ticket priorities configured', 'NO_PRIORITIES', 500);
        }

        $defaultStatus = TicketStatus::getDefault();
        if (!$defaultStatus) {
            return ApiResponse::error('No ticket statuses configured', 'NO_STATUSES', 500);
        }

        $title = 'Personal data request';
        $description = implode("\n", [
            'I am requesting a copy of my personal data under UK GDPR.',
            '',
            'Account details:',
            '- User UUID: ' . $user['uuid'],
            '- Username: ' . $user['username'],
            '- Email: ' . $user['email'],
            '',
            'Please provide the data export or advise on any identity verification and fulfilment timeline.',
        ]);

        $ticketData = [
            'uuid' => Ticket::generateUuid(),
            'user_uuid' => $user['uuid'],
            'server_id' => null,
            'category_id' => (int) $categories[0]['id'],
            'priority_id' => (int) $priorities[0]['id'],
            'status_id' => (int) $defaultStatus['id'],
            'title' => $title,
            'description' => $description,
        ];

        $ticketId = Ticket::create($ticketData);
        if (!$ticketId) {
            return ApiResponse::error('Failed to create data request', 'CREATE_FAILED', 500);
        }

        $messageId = TicketMessage::create([
            'ticket_id' => $ticketId,
            'user_uuid' => $user['uuid'],
            'message' => $description,
            'is_internal' => false,
        ]);

        if (!$messageId) {
            $app->getLogger()->warning('Failed to create initial message for data request ticket: ' . $ticketId);
        }

        $exportUuid = UserDataExport::generateUuid();
        $exportId = UserDataExport::create([
            'uuid' => $exportUuid,
            'user_uuid' => $user['uuid'],
            'ticket_id' => $ticketId,
        ]);

        if (!$exportId) {
            $app->getLogger()->error('Failed to queue data export for ticket: ' . $ticketId);

            return ApiResponse::error('Data request ticket was created, but the export could not be queued. Please contact support.', 'EXPORT_QUEUE_FAILED', 500);
        }

        $ticket = Ticket::getById($ticketId);

        Activity::createActivity([
            'user_uuid' => $user['uuid'],
            'name' => 'request_data_export',
            'context' => 'Requested personal data export',
            'ip_address' => CloudFlareRealIP::getRealIP(),
        ]);

        global $eventManager;
        if (isset($eventManager) && $eventManager !== null) {
            $eventManager->emit(
                TicketEvent::onTicketCreated(),
                [
                    'ticket' => $ticket,
                    'ticket_id' => $ticketId,
                    'user_uuid' => $user['uuid'],
                ]
            );
        }

        return ApiResponse::success([
            'ticket' => $ticket,
            'message_id' => $messageId,
            'export' => [
                'id' => $exportId,
                'uuid' => $exportUuid,
                'status' => 'pending',
            ],
        ], 'Data request created successfully', 201);
    }

    #[OA\Post(
        path: '/api/user/avatar',
        summary: 'Upload user avatar',
        description: 'Upload a new avatar image for the current user. Accepts image files up to 5MB in size.',
        tags: ['User - Session'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType(
                mediaType: 'multipart/form-data',
                schema: new OA\Schema(
                    type: 'object',
                    properties: [
                        new OA\Property(property: 'avatar', type: 'string', format: 'binary', description: 'Avatar image file'),
                    ],
                    required: ['avatar']
                )
            )
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'Avatar uploaded successfully',
                content: new OA\JsonContent(
                    type: 'object',
                    properties: [
                        new OA\Property(property: 'success', type: 'boolean', description: 'Success status'),
                        new OA\Property(property: 'message', type: 'string', description: 'Success message'),
                        new OA\Property(property: 'avatar_url', type: 'string', description: 'URL to the uploaded avatar'),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Invalid file, file too large, or invalid authentication'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to save avatar'),
        ]
    )]
    public function uploadAvatar(Request $request): Response
    {
        $user = AuthMiddleware::getCurrentUser($request);
        $config = App::getInstance(true)->getConfig();
        if ($user == null) {
            return ApiResponse::error('You are not allowed to access this resource!', 'INVALID_ACCOUNT_TOKEN', 400, []);
        }

        if ($config->getSetting(ConfigInterface::USER_ALLOW_AVATAR_CHANGE, 'true') == 'false') {
            return ApiResponse::error('You are not allowed to change your avatar!', 'AVATAR_CHANGE_NOT_ALLOWED', 403, []);
        }

        $uploadedFile = $request->files->get('avatar');

        if (!$uploadedFile) {
            return ApiResponse::error('No avatar file provided', 'NO_FILE_PROVIDED', 400);
        }

        // Validate file size (max 5MB)
        $maxSize = 5 * 1024 * 1024; // 5MB
        if ($uploadedFile->getSize() > $maxSize) {
            return ApiResponse::error('File too large. Maximum size is 5MB.', 'FILE_TOO_LARGE', 400);
        }

        // Define allowed MIME types for avatars (images only)
        $allowedMimeTypes = [
            'image/jpeg',
            'image/png',
            'image/gif',
            'image/webp',
        ];

        // Define allowed file extensions (must match MIME types)
        $allowedExtensions = [
            'jpg', 'jpeg', 'png', 'gif', 'webp',
        ];

        // Explicitly block dangerous executable extensions
        $blockedExtensions = [
            'php', 'phar', 'phtml', 'php3', 'php4', 'php5', 'php7', 'php8',
            'cgi', 'pl', 'py', 'rb', 'sh', 'bash',
            'jsp', 'jspx', 'asp', 'aspx', 'asmx',
            'exe', 'bat', 'cmd', 'com', 'scr', 'vbs', 'wsf',
            'jar', 'war', 'ear',
        ];

        // Get file extension from original filename
        $originalName = $uploadedFile->getClientOriginalName();
        $pathInfo = pathinfo($originalName);
        $originalExtension = strtolower($pathInfo['extension'] ?? '');
        $originalExtension = preg_replace('/[^a-zA-Z0-9]/', '', $originalExtension);

        // Validate extension - check blocked first
        if (!empty($originalExtension) && in_array($originalExtension, $blockedExtensions, true)) {
            return ApiResponse::error(
                'File type not allowed. Executable files are not permitted.',
                'INVALID_FILE_TYPE',
                400
            );
        }

        // Validate extension against allowlist
        if (empty($originalExtension) || !in_array($originalExtension, $allowedExtensions, true)) {
            return ApiResponse::error(
                'Invalid file type. Only JPEG, PNG, GIF, and WebP images are allowed.',
                'INVALID_FILE_TYPE',
                400
            );
        }

        // Get MIME type using reliable server-side detection
        $detectedMimeType = null;
        if (extension_loaded('fileinfo')) {
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            $tempPath = $uploadedFile->getPathname();
            if ($tempPath && file_exists($tempPath)) {
                $detectedMimeType = finfo_file($finfo, $tempPath);
            }
        }

        // Fallback to uploaded file's MIME type if finfo failed
        if (!$detectedMimeType) {
            $detectedMimeType = $uploadedFile->getMimeType();
        }

        // Validate MIME type (and that it matches the extension)
        if (
            empty($detectedMimeType)
            || !in_array($detectedMimeType, $allowedMimeTypes, true)
            || !UploadedFileType::matches($originalExtension, $detectedMimeType, UploadedFileType::IMAGE_TYPES)
        ) {
            return ApiResponse::error(
                'Invalid file type. Only JPEG, PNG, GIF, and WebP images are allowed.',
                'INVALID_MIME_TYPE',
                400
            );
        }

        // Generate unique filename using user UUID with validated extension
        $filename = $user['uuid'] . '.' . $originalExtension;
        $avatarsDir = __DIR__ . '/../../../../public/attachments/avatars/';

        // Ensure avatars directory exists
        if (!is_dir($avatarsDir)) {
            mkdir($avatarsDir, 0755, true);
        }

        $filePath = $avatarsDir . $filename;

        // Move uploaded file
        try {
            $uploadedFile->move($avatarsDir, $filename);

            // Set safe file permissions (read-only for owner and group, no execute)
            // This prevents accidental execution even if PHP execution is somehow enabled
            @chmod($filePath, 0644);

            // Generate URL for the avatar
            $appUrl = App::getInstance(true)->getConfig()->getSetting(ConfigInterface::APP_URL, '');
            $baseUrl = App::getInstance(true)->getBaseUrl();

            // Use base URL for localhost/detection, or APP_URL if it's valid and not default
            if (empty($appUrl) || strpos($appUrl, 'featherpanel.mythical.systems') !== false) {
                $appUrl = $baseUrl;
            }

            if (empty($appUrl)) {
                $appUrl = 'https://featherpanel.mythical.systems';
            }

            $avatarUrl = rtrim($appUrl, '/') . '/attachments/avatars/' . $filename;

            return ApiResponse::success([
                'avatar_url' => $avatarUrl,
            ], 'Avatar uploaded successfully', 200);
        } catch (\Exception $e) {
            return ApiResponse::error('Failed to save avatar', 'SAVE_FAILED', 500);
        }
    }

    #[OA\Get(
        path: '/api/user/preferences',
        summary: 'Get user preferences',
        description: 'Retrieve current user UI/UX preferences including theme, language, sidebar state, and other settings.',
        tags: ['User - Session'],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Preferences retrieved successfully',
                content: new OA\JsonContent(ref: '#/components/schemas/PreferencesResponse')
            ),
            new OA\Response(response: 400, description: 'Bad request - Invalid authentication token'),
            new OA\Response(response: 401, description: 'Unauthorized - User not authenticated'),
        ]
    )]
    public function getPreferences(Request $request): Response
    {
        $user = AuthMiddleware::getCurrentUser($request);
        if ($user == null) {
            return ApiResponse::error('You are not allowed to access this resource!', 'INVALID_ACCOUNT_TOKEN', 400, []);
        }

        $preferences = $this->applyPreferenceDefaults(UserPreference::getPreferences($user['uuid']));

        return ApiResponse::success([
            'preferences' => $preferences,
        ], 'Preferences retrieved successfully', 200);
    }

    #[OA\Patch(
        path: '/api/user/preferences',
        summary: 'Update user preferences',
        description: 'Update current user UI/UX preferences. Any preference fields can be provided and will be merged with existing preferences.',
        tags: ['User - Session'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/UserPreferences')
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'Preferences updated successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'preferences', ref: '#/components/schemas/UserPreferences'),
                        new OA\Property(property: 'message', type: 'string', description: 'Success message'),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Invalid authentication token or request data'),
            new OA\Response(response: 401, description: 'Unauthorized - User not authenticated'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to update preferences'),
        ]
    )]
    public function updatePreferences(Request $request): Response
    {
        $user = AuthMiddleware::getCurrentUser($request);
        if ($user == null) {
            return ApiResponse::error('You are not allowed to access this resource!', 'INVALID_ACCOUNT_TOKEN', 400, []);
        }

        $data = json_decode($request->getContent(), true);
        if ($data == null || !is_array($data)) {
            return ApiResponse::error('Invalid request data', 'INVALID_REQUEST_DATA', 400, []);
        }

        // Written only through /api/user/preferences/ui so its merge stays atomic.
        unset($data[UserPreference::UI_STATE_KEY], $data[ExternalNotifier::PREF_KEY]);
        // Written only through /api/user/notification-settings, which checks the webhook URL.

        // Free-form store: other keys are kept, but bounded in number and name.
        if (count($data) > self::MAX_PREFERENCE_KEYS_PER_UPDATE) {
            return ApiResponse::error('Too many preferences in one update', 'INVALID_PREFERENCES', 400, []);
        }
        foreach (array_keys($data) as $key) {
            if (!is_string($key) || preg_match('/^[A-Za-z0-9_.:-]{1,64}$/', $key) !== 1) {
                return ApiResponse::error('Invalid preference key', 'INVALID_PREFERENCES', 400, []);
            }
        }

        foreach (['favorite_server_uuids', 'favorite_webspace_uuids'] as $favoritesKey) {
            if (!array_key_exists($favoritesKey, $data)) {
                continue;
            }
            if (!is_array($data[$favoritesKey])) {
                return ApiResponse::error($favoritesKey . ' must be an array', 'INVALID_PREFERENCES', 400, []);
            }
            $cleanFavorites = [];
            foreach ($data[$favoritesKey] as $u) {
                if (!is_string($u)) {
                    continue;
                }
                if (!preg_match('/^[a-f0-9\-]{36}$/i', $u)) {
                    continue;
                }
                if (!in_array($u, $cleanFavorites, true)) {
                    $cleanFavorites[] = $u;
                }
                if (count($cleanFavorites) >= 50) {
                    break;
                }
            }
            $data[$favoritesKey] = $cleanFavorites;
        }

        if (array_key_exists('hide_server_ips', $data)) {
            if (!is_bool($data['hide_server_ips'])) {
                return ApiResponse::error('hide_server_ips must be a boolean', 'INVALID_PREFERENCES', 400, []);
            }
        }

        if (array_key_exists('timezone', $data)) {
            if ($data['timezone'] === null || $data['timezone'] === '') {
                // Treat empty value as "clear preference, fall back to browser/global default"
                $data['timezone'] = null;
            } elseif (!is_string($data['timezone']) || !TimeHelper::isValidTimezone($data['timezone'])) {
                return ApiResponse::error('Invalid timezone identifier', 'INVALID_TIMEZONE', 400, []);
            }
        }

        // Update preferences (merges with existing)
        $success = UserPreference::updatePreferences($user['uuid'], $data);

        if (!$success) {
            return ApiResponse::error('Failed to update preferences', 'FAILED_TO_UPDATE_PREFERENCES', 500);
        }

        // Get updated preferences to return
        $updatedPreferences = $this->applyPreferenceDefaults(UserPreference::getPreferences($user['uuid']));

        return ApiResponse::success([
            'preferences' => $updatedPreferences,
        ], 'Preferences updated successfully', 200);
    }

    #[OA\Get(
        path: '/api/user/mails',
        summary: 'Get user mails with pagination',
        description: 'Retrieve paginated mail list for the current user with optional search functionality.',
        tags: ['User - Session'],
        parameters: [
            new OA\Parameter(
                name: 'page',
                in: 'query',
                description: 'Page number (default: 1)',
                required: false,
                schema: new OA\Schema(type: 'integer', minimum: 1, default: 1)
            ),
            new OA\Parameter(
                name: 'limit',
                in: 'query',
                description: 'Number of records per page (default: 10, max: 100)',
                required: false,
                schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 10)
            ),
            new OA\Parameter(
                name: 'search',
                in: 'query',
                description: 'Search query to filter mails by subject or body',
                required: false,
                schema: new OA\Schema(type: 'string')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Mails retrieved successfully',
                content: new OA\JsonContent(
                    type: 'object',
                    properties: [
                        new OA\Property(property: 'mails', type: 'array', items: new OA\Items(type: 'object'), description: 'Array of mail items'),
                        new OA\Property(property: 'pagination', type: 'object', properties: [
                            new OA\Property(property: 'current_page', type: 'integer'),
                            new OA\Property(property: 'per_page', type: 'integer'),
                            new OA\Property(property: 'total_records', type: 'integer'),
                            new OA\Property(property: 'total_pages', type: 'integer'),
                            new OA\Property(property: 'has_next', type: 'boolean'),
                            new OA\Property(property: 'has_prev', type: 'boolean'),
                            new OA\Property(property: 'from', type: 'integer'),
                            new OA\Property(property: 'to', type: 'integer'),
                        ]),
                        new OA\Property(property: 'search', type: 'object', properties: [
                            new OA\Property(property: 'query', type: 'string'),
                            new OA\Property(property: 'has_results', type: 'boolean'),
                        ]),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Invalid authentication token'),
            new OA\Response(response: 401, description: 'Unauthorized - User not authenticated'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to retrieve mails'),
        ]
    )]
    public function getMails(Request $request): Response
    {
        $user = AuthMiddleware::getCurrentUser($request);
        if ($user == null) {
            return ApiResponse::error('You are not allowed to access this resource!', 'INVALID_ACCOUNT_TOKEN', 400, []);
        }

        $page = (int) $request->query->get('page', 1);
        $limit = (int) $request->query->get('limit', 10);
        $search = $request->query->get('search', '');

        // Validate pagination parameters
        if ($page < 1) {
            $page = 1;
        }
        if ($limit < 1) {
            $limit = 10;
        }
        if ($limit > 100) {
            $limit = 100;
        }

        $offset = ($page - 1) * $limit;
        $searchQuery = $search && trim($search) !== '' ? trim($search) : null;

        // Fetch paginated mails
        $mailList = MailList::getByUserUuidPaginated($user['uuid'], $searchQuery, $limit, $offset);
        $total = MailList::getCountByUserUuid($user['uuid'], $searchQuery);

        // Process mails to format them properly
        $mails = [];
        foreach ($mailList as $mail) {
            $mail = MailQueue::redactOneTimeCode($mail);
            $mailData = [
                'id' => (int) $mail['id'],
                'subject' => $mail['subject'] ?? '',
                'body' => $mail['body'] ?? '',
                'status' => $mail['status'] ?? 'pending',
                'created_at' => TimeHelper::toIso8601($mail['created_at'] ?? null),
            ];
            $mails[] = $mailData;
        }

        // Calculate pagination metadata
        $totalPages = ceil($total / $limit);
        $from = $total > 0 ? ($page - 1) * $limit + 1 : 0;
        $to = min($from + $limit - 1, $total);

        return ApiResponse::success([
            'mails' => $mails,
            'pagination' => [
                'current_page' => $page,
                'per_page' => $limit,
                'total_records' => $total,
                'total_pages' => $totalPages,
                'has_next' => $page < $totalPages,
                'has_prev' => $page > 1,
                'from' => $from,
                'to' => $to,
            ],
            'search' => [
                'query' => $searchQuery ?? '',
                'has_results' => count($mails) > 0,
            ],
        ], 'Mails retrieved successfully', 200);
    }

    #[OA\Post(
        path: '/api/user/mails/{id}/resend',
        summary: 'Resend a failed email',
        description: 'Re-queue a failed system email for delivery to the current user.',
        tags: ['User - Session'],
        parameters: [
            new OA\Parameter(
                name: 'id',
                in: 'path',
                description: 'Mail list entry ID',
                required: true,
                schema: new OA\Schema(type: 'integer', minimum: 1)
            ),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Email queued for resend'),
            new OA\Response(response: 400, description: 'Bad request - Mail cannot be resent or SMTP disabled'),
            new OA\Response(response: 401, description: 'Unauthorized - User not authenticated'),
            new OA\Response(response: 404, description: 'Mail not found'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to resend mail'),
        ]
    )]
    public function resendMail(Request $request, int $mailId): Response
    {
        $user = AuthMiddleware::getCurrentUser($request);
        if ($user == null) {
            return ApiResponse::error('You are not allowed to access this resource!', 'INVALID_ACCOUNT_TOKEN', 400, []);
        }

        if ($mailId <= 0) {
            return ApiResponse::error('Invalid mail ID', 'INVALID_MAIL_ID', 400);
        }

        $mailListEntry = MailList::getById($mailId);
        if (!$mailListEntry || ($mailListEntry['user_uuid'] ?? '') !== $user['uuid']) {
            return ApiResponse::error('Mail not found', 'MAIL_NOT_FOUND', 404);
        }

        $queueId = (int) ($mailListEntry['queue_id'] ?? 0);
        $queueEntry = MailQueue::getById($queueId);
        if (!$queueEntry) {
            return ApiResponse::error('Mail not found', 'MAIL_NOT_FOUND', 404);
        }

        if (($queueEntry['status'] ?? '') !== 'failed') {
            return ApiResponse::error('Only failed emails can be resent', 'MAIL_NOT_RESENDABLE', 400);
        }

        $app = App::getInstance(true);
        if ($app->getConfig()->getSetting(ConfigInterface::SMTP_ENABLED, 'false') !== 'true') {
            return ApiResponse::error('SMTP is not enabled', 'SMTP_DISABLED', 400);
        }

        if (!MailQueue::retry($queueId)) {
            return ApiResponse::error('Failed to queue email for resend', 'FAILED_TO_RESEND_MAIL', 500);
        }

        return ApiResponse::success([], 'Email queued for resend', 200);
    }

    #[OA\Get(
        path: '/api/user/activities',
        summary: 'Get user activities with pagination',
        description: 'Retrieve paginated activity list for the current user with optional search functionality.',
        tags: ['User - Session'],
        parameters: [
            new OA\Parameter(
                name: 'page',
                in: 'query',
                description: 'Page number (default: 1)',
                required: false,
                schema: new OA\Schema(type: 'integer', minimum: 1, default: 1)
            ),
            new OA\Parameter(
                name: 'limit',
                in: 'query',
                description: 'Number of records per page (default: 10, max: 100)',
                required: false,
                schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 10)
            ),
            new OA\Parameter(
                name: 'search',
                in: 'query',
                description: 'Search query to filter activities by name, context, or IP address',
                required: false,
                schema: new OA\Schema(type: 'string')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Activities retrieved successfully',
                content: new OA\JsonContent(
                    type: 'object',
                    properties: [
                        new OA\Property(property: 'activities', type: 'array', items: new OA\Items(type: 'object'), description: 'Array of activity items'),
                        new OA\Property(property: 'pagination', type: 'object', properties: [
                            new OA\Property(property: 'current_page', type: 'integer'),
                            new OA\Property(property: 'per_page', type: 'integer'),
                            new OA\Property(property: 'total_records', type: 'integer'),
                            new OA\Property(property: 'total_pages', type: 'integer'),
                            new OA\Property(property: 'has_next', type: 'boolean'),
                            new OA\Property(property: 'has_prev', type: 'boolean'),
                            new OA\Property(property: 'from', type: 'integer'),
                            new OA\Property(property: 'to', type: 'integer'),
                        ]),
                        new OA\Property(property: 'search', type: 'object', properties: [
                            new OA\Property(property: 'query', type: 'string'),
                            new OA\Property(property: 'has_results', type: 'boolean'),
                        ]),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Invalid authentication token'),
            new OA\Response(response: 401, description: 'Unauthorized - User not authenticated'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to retrieve activities'),
        ]
    )]
    public function getActivities(Request $request): Response
    {
        $user = AuthMiddleware::getCurrentUser($request);
        if ($user == null) {
            return ApiResponse::error('You are not allowed to access this resource!', 'INVALID_ACCOUNT_TOKEN', 400, []);
        }

        $app = App::getInstance(true);
        $page = (int) $request->query->get('page', 1);
        $limit = (int) $request->query->get('limit', 10);
        $search = $request->query->get('search', '');

        // Validate pagination parameters
        if ($page < 1) {
            $page = 1;
        }
        if ($limit < 1) {
            $limit = 10;
        }
        if ($limit > 100) {
            $limit = 100;
        }

        $offset = ($page - 1) * $limit;
        $searchQuery = $search && trim($search) !== '' ? trim($search) : null;

        // Fetch paginated activities
        $activities = Activity::getActivitiesByUserPaginated($user['uuid'], $searchQuery, $limit, $offset);
        $total = Activity::getCountByUserUuid($user['uuid'], $searchQuery);

        // Process activities to format them properly
        $formattedActivities = [];
        $hideIps = $app->getConfig()->getSetting(ConfigInterface::SERVER_HIDE_IPS, 'false') === 'true';
        foreach ($activities as $activity) {
            if ($app->isDemoMode()) {
                $ipAddress = $app->getIPIntoFBIFormat();
            } elseif ($hideIps) {
                $ipAddress = '***.***.***.***';
            } else {
                $ipAddress = $activity['ip_address'] ?? null;
            }
            $activityData = [
                'id' => (int) $activity['id'],
                'user_uuid' => $activity['user_uuid'] ?? '',
                'name' => $activity['name'] ?? '',
                'context' => $activity['context'] ?? null,
                'ip_address' => $ipAddress,
                'created_at' => TimeHelper::toIso8601($activity['created_at'] ?? null),
                'updated_at' => TimeHelper::toIso8601($activity['updated_at'] ?? null),
            ];
            $formattedActivities[] = $activityData;
        }

        // Calculate pagination metadata
        $totalPages = ceil($total / $limit);
        $from = $total > 0 ? ($page - 1) * $limit + 1 : 0;
        $to = min($from + $limit - 1, $total);

        return ApiResponse::success([
            'activities' => $formattedActivities,
            'pagination' => [
                'current_page' => $page,
                'per_page' => $limit,
                'total_records' => $total,
                'total_pages' => $totalPages,
                'has_next' => $page < $totalPages,
                'has_prev' => $page > 1,
                'from' => $from,
                'to' => $to,
            ],
            'search' => [
                'query' => $searchQuery ?? '',
                'has_results' => count($formattedActivities) > 0,
            ],
        ], 'Activities retrieved successfully', 200);
    }

    #[OA\Post(
        path: '/api/user/sign-api-key',
        summary: 'Sign API key',
        description: 'Sign an API key',
        tags: ['User - Session'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                ref: '#/components/schemas/SignApiKeyRequest'
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'API key signed successfully', content: new OA\JsonContent(
                ref: '#/components/schemas/SignApiKeyResponse'
            )),
            new OA\Response(response: 400, description: 'Bad request - Invalid request data, API key cannot be empty, or Invalid API key'),
            new OA\Response(response: 401, description: 'Unauthorized - User not authenticated'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to sign API key'),
        ]
    )]
    public function signApiKey(Request $request): Response
    {
        $user = AuthMiddleware::getCurrentUser($request);
        if ($user == null) {
            return ApiResponse::error('You are not allowed to access this resource!', 'INVALID_ACCOUNT_TOKEN', 400, []);
        }

        $data = json_decode($request->getContent(), true);
        if ($data == null || !isset($data['api_key']) || !is_string($data['api_key'])) {
            return ApiResponse::error('API key is required', 'API_KEY_REQUIRED', 400, []);
        }

        $apiKey = $data['api_key'];
        if (empty($apiKey)) {
            return ApiResponse::error('API key cannot be empty', 'API_KEY_EMPTY', 400, []);
        }

        $apiClient = ApiClient::getApiClientByPrivateKey($apiKey);
        if ($apiClient == null) {
            $apiClient = ApiClient::getApiClientByPublicKey($apiKey);
            if ($apiClient == null) {
                return ApiResponse::error('Invalid API key', 'INVALID_API_KEY', 400, []);
            }
        }

        // Only the owner of the API client may have its key signed.
        if (($apiClient['user_uuid'] ?? null) !== ($user['uuid'] ?? null)) {
            return ApiResponse::error('You are not allowed to sign this API key', 'UNAUTHORIZED_ACCESS', 403, []);
        }

        $signature = hash_hmac('sha256', $apiKey, $apiClient['private_key']);

        return ApiResponse::success([
            'signature' => $signature,
            'api_key' => $apiKey,
        ], 'API key signed successfully', 200);
    }

    /**
     * Adds effective defaults for preferences that hold no stored value yet.
     *
     * `hide_server_ips` follows the administrator-wide setting until the user
     * flips the switch themselves, so a global opt-in stays respected and GET
     * and PATCH responses always agree.
     *
     * @param array $preferences the stored preferences
     *
     * @return array the preferences with defaults applied
     */
    private function applyPreferenceDefaults(array $preferences): array
    {

        if (!array_key_exists('hide_server_ips', $preferences)) {
            $preferences['hide_server_ips'] =
                App::getInstance(true)->getConfig()->getSetting(ConfigInterface::SERVER_HIDE_IPS, 'false') === 'true';
        }

        return $preferences;
    }
}
