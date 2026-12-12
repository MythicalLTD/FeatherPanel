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

namespace App\Services\FeatherZeroTrust;

use App\App;
use App\Chat\Node;
use App\Chat\User;
use App\Chat\Server;
use App\Config\ConfigInterface;
use App\Mail\MailTemplateSupport;
use App\Mail\templates\ServerBanned;
use App\Helpers\ModerationReasonHelper;
use App\Plugins\Events\Events\ServerEvent;
use App\Services\Webhooks\WebhookPayloads;
use App\Services\Server\WingsSuspensionSync;
use App\Services\Webhooks\WebhookDispatcher;

/**
 * Suspension Service for FeatherZeroTrust.
 *
 * Handles automatic server suspension when detections are found.
 */
class SuspensionService
{
    /**
     * Whether auto-suspend should run for this scan result (config + detection count only).
     */
    public static function shouldAutoSuspend(bool $autoSuspendEnabled, int $detectionsCount): bool
    {
        return $autoSuspendEnabled && $detectionsCount > 0;
    }

    /**
     * Suspend a server if auto-suspend is enabled and detections are found.
     *
     * @param string $serverUuid Server UUID
     * @param int $detectionsCount Number of detections found
     * @param Configuration $config Configuration instance
     *
     * @return bool True if server was suspended, false otherwise
     */
    public static function suspendIfNeeded(string $serverUuid, int $detectionsCount, Configuration $config): bool
    {
        $configData = $config->getAll();

        // Check if auto-suspend is enabled and there are detections
        if (!self::shouldAutoSuspend((bool) ($configData['auto_suspend'] ?? false), $detectionsCount)) {
            return false;
        }

        try {
            // Get server information
            $server = Server::getServerByUuid($serverUuid);

            if (!$server) {
                App::getInstance(true)->getLogger()->warning("FeatherZeroTrust: Server not found for UUID: {$serverUuid}");

                return false;
            }

            // Check if server is already suspended
            if ($server['suspended'] == 1) {
                App::getInstance(true)->getLogger()->info("FeatherZeroTrust: Server {$serverUuid} is already suspended");

                return false;
            }

            // Get node information
            $node = Node::getNodeById($server['node_id']);

            if (!$node) {
                App::getInstance(true)->getLogger()->warning("FeatherZeroTrust: Node not found for server: {$serverUuid}");

                return false;
            }

            // Update server status to suspended
            $reason = ModerationReasonHelper::formatReason('featherzerotrust', "{$detectionsCount} detection(s)");
            $systemActor = ['uuid' => 'system', 'username' => 'FeatherZeroTrust'];
            $updated = Server::updateServerById($server['id'], ModerationReasonHelper::suspensionAppliedFields($reason, $systemActor));

            if (!$updated) {
                App::getInstance(true)->getLogger()->error("FeatherZeroTrust: Failed to suspend server {$serverUuid} in database");

                return false;
            }

            // Sync the suspended flag to Wings (stops the process and closes consoles).
            // Fall back to a kill if the sync fails; the DB change is already committed.
            if (!WingsSuspensionSync::afterSuspend($server)) {
                App::getInstance(true)->getLogger()->warning("FeatherZeroTrust: Failed to sync or kill server {$serverUuid} in Wings");
            }

            // Emit event
            global $eventManager;
            if (isset($eventManager) && $eventManager !== null) {
                $eventManager->emit(
                    ServerEvent::onServerSuspended(),
                    [
                        'server' => $server,
                        'suspended_by' => [
                            'uuid' => 'system',
                            'username' => 'FeatherZeroTrust',
                            'email' => 'system@featherpanel',
                        ],
                    ]
                );
            }

            WebhookDispatcher::dispatch('server.suspended', static fn (): array => [
                'server' => WebhookPayloads::server(Server::getServerById((int) $server['id']) ?? $server),
                'source' => 'featherzerotrust',
                'reason' => $reason,
                'actor' => null,
            ]);

            // Send email notification to server owner
            $config = App::getInstance(true)->getConfig();
            $user = User::getUserById($server['owner_id']);

            if ($user) {
                try {
                    $appUrl = $config->getSetting(ConfigInterface::APP_URL, 'https://featherpanel.mythical.systems');
                    ServerBanned::send([
                        'email' => $user['email'],
                        'subject' => 'Server suspended on ' . $config->getSetting(ConfigInterface::APP_NAME, 'FeatherPanel'),
                        'app_name' => $config->getSetting(ConfigInterface::APP_NAME, 'FeatherPanel'),
                        'app_url' => $appUrl,
                        'first_name' => $user['first_name'],
                        'last_name' => $user['last_name'],
                        'username' => $user['username'],
                        'app_support_url' => $config->getSetting(ConfigInterface::APP_SUPPORT_URL, 'https://discord.mythical.systems'),
                        'uuid' => $user['uuid'],
                        'enabled' => $config->getSetting(ConfigInterface::SMTP_ENABLED, 'false'),
                        'server_name' => $server['name'],
                        'suspension_reason' => $reason,
                        'server_url' => MailTemplateSupport::serverUrl($appUrl, (string) ($server['uuidShort'] ?? '')),
                    ]);
                } catch (\Exception $e) {
                    App::getInstance(true)->getLogger()->error('FeatherZeroTrust: Failed to send server suspended email: ' . $e->getMessage());
                }
            }

            App::getInstance(true)->getLogger()->warning("FeatherZeroTrust: Automatically suspended server {$serverUuid} ({$server['name']}) due to {$detectionsCount} detection(s)");

            return true;
        } catch (\Exception $e) {
            App::getInstance(true)->getLogger()->error("FeatherZeroTrust: Failed to auto-suspend server {$serverUuid}: " . $e->getMessage());

            return false;
        }
    }
}
