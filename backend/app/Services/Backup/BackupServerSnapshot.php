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

namespace App\Services\Backup;

use App\Chat\Node;
use App\Chat\User;
use App\Chat\Realm;
use App\Chat\Spell;
use App\Chat\Allocation;
use App\Chat\SpellVariable;
use App\Chat\ServerVariable;

/**
 * Small, versioned copy of a server's settings stored with each backup, so a new
 * server can be created from the backup later (also after the original server
 * was deleted). The full metadata pack under /.featherpanel-backup/ inside the
 * archive stays the human readable export; this copy is what the panel reads.
 */
class BackupServerSnapshot
{
    public const VERSION = 1;

    /** Upper bound for the stored JSON, so a huge startup line cannot bloat the table. */
    private const MAX_BYTES = 262144;

    /**
     * Build the snapshot for a server row.
     *
     * @param array<string, mixed> $server
     *
     * @return array<string, mixed>
     */
    public static function build(array $server): array
    {
        $serverId = (int) ($server['id'] ?? 0);
        $spell = !empty($server['spell_id']) ? Spell::getSpellById((int) $server['spell_id']) : null;
        $realm = !empty($server['realms_id']) ? Realm::getById((int) $server['realms_id']) : null;

        $variables = [];
        if ($serverId > 0) {
            foreach (ServerVariable::getServerVariablesWithDetails($serverId) as $row) {
                $env = (string) ($row['env_variable'] ?? '');
                if ($env === '') {
                    continue;
                }
                $variables[$env] = (string) ($row['variable_value'] ?? '');
            }
        }

        $allocations = [];
        $primaryId = (int) ($server['allocation_id'] ?? 0);
        if ($serverId > 0) {
            foreach (Allocation::getByServerId($serverId) as $row) {
                $allocations[] = [
                    'ip' => $row['ip'] ?? null,
                    'port' => isset($row['port']) ? (int) $row['port'] : null,
                    'is_primary' => (int) ($row['id'] ?? 0) === $primaryId,
                ];
            }
        }

        return [
            'version' => self::VERSION,
            'captured_at' => gmdate('c'),
            'server' => [
                'uuid' => $server['uuid'] ?? null,
                'name' => $server['name'] ?? null,
                'description' => $server['description'] ?? null,
                'owner_id' => isset($server['owner_id']) ? (int) $server['owner_id'] : null,
                'node_id' => isset($server['node_id']) ? (int) $server['node_id'] : null,
                'realms_id' => isset($server['realms_id']) ? (int) $server['realms_id'] : null,
                'spell_id' => isset($server['spell_id']) ? (int) $server['spell_id'] : null,
                'image' => $server['image'] ?? null,
                'startup' => $server['startup'] ?? null,
                'memory' => isset($server['memory']) ? (int) $server['memory'] : null,
                'swap' => isset($server['swap']) ? (int) $server['swap'] : null,
                'disk' => isset($server['disk']) ? (int) $server['disk'] : null,
                'io' => isset($server['io']) ? (int) $server['io'] : null,
                'cpu' => isset($server['cpu']) ? (int) $server['cpu'] : null,
                'threads' => isset($server['threads']) && $server['threads'] !== '' ? (string) $server['threads'] : null,
                'oom_disabled' => (bool) ($server['oom_disabled'] ?? false),
                'allocation_limit' => isset($server['allocation_limit']) ? (int) $server['allocation_limit'] : null,
                'database_limit' => isset($server['database_limit']) ? (int) $server['database_limit'] : null,
                'backup_limit' => isset($server['backup_limit']) ? (int) $server['backup_limit'] : null,
            ],
            'spell' => $spell ? [
                'id' => (int) $spell['id'],
                'uuid' => $spell['uuid'] ?? null,
                'name' => $spell['name'] ?? null,
            ] : null,
            'realm' => $realm ? [
                'id' => (int) $realm['id'],
                'name' => $realm['name'] ?? null,
            ] : null,
            'variables' => $variables,
            'allocations' => $allocations,
        ];
    }

    /**
     * Encode a snapshot for storage. Returns null when it cannot be stored.
     *
     * @param array<string, mixed> $snapshot
     */
    public static function encode(array $snapshot): ?string
    {
        $json = json_encode($snapshot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false || strlen($json) > self::MAX_BYTES) {
            return null;
        }

        return $json;
    }

    /**
     * Decode a stored snapshot. Anything unreadable or from an unknown version is null.
     *
     * @return array<string, mixed>|null
     */
    public static function decode(mixed $stored): ?array
    {
        if (!is_string($stored) || trim($stored) === '') {
            return null;
        }
        $data = json_decode($stored, true);
        if (!is_array($data) || !isset($data['server']) || !is_array($data['server'])) {
            return null;
        }
        $version = (int) ($data['version'] ?? 0);
        if ($version < 1 || $version > self::VERSION) {
            return null;
        }

        return $data;
    }

