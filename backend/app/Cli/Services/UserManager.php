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

namespace App\Cli\Services;

use App\App;
use App\Chat\Role;
use App\Chat\User;
use App\Chat\WebNode;
use App\Chat\Activity;
use App\Chat\WebSpace;
use App\Chat\UserSession;
use App\Helpers\UUIDUtils;
use App\Config\ConfigInterface;
use App\Helpers\PasswordHasher;
use App\Helpers\RoleSafeguards;
use App\Mail\templates\Welcome;
use App\Cli\Support\CliException;
use App\Helpers\FeatherQuilldClient;
use App\Helpers\EmailDomainValidator;
use App\Mail\templates\AccountBanned;
use App\Helpers\ModerationReasonHelper;
use App\Mail\templates\AccountUnBanned;
use App\Plugins\Events\Events\UserEvent;
use App\Services\User\UserDeletionService;
use App\Services\Webhooks\WebhookPayloads;
use App\Services\Webhooks\WebhookDispatcher;
use App\Services\Servers\UserServerAccessRevoker;

/**
 * Account changes made from the command line. Applies the same validation,
 * anti-lockout safeguards, webhooks, e-mails and session revocation as
 * App\Controllers\Admin\UsersController. There is no signed-in admin here, so the
 * rank and step-up checks do not apply: shell access already outranks them.
 */
class UserManager
{
    private const LENGTHS = [
        'username' => [3, 32],
        'first_name' => [1, 64],
        'last_name' => [1, 64],
        'email' => [3, 255],
        'password' => [8, 255],
    ];

    /** @return array<string, mixed> */
    public static function find(string $identifier): array
    {
        $identifier = trim($identifier);
        $user = null;
        if (str_contains($identifier, '@')) {
            $user = User::getUserByEmail($identifier);
        } elseif (preg_match('/^[a-f0-9]{8}(-[a-f0-9]{4}){3}-[a-f0-9]{12}$/i', $identifier) === 1) {
            $user = User::getUserByUuid($identifier);
        } elseif (ctype_digit($identifier)) {
            $user = User::getUserById((int) $identifier);
        }
        $user ??= $identifier === '' ? null : User::getUserByUsername($identifier);
        if ($user === null) {
            throw new CliException("No user found for \"$identifier\" (use an id, uuid, username or e-mail)");
        }

        return $user;
    }

    /** @return array<string, mixed> */
    public static function findRole(string $identifier): array
    {
        $identifier = trim($identifier);
        foreach (Role::getAllRoles() as $role) {
            if (
                (string) $role['id'] === $identifier
                || strcasecmp((string) $role['name'], $identifier) === 0
                || strcasecmp((string) $role['display_name'], $identifier) === 0
            ) {
                return $role;
            }
        }

        throw new CliException("No role found for \"$identifier\"");
    }

    /** @return array<int, string> role id => display name */
    public static function roleNames(): array
    {
        return array_column(Role::getAllRoles(), 'display_name', 'id');
    }

    /** Check one profile field and return the trimmed value. */
    public static function validateField(string $field, string $value, ?string $currentUuid = null, ?string $currentValue = null): string
    {
        $label = ucfirst(str_replace('_', ' ', $field));
        if ($field !== 'password') {
            $value = trim($value);
        }
        [$min, $max] = self::LENGTHS[$field] ?? throw new CliException("Unknown field $field");
        if (strlen($value) < $min) {
            throw new CliException($min === 1 ? "$label is required" : "$label must be at least $min characters long");
        }
        if (strlen($value) > $max) {
            throw new CliException("$label must be at most $max characters long");
        }
        if ($value === $currentValue) {
            return $value;
        }

        if ($field === 'username') {
            if (preg_match('/^[a-zA-Z0-9_]+$/D', $value) !== 1) {
                throw new CliException('Username can only contain letters, numbers and underscores');
            }
            $holder = User::getUserByUsername($value);
            if ($holder !== null && $holder['uuid'] !== $currentUuid) {
                throw new CliException('Username already exists');
            }
        }
        if ($field === 'email') {
            if (!filter_var($value, FILTER_VALIDATE_EMAIL)) {
                throw new CliException('Invalid email address');
            }
            $rejection = EmailDomainValidator::getRejection(self::app()->getConfig(), $value);
            if ($rejection !== null) {
                throw new CliException($rejection['message']);
            }
            $holder = User::getUserByEmail($value);
            if ($holder !== null && $holder['uuid'] !== $currentUuid) {
                throw new CliException('Email already exists');
            }
        }

        return $value;
    }

