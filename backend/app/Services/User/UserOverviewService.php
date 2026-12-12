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
use App\Chat\UserSession;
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
     * Counter definitions: key => [FROM clause, user column, which user value to bind (id|uuid), optional extra
     * condition, optional node scope as [node type, node column]].
     *
     * @var array<string, array{0: string, 1: string, 2: string, 3?: string|null, 4?: array{0: string, 1: string}}>
     */
    private const COUNTERS = [
        'servers_owned' => ['featherpanel_servers t', 't.owner_id', 'id', null, ['wings', 't.node_id']],
        'servers_subuser' => [
            'featherpanel_server_subusers t INNER JOIN featherpanel_servers r ON r.id = t.server_id',
            't.user_id',
            'id',
            null,
            ['wings', 'r.node_id'],
        ],
        'vds_owned' => ['featherpanel_vm_instances t', 't.user_uuid', 'uuid', null, ['vm', 't.vm_node_id']],
        'vds_subuser' => [
            'featherpanel_vm_subusers t INNER JOIN featherpanel_vm_instances r ON r.id = t.vm_instance_id',
            't.user_id',
            'id',
            null,
            ['vm', 'r.vm_node_id'],
        ],
        'webspaces_owned' => ['featherpanel_webspaces t', 't.owner_id', 'id', null, ['web', 't.web_node_id']],
        'webspaces_subuser' => [
            'featherpanel_webspace_subusers t INNER JOIN featherpanel_webspaces r ON r.id = t.webspace_id',
            't.user_id',
            'id',
            null,
            ['web', 'r.web_node_id'],
        ],
        'ssh_keys' => ['featherpanel_user_ssh_keys t', 't.user_id', 'id', 't.deleted_at IS NULL'],
        'vds_ssh_keys' => ['featherpanel_vm_ssh_keys t', 't.user_id', 'id'],
        'api_keys' => ['featherpanel_apikeys_client t', 't.user_uuid', 'uuid'],
        'passkeys' => ['featherpanel_user_passkeys t', 't.user_uuid', 'uuid'],
        'sso_identities' => ['featherpanel_user_sso_identities t', 't.user_id', 'id'],
        'devices' => ['featherpanel_user_devices t', 't.user_uuid', 'uuid'],
        'tickets' => ['featherpanel_tickets t', 't.user_uuid', 'uuid'],
        'mails' => ['featherpanel_mail_queue t', 't.user_uuid', 'uuid', "t.deleted = 'false'"],
        'activities' => ['featherpanel_activity t', 't.user_uuid', 'uuid'],
        'notifications_unread' => ['featherpanel_user_notifications t', 't.user_id', 'id', 't.read_at IS NULL'],
        'push_subscriptions' => ['featherpanel_push_subscriptions t', 't.user_id', 'id'],
        'app_authorizations' => ['featherpanel_oauth2_api_authorizations t', 't.user_uuid', 'uuid', "t.status = 'approved'"],
        'storage_destinations' => ['featherpanel_user_storage_destinations t', 't.user_id', 'id', 't.deleted_at IS NULL'],
        'data_exports' => ['featherpanel_user_data_exports t', 't.user_uuid', 'uuid'],
        'command_snippets' => ['featherpanel_command_snippets t', 't.user_uuid', 'uuid'],
        'chat_conversations' => ['featherpanel_chatbot_conversations t', 't.user_uuid', 'uuid'],
    ];

    /**
     * @return list<string>
     */
    public static function counterKeys(): array
    {
        return array_keys(self::COUNTERS);
    }

    /**
     * Whether a counter definition binds the user by numeric id or uuid.
     */
    public static function counterBindType(string $key): ?string
    {
        if (!isset(self::COUNTERS[$key])) {
            return null;
        }

        return self::COUNTERS[$key][2];
    }

    /**
     * Build the overview for a user row (as returned by the User model).
     *
     * @param array<string, mixed> $user
     * @param array<string, list<int>|null> $nodeScopes Allowed node ids per node type (wings, vm, web) for the
     *                                                  admin asking; null (or a missing type) means every node
     * @param string $accountToken The user's account token, used to count the sessions that are still active
     *
     * @return array{counts: array<string, int>, identities: list<array<string, mixed>>, providers: array<string, mixed>}
     */
    public static function build(array $user, array $nodeScopes = [], string $accountToken = ''): array
    {
        $pdo = Database::getPdoConnection();
        $values = [
            'id' => (int) ($user['id'] ?? 0),
            'uuid' => (string) ($user['uuid'] ?? ''),
        ];

        $counts = [];
        foreach (self::COUNTERS as $key => $def) {
            $counts[$key] = self::count($pdo, $def, $values[$def[2]], $nodeScopes);
        }
        $counts['sessions'] = UserSession::countActive($values['id'], $accountToken);

        return [
            'counts' => $counts,
            'identities' => self::identities($pdo, $values['id']),
            'providers' => self::providers($user),
        ];
    }

    /**
     * @param array{0: string, 1: string, 2: string, 3?: string|null, 4?: array{0: string, 1: string}} $def
     * @param array<string, list<int>|null> $nodeScopes
     */
    private static function count(\PDO $pdo, array $def, int | string $value, array $nodeScopes): int
    {
        $sql = 'SELECT COUNT(*) FROM ' . $def[0] . ' WHERE ' . $def[1] . ' = :value';
        if (isset($def[3])) {
            $sql .= ' AND ' . $def[3];
        }
        if (isset($def[4])) {
            $allowed = $nodeScopes[$def[4][0]] ?? null;
            if ($allowed !== null) {
                $ids = array_values(array_unique(array_filter(array_map('intval', $allowed), static fn (int $id): bool => $id > 0)));
                if ($ids === []) {
                    return 0;
                }
                $sql .= ' AND ' . $def[4][1] . ' IN (' . implode(',', $ids) . ')';
            }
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
