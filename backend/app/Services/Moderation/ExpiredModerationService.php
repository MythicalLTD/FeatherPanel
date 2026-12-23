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

namespace App\Services\Moderation;

use App\App;
use App\Chat\User;
use App\Chat\Server;
use App\Chat\Database;
use App\Chat\WebSpace;
use App\Chat\VmInstance;
use App\Config\ConfigInterface;
use App\Mail\MailTemplateSupport;
use App\Mail\templates\VmUnsuspended;
use App\Mail\templates\ServerUnbanned;
use App\Helpers\ModerationReasonHelper;
use App\Mail\templates\AccountUnBanned;
use App\Plugins\Events\Events\VdsEvent;
use App\Plugins\Events\Events\UserEvent;
use App\Plugins\Events\Events\ServerEvent;
use App\Services\Webhooks\WebhookPayloads;
use App\Services\Server\WingsSuspensionSync;
use App\Services\Webhooks\WebhookDispatcher;

/**
 * Lifts bans and suspensions whose end date has passed.
 */
class ExpiredModerationService
{
    private const BATCH = 50;

    /**
     * @return array{users: int, servers: int, vds: int}
     */
    public static function run(): array
    {
        return [
            'users' => self::each('featherpanel_users', "banned = 'true' AND deleted = 'false' AND ban_expires_at", self::liftUser(...)),
            'servers' => self::liftServers(),
            'vds' => self::each('featherpanel_vm_instances', 'suspended = 1 AND suspension_expires_at', self::liftVds(...)),
        ];
    }

    /** The service itself has run out, so the suspension has to stay. */
    public static function serviceExpired(array $row): bool
    {
        $expiresAt = trim((string) ($row['expires_at'] ?? ''));

        return $expiresAt !== '' && $expiresAt <= gmdate('Y-m-d H:i:s');
    }

    private static function liftServers(): int
    {
        $failedNodes = [];

        return self::each(
            'featherpanel_servers',
            'suspended = 1 AND suspension_expires_at',
            static function (array $server) use (&$failedNodes): bool {
                $id = (int) $server['id'];
                $nodeId = (int) $server['node_id'];
                if (self::serviceExpired($server)) {
                    Server::updateServerById($id, self::serviceExpiredFields($server));

                    return false;
                }
                // One unreachable node must not hold up the rest of the run with timeouts.
                if (isset($failedNodes[$nodeId]) || !self::claim('featherpanel_servers', $id, 'suspension_expires_at', ModerationReasonHelper::suspensionClearedFields())) {
                    return false;
                }
                if (!WingsSuspensionSync::afterUnsuspend($server)) {
                    $failedNodes[$nodeId] = true;
                    // Keep it suspended so the next run tries again.
                    Server::updateServerById($id, array_intersect_key($server, ModerationReasonHelper::suspensionClearedFields()));
                    self::logger()->warning('Suspension of server ' . $server['uuid'] . ' has ended, but its node could not be updated. Trying again on the next run.');

                    return false;
                }

                self::emit(ServerEvent::onServerUnsuspended(), ['server' => $server, 'unsuspended_by' => null]);
                WebhookDispatcher::dispatch('server.unsuspended', static fn (): array => [
                    'server' => WebhookPayloads::server(Server::getServerById($id) ?? $server),
                    'source' => 'expiry',
                    'actor' => null,
                ]);
                $owner = $server['owner_id'] === null ? null : User::getUserById((int) $server['owner_id']);
                $restoredAt = date('Y-m-d H:i');
                self::mail(ServerUnbanned::class, $owner, 'Server unsuspended on %s', [
                    'server_name' => $server['name'],
                    'unsuspend_time' => $restoredAt,
                    'unsuspension_time' => $restoredAt,
                    'server_url' => MailTemplateSupport::serverUrl(self::appUrl(), (string) ($server['uuidShort'] ?? '')),
                    'panel_url' => MailTemplateSupport::joinUrl(self::appUrl(), 'dashboard'),
                ]);

                return true;
            }
        );
    }

    private static function liftUser(array $user): bool
    {
        $fields = ModerationReasonHelper::banClearedFields();
        if (!self::claim('featherpanel_users', (int) $user['id'], 'ban_expires_at', $fields)) {
            return false;
        }

        foreach (WebSpace::listByOwnerId((int) $user['id']) as $space) {
            if (($space['status'] ?? '') === 'suspended' && !empty($space['uuid'])) {
                WebSpace::updateStatus((string) $space['uuid'], 'installed');
            }
        }

        self::emit(UserEvent::onUserUpdated(), ['user' => $user, 'updated_data' => $fields, 'updated_by' => null]);
        WebhookDispatcher::dispatch('user.updated', static fn (): array => [
            'user' => WebhookPayloads::user(User::getUserByUuid((string) $user['uuid']) ?? $user),
            'changed' => ['banned', 'ban_reason'],
            'source' => 'expiry',
            'actor' => null,
        ]);
        $restoredAt = date('Y-m-d H:i:s');
        self::mail(AccountUnBanned::class, $user, 'Your account has been unsuspended on %s', [
            'unsuspend_time' => $restoredAt,
            'unsuspension_time' => $restoredAt,
        ]);

        return true;
    }

