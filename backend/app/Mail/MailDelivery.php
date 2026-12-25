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
use App\Services\Notifications\ExternalNotifier;

/**
 * Lets admins stop the panel from sending selected types of email.
 *
 * Only switched-off types are stored, so types added later are sent by default.
 * Node alerts and new sign-in alerts are not listed: they have their own switches.
 */
final class MailDelivery
{
    public const SETTING_KEY = 'mail_disabled_types';

    public const SERVER_INACTIVE = 'server_inactive';

    /** Without these mails users cannot sign in or confirm an action, so they are always sent. */
    public const REQUIRED = ['forgot_password', 'verify_email', 'email_login_code', 'account_deletion_otp'];

    /** Mails that can be the only place where a user receives a password. */
    private const CONTAINS_PASSWORD = ['account_created', 'vm_created', 'vm_reinstall_completed'];

    /** Label and category of the server events in ExternalNotifier::EVENTS. */
    private const EVENTS = [
        'server_crashed' => ['Server crashed', 'server'],
        'backup_completed' => ['Backup completed', 'server'],
        'backup_failed' => ['Backup failed', 'server'],
        'file_transfer' => ['File transfer finished', 'server'],
        'resource_limit' => ['Server near a resource limit', 'server'],
        'server_bandwidth' => ['Server traffic quota', 'server'],
        'transfer_power' => ['Server not started after a transfer', 'server'],
        'storage_disconnected' => ['Backup storage disconnected', 'server'],
        'vds_down' => ['VDS went offline', 'vds'],
        'vds_high_cpu' => ['VDS high CPU usage', 'vds'],
        'vds_backup_failed' => ['VDS backup failed', 'vds'],
        'vds_bandwidth' => ['VDS traffic limit', 'vds'],
        'vds_expiring' => ['VDS expires soon', 'vds'],
        'webspace_install' => ['Web hosting install finished or failed', 'webspace'],
        'webspace_backup_completed' => ['Web hosting backup completed', 'webspace'],
        'webspace_backup_failed' => ['Web hosting backup failed', 'webspace'],
        'webspace_limit' => ['Web hosting near its limit', 'webspace'],
        'webspace_malware' => ['Malware found on web hosting', 'webspace'],
    ];

    /**
     * Every type of email an admin can see, keyed by type.
     *
     * @return array<string, array{key: string, label: string, description: string, category: string, required: bool, contains_password: bool}>
     */
    public static function types(): array
    {
        $types = [];
        foreach (array_keys(ExternalNotifier::EVENTS) as $event) {
            [$label, $category] = self::EVENTS[$event];
            $types[$event] = self::type($event, $label, '', $category);
        }
        $types[self::SERVER_INACTIVE] = self::type(
            self::SERVER_INACTIVE,
            'Server inactive',
            'Warns the owner before an unused server is suspended, archived or deleted.',
            'server'
        );
        foreach (MailTemplateCatalog::all() as $template) {
            $name = (string) $template['name'];
            $types[$name] = self::type($name, (string) $template['label'], (string) $template['description'], (string) $template['category']);
        }

        return $types;
    }

    /** Whether mails of this type may be sent. Unknown types (such as plugin templates) always are. */
    public static function isEnabled(string $type): bool
    {
        if (in_array($type, self::REQUIRED, true)) {
            return true;
        }

        return !in_array($type, self::disabled(), true);
    }

    /** @return list<string> */
    public static function disabled(): array
    {
        try {
            $raw = App::getInstance(true)->getConfig()->getSetting(self::SETTING_KEY, '');
        } catch (\Throwable) {
            return [];
        }

        return self::decode((string) $raw);
    }

    /** @return list<string> */
    public static function decode(string $raw): array
    {
        $decoded = $raw !== '' ? json_decode($raw, true) : null;

        return is_array($decoded)
            ? array_values(array_unique(array_diff(array_filter($decoded, 'is_string'), self::REQUIRED)))
            : [];
    }

    /**
     * Apply changes to a list of disabled types.
     *
     * @param list<string> $disabled
     * @param array<string, bool> $changes type => whether it is sent
     *
     * @return list<string>
     */
    public static function apply(array $disabled, array $changes): array
    {
        $off = array_fill_keys($disabled, true);
        foreach ($changes as $type => $enabled) {
            if ($enabled || in_array($type, self::REQUIRED, true)) {
                unset($off[$type]);
            } else {
                $off[$type] = true;
            }
        }
        ksort($off);

        return array_keys($off);
    }

    /** @param array<string, bool> $changes type => whether it is sent */
    public static function update(array $changes): bool
    {
        $disabled = self::apply(self::disabled(), $changes);

        return App::getInstance(true)->getConfig()->setSetting(self::SETTING_KEY, (string) json_encode($disabled));
    }

    /** @return list<array<string, mixed>> */
    public static function forDisplay(): array
    {
        $disabled = self::disabled();

        return array_values(array_map(
            static fn (array $type): array => $type + ['enabled' => !in_array($type['key'], $disabled, true)],
            self::types()
        ));
    }

    /** @return array{key: string, label: string, description: string, category: string, required: bool, contains_password: bool} */
    private static function type(string $key, string $label, string $description, string $category): array
    {
        return [
            'key' => $key,
            'label' => $label,
            'description' => $description,
            'category' => $category,
            'required' => in_array($key, self::REQUIRED, true),
            'contains_password' => in_array($key, self::CONTAINS_PASSWORD, true),
        ];
    }
}
