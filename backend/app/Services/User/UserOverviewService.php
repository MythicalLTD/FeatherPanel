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

namespace App\Services\User;

use App\Chat\Database;
use App\Chat\LdapProvider;
use App\Chat\OidcProvider;
use App\Helpers\TimeHelper;

/**
 * Read-only summary of everything linked to a user account, for the admin user page.
 *
 * Only counts and non-secret display fields are returned: no credentials, keys, tokens or key material.
 */
class UserOverviewService
{
    /**
     * Counter definitions: key => [table, column, which user value to bind (id|uuid), optional extra condition].
     *
     * @var array<string, array{0: string, 1: string, 2: string, 3?: string}>
     */
    private const COUNTERS = [
        'servers_owned' => ['featherpanel_servers', 'owner_id', 'id'],
        'servers_subuser' => ['featherpanel_server_subusers', 'user_id', 'id'],
        'vds_owned' => ['featherpanel_vm_instances', 'user_uuid', 'uuid'],
        'vds_subuser' => ['featherpanel_vm_subusers', 'user_id', 'id'],
        'webspaces_owned' => ['featherpanel_webspaces', 'owner_id', 'id'],
        'webspaces_subuser' => ['featherpanel_webspace_subusers', 'user_id', 'id'],
        'ssh_keys' => ['featherpanel_user_ssh_keys', 'user_id', 'id', 'deleted_at IS NULL'],
        'vds_ssh_keys' => ['featherpanel_vm_ssh_keys', 'user_id', 'id'],
        'api_keys' => ['featherpanel_apikeys_client', 'user_uuid', 'uuid'],
        'passkeys' => ['featherpanel_user_passkeys', 'user_uuid', 'uuid'],
        'sso_identities' => ['featherpanel_user_sso_identities', 'user_id', 'id'],
        'sessions' => ['featherpanel_user_sessions', 'user_id', 'id', 'revoked_at IS NULL'],
        'devices' => ['featherpanel_user_devices', 'user_uuid', 'uuid'],
        'tickets' => ['featherpanel_tickets', 'user_uuid', 'uuid'],
        'mails' => ['featherpanel_mail_queue', 'user_uuid', 'uuid', "deleted = 'false'"],
        'activities' => ['featherpanel_activity', 'user_uuid', 'uuid'],
        'notifications_unread' => ['featherpanel_user_notifications', 'user_id', 'id', 'read_at IS NULL'],
        'push_subscriptions' => ['featherpanel_push_subscriptions', 'user_id', 'id'],
        'app_authorizations' => ['featherpanel_oauth2_api_authorizations', 'user_uuid', 'uuid', "status = 'approved'"],
        'storage_destinations' => ['featherpanel_user_storage_destinations', 'user_id', 'id', 'deleted_at IS NULL'],
        'data_exports' => ['featherpanel_user_data_exports', 'user_uuid', 'uuid'],
        'command_snippets' => ['featherpanel_command_snippets', 'user_uuid', 'uuid'],
        'chat_conversations' => ['featherpanel_chatbot_conversations', 'user_uuid', 'uuid'],
    ];

    /**
     * Build the overview for a user row (as returned by the User model).
     *
     * @param array<string, mixed> $user
     *
     * @return array{counts: array<string, int>, identities: list<array<string, mixed>>, providers: array<string, mixed>}
     */
    public static function build(array $user): array
    {
        $pdo = Database::getPdoConnection();
        $values = [
            'id' => (int) ($user['id'] ?? 0),
            'uuid' => (string) ($user['uuid'] ?? ''),
        ];

        $counts = [];
        foreach (self::COUNTERS as $key => $def) {
            $counts[$key] = self::count($pdo, $def, $values[$def[2]]);
        }

        return [
            'counts' => $counts,
            'identities' => self::identities($pdo, $values['id']),
            'providers' => self::providers($user),
        ];
    }

    /**
     * @param array{0: string, 1: string, 2: string, 3?: string} $def
     */
    private static function count(\PDO $pdo, array $def, int | string $value): int
    {
        $sql = 'SELECT COUNT(*) FROM ' . $def[0] . ' WHERE ' . $def[1] . ' = :value';
        if (isset($def[3])) {
            $sql .= ' AND ' . $def[3];
        }

        try {
            $stmt = $pdo->prepare($sql);
            $stmt->execute(['value' => $value]);

            return (int) $stmt->fetchColumn();
        } catch (\PDOException) {
            // A missing optional table or column must never break the user page.
            return 0;
        }
    }

    /**
     * Linked single sign-on identities: provider and email only.
     *
     * @return list<array<string, mixed>>
     */
    private static function identities(\PDO $pdo, int $userId): array
    {
        try {
            $stmt = $pdo->prepare(
                'SELECT provider, email, last_login_at, created_at FROM featherpanel_user_sso_identities'
                . ' WHERE user_id = :user_id ORDER BY created_at ASC LIMIT 20'
            );
            $stmt->execute(['user_id' => $userId]);

            return array_values(TimeHelper::normaliseRows($stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [], ['last_login_at']));
        } catch (\PDOException) {
            return [];
        }
    }

    /**
     * Resolve the display names of the OIDC / LDAP providers the account is linked to.
     *
     * @param array<string, mixed> $user
     *
     * @return array{oidc: array{uuid: string, name: string|null}|null, ldap: array{uuid: string, name: string|null}|null}
     */
    private static function providers(array $user): array
    {
        $oidc = null;
        $oidcId = trim((string) ($user['oidc_provider'] ?? ''));
        if ($oidcId !== '') {
            $provider = OidcProvider::getProviderByUuid($oidcId);
            $oidc = ['uuid' => $oidcId, 'name' => $provider['name'] ?? null];
        }

        $ldap = null;
        $ldapId = trim((string) ($user['ldap_provider_uuid'] ?? ''));
        if ($ldapId !== '') {
            $provider = LdapProvider::getProviderByUuid($ldapId);
            $ldap = ['uuid' => $ldapId, 'name' => $provider['name'] ?? null];
        }

        return ['oidc' => $oidc, 'ldap' => $ldap];
    }
}