    private static function liftVds(array $instance): bool
    {
        $id = (int) $instance['id'];
        if (self::serviceExpired($instance)) {
            VmInstance::update($id, self::serviceExpiredFields($instance));

            return false;
        }
        if (!self::claim('featherpanel_vm_instances', $id, 'suspension_expires_at', ModerationReasonHelper::suspensionClearedFields())) {
            return false;
        }

        self::emit(VdsEvent::onVdsUnsuspended(), [
            'user_uuid' => null,
            'vds_id' => $id,
            'vmid' => (int) ($instance['vmid'] ?? 0),
            'context' => ['source' => 'expiry'],
        ]);
        WebhookDispatcher::dispatch('vds.unsuspended', static fn (): array => [
            'vds' => WebhookPayloads::vds(VmInstance::getById($id) ?? $instance),
            'source' => 'expiry',
            'actor' => null,
        ]);
        $owner = empty($instance['user_uuid']) ? null : User::getUserByUuid((string) $instance['user_uuid']);
        self::mail(VmUnsuspended::class, $owner, 'VM unsuspended on %s', [
            'vm_hostname' => $instance['hostname'] ?? 'VM-' . $id,
        ]);

        return true;
    }

    /**
     * @param callable(array<string, mixed>): bool $lift
     */
    private static function each(string $table, string $condition, callable $lift): int
    {
        $stmt = Database::getPdoConnection()->prepare(
            "SELECT * FROM {$table} WHERE {$condition} <= :now ORDER BY id LIMIT " . self::BATCH
        );
        $stmt->execute(['now' => gmdate('Y-m-d H:i:s')]);

        $lifted = 0;
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            try {
                $lifted += $lift($row) ? 1 : 0;
            } catch (\Throwable $e) {
                self::logger()->error("Could not finish lifting an expired ban or suspension ({$table} #{$row['id']}): " . $e->getMessage());
            }
        }

        return $lifted;
    }

    /**
     * Clear the row only while its end date is still in the past, so an overlapping run or
     * a new ban set in the meantime is left alone.
     *
     * @param array<string, int|string|null> $fields
     */
    private static function claim(string $table, int $id, string $expiryColumn, array $fields): bool
    {
        $set = implode(', ', array_map(static fn (string $field): string => "`{$field}` = :{$field}", array_keys($fields)));
        $stmt = Database::getPdoConnection()->prepare(
            "UPDATE {$table} SET {$set} WHERE id = :row_id AND {$expiryColumn} <= :now"
        );
        $stmt->execute($fields + ['row_id' => $id, 'now' => gmdate('Y-m-d H:i:s')]);

        return $stmt->rowCount() === 1;
    }

    /**
     * @return array<string, int|string|null>
     */
    private static function serviceExpiredFields(array $row): array
    {
        return ModerationReasonHelper::suspensionAppliedFields(
            ModerationReasonHelper::formatReason('payment_overdue', 'Service expired on ' . $row['expires_at']),
            ['uuid' => 'system']
        );
    }

    private static function mail(string $template, ?array $user, string $subject, array $data): void
    {
        if ($user === null) {
            return;
        }
        $config = App::getInstance(true)->getConfig();
        $appName = $config->getSetting(ConfigInterface::APP_NAME, 'FeatherPanel');
        try {
            $template::send($data + [
                'email' => $user['email'],
                'subject' => sprintf($subject, $appName),
                'app_name' => $appName,
                'app_url' => self::appUrl(),
                'first_name' => $user['first_name'],
                'last_name' => $user['last_name'],
                'username' => $user['username'],
                'app_support_url' => $config->getSetting(ConfigInterface::APP_SUPPORT_URL, 'https://discord.mythical.systems'),
                'uuid' => $user['uuid'],
                'enabled' => $config->getSetting(ConfigInterface::SMTP_ENABLED, 'false'),
            ]);
        } catch (\Throwable $e) {
            self::logger()->error('Failed to send the end of suspension email: ' . $e->getMessage());
        }
    }

    private static function emit(string $event, array $payload): void
    {
        global $eventManager;
        if (!isset($eventManager)) {
            return;
        }
        try {
            $eventManager->emit($event, $payload);
        } catch (\Throwable $e) {
            self::logger()->error('Event listener failed for ' . $event . ': ' . $e->getMessage());
        }
    }

    private static function appUrl(): string
    {
        return (string) App::getInstance(true)->getConfig()->getSetting(ConfigInterface::APP_URL, 'https://featherpanel.mythical.systems');
    }

    private static function logger(): \App\Logger\LoggerFactory
    {
        return App::getInstance(true)->getLogger();
    }
}