    /**
     * @param array<string, string> $fields username, email, first_name, last_name and password
     *
     * @return array<string, mixed> the new user
     */
    public static function create(array $fields, ?int $roleId = null, bool $sendEmail = true): array
    {
        $data = [];
        foreach (array_keys(self::LENGTHS) as $field) {
            $data[$field] = self::validateField($field, $fields[$field] ?? '');
        }
        $roleId ??= RoleSafeguards::defaultRegistrationRoleId() ?? 1;
        if (Role::getById($roleId) === null) {
            throw new CliException('Role not found');
        }

        $plainPassword = $data['password'];
        $data['password'] = PasswordHasher::hash($plainPassword);
        $data['uuid'] = UUIDUtils::generateV4();
        $data['remember_token'] = User::generateAccountToken();
        $data['role_id'] = $roleId;

        $userId = User::createUser($data);
        if (!$userId) {
            throw new CliException('Failed to create the user, see the panel log');
        }
        $user = User::getUserById($userId) ?? $data;

        if ($sendEmail) {
            self::mail(Welcome::class, $user, 'Welcome to %s', ['password' => $plainPassword]);
        }
        self::log($user, 'register', 'User created from the command line');
        Events::emit(UserEvent::onUserCreated(), [
            'user' => $data,
            'user_id' => $userId,
            'uuid' => $data['uuid'],
            'created_by' => null,
        ]);
        WebhookDispatcher::dispatch('user.created', static fn (): array => [
            'user' => WebhookPayloads::user($user),
            'source' => 'cli',
            'actor' => null,
        ]);

        return $user;
    }

    /**
     * @param array<string, mixed> $user
     * @param array<string, string> $fields profile fields and/or role_id; unchanged values are ignored
     *
     * @return list<string> names of the changed fields
     */
    public static function update(array $user, array $fields): array
    {
        self::guardDemo($user);
        $data = [];
        foreach ($fields as $field => $value) {
            if ($field === 'role_id') {
                $roleId = (int) $value;
                if (Role::getById($roleId) === null) {
                    throw new CliException('Role not found');
                }
                if ($roleId !== (int) $user['role_id']) {
                    self::guardLockout($user, $roleId, false);
                    $data['role_id'] = $roleId;
                }
                continue;
            }
            $current = $field === 'password' ? null : (string) $user[$field];
            $value = self::validateField($field, $value, (string) $user['uuid'], $current);
            if ($value !== $current) {
                $data[$field] = $value;
            }
        }
        if ($data === []) {
            return [];
        }

        $changed = array_keys($data);
        if (isset($data['password'])) {
            $data['password'] = PasswordHasher::hash($data['password']);
            $data['remember_token'] = User::generateAccountToken();
        }
        self::save($user, $data, $changed);
        if (isset($data['password'])) {
            UserServerAccessRevoker::revokeEverywhere($user);
        }

        return $changed;
    }

