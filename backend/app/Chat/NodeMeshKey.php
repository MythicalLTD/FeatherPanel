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

namespace App\Chat;

use App\App;
use App\Services\FeatherProxy\Ipam;

/**
 * FeatherProxy settings of a node: whether it takes part in the mesh, its WireGuard key and how
 * other nodes reach it.
 */
class NodeMeshKey
{
    private static string $table = 'featherpanel_node_mesh_keys';

    public static function getTableName(): string
    {
        return self::$table;
    }

    public static function getByNodeId(int $nodeId): ?array
    {
        try {
            $stmt = Database::getPdoConnection()->prepare('SELECT * FROM ' . self::$table . ' WHERE node_id = :node_id LIMIT 1');
            $stmt->execute(['node_id' => $nodeId]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);

            return $row ? self::format($row) : null;
        } catch (\PDOException $e) {
            App::getInstance(true)->getLogger()->error('Failed to load node mesh key: ' . $e->getMessage());

            return null;
        }
    }

    /** @return list<array<string, mixed>> every node that has FeatherProxy settings, keyed in node order */
    public static function all(): array
    {
        try {
            $stmt = Database::getPdoConnection()->query('SELECT k.*, n.uuid AS node_uuid, n.name AS node_name, n.fqdn AS node_fqdn
                FROM ' . self::$table . ' k INNER JOIN featherpanel_nodes n ON n.id = k.node_id ORDER BY k.node_id ASC');

            return array_map([self::class, 'format'], $stmt ? $stmt->fetchAll(\PDO::FETCH_ASSOC) : []);
        } catch (\PDOException $e) {
            App::getInstance(true)->getLogger()->error('Failed to list node mesh keys: ' . $e->getMessage());

            return [];
        }
    }

    /**
     * Nodes that are part of the mesh right now: enabled and with a known public key.
     *
     * @return list<array<string, mixed>>
     */
    public static function active(): array
    {
        return array_values(array_filter(self::all(), static fn (array $k) => $k['enabled'] && $k['public_key'] !== null));
    }

    /** True when the node takes part in the mesh. */
    public static function isActive(int $nodeId): bool
    {
        $key = self::getByNodeId($nodeId);

        return $key !== null && $key['enabled'] && $key['public_key'] !== null;
    }

    /**
     * Create or update the settings of a node. Only the given fields change.
     *
     * @param array<string, mixed> $fields
     */
    public static function upsert(int $nodeId, array $fields): bool
    {
        $allowed = ['enabled', 'public_key', 'endpoint', 'relay', 'via_node_id', 'keepalive', 'agent_version', 'applied_revision', 'last_seen_at', 'last_error'];
        $fields = array_intersect_key($fields, array_flip($allowed));
        foreach (['enabled', 'relay'] as $bool) {
            if (array_key_exists($bool, $fields)) {
                $fields[$bool] = $fields[$bool] ? 1 : 0;
            }
        }
        try {
            $pdo = Database::getPdoConnection();
            if (self::getByNodeId($nodeId) === null) {
                $meshIp = Ipam::meshIpForNode($nodeId);
                if ($meshIp === null) {
                    return false;
                }
                $columns = array_merge(['node_id', 'mesh_ip'], array_keys($fields));
                $stmt = $pdo->prepare('INSERT INTO ' . self::$table . ' (' . implode(', ', $columns) . ') VALUES (:' . implode(', :', $columns) . ')');

                return $stmt->execute(array_merge(['node_id' => $nodeId, 'mesh_ip' => $meshIp], $fields));
            }
            if ($fields === []) {
                return true;
            }
            $set = implode(', ', array_map(static fn ($c) => $c . ' = :' . $c, array_keys($fields)));
            $stmt = $pdo->prepare('UPDATE ' . self::$table . ' SET ' . $set . ' WHERE node_id = :node_id');

            return $stmt->execute(array_merge($fields, ['node_id' => $nodeId]));
        } catch (\PDOException $e) {
            App::getInstance(true)->getLogger()->error('Failed to save node mesh key: ' . $e->getMessage());

            return false;
        }
    }

    public static function delete(int $nodeId): bool
    {
        try {
            $stmt = Database::getPdoConnection()->prepare('DELETE FROM ' . self::$table . ' WHERE node_id = :node_id');

            return $stmt->execute(['node_id' => $nodeId]);
        } catch (\PDOException $e) {
            App::getInstance(true)->getLogger()->error('Failed to delete node mesh key: ' . $e->getMessage());

            return false;
        }
    }

    /** @param array<string, mixed> $row */
    private static function format(array $row): array
    {
        return [
            'node_id' => (int) $row['node_id'],
            'node_uuid' => isset($row['node_uuid']) ? (string) $row['node_uuid'] : null,
            'node_name' => isset($row['node_name']) ? (string) $row['node_name'] : null,
            'node_fqdn' => isset($row['node_fqdn']) ? (string) $row['node_fqdn'] : null,
            'enabled' => (bool) $row['enabled'],
            'public_key' => $row['public_key'] !== null && $row['public_key'] !== '' ? (string) $row['public_key'] : null,
            'endpoint' => $row['endpoint'] !== null && $row['endpoint'] !== '' ? (string) $row['endpoint'] : null,
            'mesh_ip' => (string) $row['mesh_ip'],
            'relay' => (bool) $row['relay'],
            'via_node_id' => $row['via_node_id'] !== null ? (int) $row['via_node_id'] : null,
            'keepalive' => (int) $row['keepalive'],
            'agent_version' => $row['agent_version'] ?? null,
            'applied_revision' => (int) $row['applied_revision'],
            'last_seen_at' => $row['last_seen_at'] ?? null,
            'last_error' => $row['last_error'] ?? null,
            'updated_at' => $row['updated_at'] ?? null,
        ];
    }
}
