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

namespace App\Mail;

use App\App;
use App\Chat\User;
use App\Config\ConfigInterface;
use App\Mail\templates\VmCreated;
use App\Mail\templates\VmDeleted;
use App\Mail\templates\VmReinstallCompleted;

/**
 * Sends the VDS lifecycle mail templates once a create, delete, or reinstall finishes.
 */
final class VmLifecycleMail
{
    /**
     * @param array<string, mixed> $instance
     * @param array<string, mixed> $extra
     */
    public static function send(string $template, array $instance, array $extra = []): void
    {
        $uuid = (string) ($instance['user_uuid'] ?? $extra['user_uuid'] ?? '');
        if ($uuid === '') {
            return;
        }

        try {
            $user = User::getUserByUuid($uuid);
            if (!$user || empty($user['email'])) {
                return;
            }

            $config = App::getInstance(true)->getConfig();
            $payload = [
                'email' => $user['email'],
                'app_name' => $config->getSetting(ConfigInterface::APP_NAME, 'WorkBestGames'),
                'app_url' => $config->getSetting(ConfigInterface::APP_URL, 'https://featherpanel.mythical.systems'),
                'first_name' => $user['first_name'] ?? '',
                'last_name' => $user['last_name'] ?? '',
                'username' => $user['username'] ?? '',
                'app_support_url' => $config->getSetting(ConfigInterface::APP_SUPPORT_URL, 'https://discord.mythical.systems'),
                'uuid' => $user['uuid'],
                'enabled' => $config->getSetting(ConfigInterface::SMTP_ENABLED, 'false'),
                'vm_hostname' => (string) ($instance['hostname'] ?? $extra['vm_hostname'] ?? 'VDS'),
                'vm_ip' => (string) ($extra['vm_ip'] ?? $instance['ip_address'] ?? ''),
                'vm_password' => (string) ($extra['vm_password'] ?? ''),
            ];

            match ($template) {
                'vm_created' => VmCreated::send($payload),
                'vm_deleted' => VmDeleted::send($payload),
                'vm_reinstall_completed' => VmReinstallCompleted::send($payload),
                default => null,
            };
        } catch (\Throwable $e) {
            App::getInstance(true)->getLogger()->error('Failed to send VDS ' . $template . ' email: ' . $e->getMessage());
        }
    }
}