    /** @param array<string, mixed> $user */
    public static function ban(array $user, string $reason): void
    {
        self::guardDemo($user);
        if (self::isBanned($user)) {
            throw new CliException('User is already banned');
        }
        $reason = ModerationReasonHelper::normalizeDetails($reason);
        $error = ModerationReasonHelper::validateReason($reason);
        if ($error !== null) {
            throw new CliException($error);
        }
        self::guardLockout($user, null, true);

        self::save($user, ModerationReasonHelper::banAppliedFields($reason, null), ['banned', 'ban_reason'], $reason);
        UserServerAccessRevoker::revokeEverywhere($user);

        foreach (WebSpace::listByOwnerId((int) $user['id']) as $space) {
            $uuid = (string) ($space['uuid'] ?? '');
            if ($uuid === '') {
                continue;
            }
            $node = WebNode::getWebNodeById((int) ($space['web_node_id'] ?? 0));
            if ($node) {
                FeatherQuilldClient::powerWebSpace($node, $uuid, 'stop');
            }
            WebSpace::updateStatus($uuid, 'suspended');
        }

        self::mail(AccountBanned::class, $user, 'Your account has been suspended on %s', [
            'suspension_time' => date('Y-m-d H:i:s'),
            'suspension_reason' => $reason,
        ]);
    }

    /** @param array<string, mixed> $user */
    public static function unban(array $user): void
    {
        self::guardDemo($user);
        if (!self::isBanned($user)) {
            throw new CliException('User is not banned');
        }
        self::save($user, ModerationReasonHelper::banClearedFields(), ['banned', 'ban_reason']);

        foreach (WebSpace::listByOwnerId((int) $user['id']) as $space) {
            if (($space['status'] ?? '') === 'suspended' && !empty($space['uuid'])) {
                WebSpace::updateStatus((string) $space['uuid'], 'installed');
            }
        }

        self::mail(AccountUnBanned::class, $user, 'Your account has been unsuspended on %s', [
            'unsuspension_time' => date('Y-m-d H:i:s'),
        ]);
    }

    /** @param array<string, mixed> $user */
    public static function verifyEmail(array $user): void
    {
        self::guardDemo($user);
        if (trim((string) ($user['mail_verify'] ?? '')) === '') {
            throw new CliException('Email is already verified');
        }
        self::save($user, ['mail_verify' => null], ['mail_verify']);
    }

    /** @param array<string, mixed> $user */
    public static function disableTwoFactor(array $user): void
    {
        self::guardDemo($user);
        if (($user['two_fa_enabled'] ?? 'false') !== 'true') {
            throw new CliException('Two-factor authentication is not enabled for this user');
        }
        self::save($user, ['two_fa_enabled' => 'false', 'two_fa_key' => null], ['two_fa_enabled']);
    }

    /**
     * End every browser, console and SFTP session of the user.
     *
     * @param array<string, mixed> $user
     */
    public static function signOut(array $user): void
    {
        self::guardDemo($user);
        self::save($user, ['remember_token' => User::generateAccountToken()], ['sessions']);
        UserSession::revokeOthers((int) $user['id'], null);
        UserServerAccessRevoker::revokeEverywhere($user);
    }

    /** @param array<string, mixed> $user */
    public static function delete(array $user): void
    {
        self::guardDemo($user);
        self::guardLockout($user, null, true);
        $result = UserDeletionService::hardDelete($user, null, 'User deleted from the command line');
        if (!$result['success']) {
            throw new CliException($result['error'] ?? 'Failed to delete the user');
        }
    }

    /** @param array<string, mixed> $user */
    public static function isBanned(array $user): bool
    {
        return ($user['banned'] ?? 'false') === 'true';
    }

    /**
     * Fields that are safe to print.
     *
     * @param array<string, mixed> $user
     *
     * @return array<string, mixed>
     */
    public static function describe(array $user): array
    {
        $roleId = (int) $user['role_id'];

        return [
            'id' => (int) $user['id'],
            'uuid' => $user['uuid'],
            'username' => $user['username'],
            'email' => $user['email'],
            'first_name' => $user['first_name'],
            'last_name' => $user['last_name'],
            'role_id' => $roleId,
            'role' => self::roleNames()[$roleId] ?? null,
            'banned' => self::isBanned($user),
            'ban_reason' => $user['ban_reason'] ?? null,
            'email_verified' => trim((string) ($user['mail_verify'] ?? '')) === '',
            'two_factor' => ($user['two_fa_enabled'] ?? 'false') === 'true',
            'external_id' => $user['external_id'] ?? null,
            'first_seen' => $user['first_seen'] ?? null,
            'last_seen' => $user['last_seen'] ?? null,
        ];
    }