    /**
     * Turn a snapshot into the values the create-server wizard is filled with.
     * Spell, realm, owner and node are only proposed when they still exist; the
     * spell is matched by id first and then by its uuid. Variables are limited to
     * the ones the (matched) spell still defines.
     *
     * @param array<string, mixed> $snapshot
     *
     * @return array{prefill: array<string, mixed>, warnings: list<string>}
     */
    public static function toPrefill(array $snapshot): array
    {
        $s = is_array($snapshot['server'] ?? null) ? $snapshot['server'] : [];
        $warnings = [];

        $spell = null;
        if (!empty($s['spell_id'])) {
            $spell = Spell::getSpellById((int) $s['spell_id']);
        }
        $snapSpellUuid = is_array($snapshot['spell'] ?? null) ? (string) ($snapshot['spell']['uuid'] ?? '') : '';
        if ($spell !== null && $snapSpellUuid !== '' && !empty($spell['uuid']) && $spell['uuid'] !== $snapSpellUuid) {
            // Same id, different spell (deleted and re-created): prefer the uuid match.
            $byUuid = Spell::getSpellByUuid($snapSpellUuid);
            $spell = $byUuid ?? null;
        }
        if ($spell === null && $snapSpellUuid !== '') {
            $spell = Spell::getSpellByUuid($snapSpellUuid);
        }
        if ($spell === null) {
            $warnings[] = 'spell_missing';
        }

        $realmId = null;
        if ($spell !== null && !empty($spell['realm_id'])) {
            $realmId = (int) $spell['realm_id'];
        } elseif (!empty($s['realms_id']) && Realm::getById((int) $s['realms_id']) !== null) {
            $realmId = (int) $s['realms_id'];
        }

        $variables = [];
        $snapVars = is_array($snapshot['variables'] ?? null) ? $snapshot['variables'] : [];
        if ($spell !== null) {
            $known = [];
            foreach (SpellVariable::getVariablesBySpellId((int) $spell['id']) as $sv) {
                $env = (string) ($sv['env_variable'] ?? '');
                if ($env === '') {
                    continue;
                }
                $known[$env] = true;
                $variables[$env] = array_key_exists($env, $snapVars) ? (string) $snapVars[$env] : (string) ($sv['default_value'] ?? '');
            }
            foreach (array_keys($snapVars) as $env) {
                if (!isset($known[$env])) {
                    $warnings[] = 'variable_dropped:' . $env;
                }
            }
        }

        $ownerId = !empty($s['owner_id']) && User::getUserById((int) $s['owner_id']) ? (int) $s['owner_id'] : null;
        if (!empty($s['owner_id']) && $ownerId === null) {
            $warnings[] = 'owner_missing';
        }
        $nodeId = !empty($s['node_id']) && Node::getNodeById((int) $s['node_id']) ? (int) $s['node_id'] : null;

        $primaryPort = null;
        foreach ((array) ($snapshot['allocations'] ?? []) as $a) {
            if (is_array($a) && !empty($a['is_primary']) && isset($a['port'])) {
                $primaryPort = (int) $a['port'];
                break;
            }
        }

        return [
            'prefill' => [
                'name' => (string) ($s['name'] ?? ''),
                'description' => $s['description'] ?? null,
                'owner_id' => $ownerId,
                'node_id' => $nodeId,
                'realms_id' => $realmId,
                'spell_id' => $spell !== null ? (int) $spell['id'] : null,
                'spell_name' => $spell['name'] ?? (is_array($snapshot['spell'] ?? null) ? ($snapshot['spell']['name'] ?? null) : null),
                'image' => $s['image'] ?? null,
                'startup' => $s['startup'] ?? null,
                'memory' => $s['memory'] ?? null,
                'swap' => $s['swap'] ?? null,
                'disk' => $s['disk'] ?? null,
                'io' => $s['io'] ?? null,
                'cpu' => $s['cpu'] ?? null,
                'threads' => $s['threads'] ?? null,
                'oom_killer' => !((bool) ($s['oom_disabled'] ?? false)),
                'allocation_limit' => $s['allocation_limit'] ?? null,
                'database_limit' => $s['database_limit'] ?? null,
                'backup_limit' => $s['backup_limit'] ?? null,
                'variables' => (object) $variables,
                'primary_port' => $primaryPort,
            ],
            'warnings' => $warnings,
        ];
    }
}