    public static function randomPassword(): string
    {
        $alphabet = 'abcdefghijkmnopqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $password = '';
        for ($i = 0; $i < 20; ++$i) {
            $password .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return $password;
    }

    /**
     * @param array<string, mixed> $user
     * @param array<string, mixed> $data
     * @param list<string> $changed
     */
    private static function save(array $user, array $data, array $changed, ?string $reason = null): void
    {
        if (!User::updateUser((string) $user['uuid'], $data)) {
            throw new CliException('Failed to update the user, see the panel log');
        }
        self::log($user, 'update_user', 'Changed from the command line: ' . implode(', ', $changed));
        Events::emit(UserEvent::onUserUpdated(), ['user' => $user, 'updated_data' => $data, 'updated_by' => null]);
        WebhookDispatcher::dispatch('user.updated', static fn (): array => array_filter([
            'user' => WebhookPayloads::user(User::getUserByUuid((string) $user['uuid']) ?? $user),
            'changed' => $changed,
            'reason' => $reason,
            'actor' => null,
        ], static fn (mixed $value, string $key): bool => $key !== 'reason' || $value !== null, ARRAY_FILTER_USE_BOTH));
    }

    /** @param array<string, mixed> $user */
    private static function guardLockout(array $user, ?int $newRoleId, bool $deactivating): void
    {
        if (RoleSafeguards::userChangeLocksOut($user, $newRoleId, $deactivating)) {
            throw new CliException(RoleSafeguards::message(RoleSafeguards::LAST_ROOT_USER));
        }
    }

    /** @param array<string, mixed> $user */
    private static function guardDemo(array $user): void
    {
        if (in_array((int) $user['id'], [1, 2], true) && self::app()->isDemoMode()) {
            throw new CliException('This account cannot be changed in demo mode');
        }
    }

    /** @param array<string, mixed> $user */
    private static function log(array $user, string $name, string $context): void
    {
        Activity::createActivity([
            'user_uuid' => $user['uuid'],
            'name' => $name,
            'context' => $context,
            'ip_address' => '127.0.0.1',
        ]);
    }

    /**
     * Queue an account e-mail. Best effort: the change itself is already saved.
     *
     * @param class-string $template
     * @param array<string, mixed> $user
     * @param array<string, string> $extra
     */
    private static function mail(string $template, array $user, string $subject, array $extra): void
    {
        try {
            $config = self::app()->getConfig();
            $appName = (string) $config->getSetting(ConfigInterface::APP_NAME, 'FeatherPanel');
            $template::send([
                'email' => $user['email'],
                'subject' => sprintf($subject, $appName),
                'app_name' => $appName,
                'app_url' => $config->getSetting(ConfigInterface::APP_URL, 'https://featherpanel.mythical.systems'),
                'first_name' => $user['first_name'],
                'last_name' => $user['last_name'],
                'username' => $user['username'],
                'app_support_url' => $config->getSetting(ConfigInterface::APP_SUPPORT_URL, 'https://discord.mythical.systems'),
                'uuid' => $user['uuid'],
                'enabled' => $config->getSetting(ConfigInterface::SMTP_ENABLED, 'false'),
            ] + $extra);
        } catch (\Throwable $e) {
            self::app()->getLogger()->error('CLI: account e-mail could not be queued: ' . $e->getMessage());
        }
    }

    private static function app(): App
    {
        return App::getInstance(true);
    }
}
