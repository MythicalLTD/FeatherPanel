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
use App\Helpers\UUIDUtils;

/**
 * Host devices (such as /dev/net/tun) that can be passed through to server
 * containers on the nodes they are enabled on.
 */
class Device
{
    public const MAX_PER_SERVER = 32;

    /** Common devices offered as presets in the admin area. */
    public const PRESETS = [
        ['name' => 'TUN', 'host_path' => '/dev/net/tun', 'container_path' => '/dev/net/tun', 'permissions' => 'rwm'],
        ['name' => 'FUSE', 'host_path' => '/dev/fuse', 'container_path' => '/dev/fuse', 'permissions' => 'rwm'],
        ['name' => 'DRI', 'host_path' => '/dev/dri', 'container_path' => '/dev/dri', 'permissions' => 'rwm'],
    ];

    private static string $table = 'featherpanel_devices';

    private static string $nodesTable = 'featherpanel_device_nodes';

    private static string $serversTable = 'featherpanel_server_devices';

    /**
     * A device path must be a clean absolute path under /dev, without separators
     * that Docker gives a meaning to.
     */
    public static function isValidDevicePath(string $path): bool
    {
        if ($path === '' || strlen($path) > 255 || !str_starts_with($path, '/dev/')) {
            return false;
        }
        if (preg_match('/[\x00-\x20\x7f:,\\\\]/', $path)) {
            return false;
        }
        foreach (explode('/', substr($path, 5)) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return false;
            }
        }

        return true;
    }

    /** Canonical rwm form of a permission string, or null when it is not valid. Empty means rwm. */
    public static function normalizePermissions(string $permissions): ?string
    {
        $permissions = strtolower(trim($permissions));
        if ($permissions === '') {
            return 'rwm';
        }
        if (preg_match('/[^rwm]/', $permissions)) {
            return null;
        }
        $out = '';
        foreach (['r', 'w', 'm'] as $flag) {
            if (str_contains($permissions, $flag)) {
                $out .= $flag;
            }
        }

        return $out;
    }

    /**
     * Validates device fields (all present in $data) and returns them normalized.
     *
     * @return array{0: array<string, mixed>|null, 1: string|null} [data, error]
     */
    public static function validate(array $data, bool $partial = false): array
    {
        $out = [];
        if (!$partial || array_key_exists('name', $data)) {
            $name = is_string($data['name'] ?? null) ? trim($data['name']) : '';
            if ($name === '' || mb_strlen($name) > 191) {
                return [null, 'name is required and must be at most 191 characters'];
            }
            $out['name'] = $name;
        }
        if (array_key_exists('description', $data)) {
            if ($data['description'] !== null && !is_string($data['description'])) {
                return [null, 'description must be a string'];
            }
            $out['description'] = $data['description'] === null || trim($data['description']) === '' ? null : mb_substr(trim($data['description']), 0, 2000);
        }
        if (!$partial || array_key_exists('host_path', $data)) {
            $host = is_string($data['host_path'] ?? null) ? trim($data['host_path']) : '';
            if (!self::isValidDevicePath($host)) {
                return [null, 'host_path must be a clean absolute path under /dev/'];
            }
            $out['host_path'] = $host;
        }
        if (array_key_exists('container_path', $data) || !$partial) {
            $container = is_string($data['container_path'] ?? null) ? trim($data['container_path']) : '';
            if ($container === '') {
                $container = $out['host_path'] ?? '';
            }
            if ($container !== '' && !self::isValidDevicePath($container)) {
                return [null, 'container_path must be a clean absolute path under /dev/'];
            }
            if ($container !== '') {
                $out['container_path'] = $container;
            }
        }
        if (!$partial || array_key_exists('permissions', $data)) {
            $perm = self::normalizePermissions(is_string($data['permissions'] ?? null) ? $data['permissions'] : '');
            if ($perm === null) {
                return [null, 'permissions may only contain r, w and m'];
            }
            $out['permissions'] = $perm;
        }
        if (array_key_exists('user_attachable', $data)) {
            if (!is_bool($data['user_attachable']) && !in_array($data['user_attachable'], [0, 1, '0', '1'], true)) {
                return [null, 'user_attachable must be a boolean'];
            }
            $out['user_attachable'] = (int) (bool) $data['user_attachable'];
        } elseif (!$partial) {
            $out['user_attachable'] = 0;
        }

        return [$out, null];
    }

    public static function getById(int $id): ?array
    {
        $stmt = Database::getPdoConnection()->prepare('SELECT * FROM ' . self::$table . ' WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row ? self::format($row) : null;
    }

    public static function getByName(string $name): ?array
    {
        $stmt = Database::getPdoConnection()->prepare('SELECT * FROM ' . self::$table . ' WHERE name = :name');
        $stmt->execute(['name' => $name]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row ? self::format($row) : null;
    }

    /**
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public static function search(int $page = 1, int $limit = 25, string $search = ''): array
    {
        $page = max(1, $page);
        $limit = max(1, min(100, $limit));
        $pdo = Database::getPdoConnection();
        $where = '';
        $params = [];
        if ($search !== '') {
            $where = ' WHERE name LIKE :s OR host_path LIKE :s2 OR description LIKE :s3';
            $params = ['s' => '%' . $search . '%', 's2' => '%' . $search . '%', 's3' => '%' . $search . '%'];
        }
        $count = $pdo->prepare('SELECT COUNT(*) FROM ' . self::$table . $where);
        $count->execute($params);
        $stmt = $pdo->prepare('SELECT * FROM ' . self::$table . $where . ' ORDER BY name ASC LIMIT ' . $limit . ' OFFSET ' . (($page - 1) * $limit));
        $stmt->execute($params);
        $items = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $device = self::format($row);
            $device['node_ids'] = self::getNodeIds($device['id']);
            $device['server_count'] = self::countServers($device['id']);
            $items[] = $device;
        }

        return ['items' => $items, 'total' => (int) $count->fetchColumn()];
    }

    /** @param array<string, mixed> $data validated fields */
    public static function create(array $data): int | false
    {
        try {
            $pdo = Database::getPdoConnection();
            $stmt = $pdo->prepare('INSERT INTO ' . self::$table . ' (uuid, name, description, host_path, container_path, permissions, user_attachable)
                VALUES (:uuid, :name, :description, :host_path, :container_path, :permissions, :user_attachable)');
            $stmt->execute([
                'uuid' => UUIDUtils::generateV4(),
                'name' => $data['name'],
                'description' => $data['description'] ?? null,
                'host_path' => $data['host_path'],
                'container_path' => $data['container_path'] ?? $data['host_path'],
                'permissions' => $data['permissions'] ?? 'rwm',
                'user_attachable' => (int) ($data['user_attachable'] ?? 0),
            ]);

            return (int) $pdo->lastInsertId();
        } catch (\PDOException $e) {
            App::getInstance(true)->getLogger()->error('Failed to create device: ' . $e->getMessage());

            return false;
        }
    }

    /** @param array<string, mixed> $data validated fields */
    public static function update(int $id, array $data): bool
    {
        $allowed = ['name', 'description', 'host_path', 'container_path', 'permissions', 'user_attachable'];
        $data = array_intersect_key($data, array_flip($allowed));
        if ($data === []) {
            return true;
        }
        try {
            $set = implode(', ', array_map(static fn ($f) => "`$f` = :$f", array_keys($data)));
            $stmt = Database::getPdoConnection()->prepare('UPDATE ' . self::$table . ' SET ' . $set . ' WHERE id = :id');
            $data['id'] = $id;

            return $stmt->execute($data);
        } catch (\PDOException $e) {
            App::getInstance(true)->getLogger()->error('Failed to update device: ' . $e->getMessage());

            return false;
        }
    }

    public static function delete(int $id): bool
    {
        $stmt = Database::getPdoConnection()->prepare('DELETE FROM ' . self::$table . ' WHERE id = :id');

        return $stmt->execute(['id' => $id]) && $stmt->rowCount() > 0;
    }

    /** @return int[] */
    public static function getNodeIds(int $deviceId): array
    {
        $stmt = Database::getPdoConnection()->prepare('SELECT node_id FROM ' . self::$nodesTable . ' WHERE device_id = :id ORDER BY node_id');
        $stmt->execute(['id' => $deviceId]);

        return array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * Replaces the nodes a device is enabled on. Servers on nodes that are removed
     * lose the device.
     *
     * @param int[] $nodeIds
     */
    public static function setNodeIds(int $deviceId, array $nodeIds): bool
    {
        $nodeIds = array_values(array_unique(array_filter(array_map('intval', $nodeIds), static fn ($id) => $id > 0)));
        $pdo = Database::getPdoConnection();
        try {
            $pdo->beginTransaction();
            $pdo->prepare('DELETE FROM ' . self::$nodesTable . ' WHERE device_id = :id')->execute(['id' => $deviceId]);
            $ins = $pdo->prepare('INSERT INTO ' . self::$nodesTable . ' (device_id, node_id) VALUES (:d, :n)');
            foreach ($nodeIds as $nodeId) {
                $ins->execute(['d' => $deviceId, 'n' => $nodeId]);
            }
            if ($nodeIds === []) {
                $pdo->prepare('DELETE FROM ' . self::$serversTable . ' WHERE device_id = :id')->execute(['id' => $deviceId]);
            } else {
                $in = implode(',', $nodeIds);
                $pdo->prepare('DELETE sd FROM ' . self::$serversTable . ' sd JOIN featherpanel_servers s ON s.id = sd.server_id
                    WHERE sd.device_id = :id AND s.node_id NOT IN (' . $in . ')')->execute(['id' => $deviceId]);
            }
            $pdo->commit();

            return true;
        } catch (\PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            App::getInstance(true)->getLogger()->error('Failed to set device nodes: ' . $e->getMessage());

            return false;
        }
    }

    public static function appliesToNode(int $deviceId, int $nodeId): bool
    {
        $stmt = Database::getPdoConnection()->prepare('SELECT 1 FROM ' . self::$nodesTable . ' WHERE device_id = :d AND node_id = :n');
        $stmt->execute(['d' => $deviceId, 'n' => $nodeId]);

        return (bool) $stmt->fetchColumn();
    }

    public static function countServers(int $deviceId): int
    {
        $stmt = Database::getPdoConnection()->prepare('SELECT COUNT(*) FROM ' . self::$serversTable . ' WHERE device_id = :id');
        $stmt->execute(['id' => $deviceId]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Servers the device is attached to.
     *
     * @return array<int, array{id: int, uuid: string, uuidShort: string, name: string, node_id: int}>
     */
    public static function getServers(int $deviceId): array
    {
        $stmt = Database::getPdoConnection()->prepare('SELECT s.id, s.uuid, s.uuidShort, s.name, s.node_id FROM ' . self::$serversTable . ' sd
            JOIN featherpanel_servers s ON s.id = sd.server_id WHERE sd.device_id = :id ORDER BY s.name');
        $stmt->execute(['id' => $deviceId]);

        return array_map(static fn ($r) => [
            'id' => (int) $r['id'],
            'uuid' => (string) $r['uuid'],
            'uuidShort' => (string) $r['uuidShort'],
            'name' => (string) $r['name'],
            'node_id' => (int) $r['node_id'],
        ], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    public static function isAttached(int $serverId, int $deviceId): bool
    {
        $stmt = Database::getPdoConnection()->prepare('SELECT 1 FROM ' . self::$serversTable . ' WHERE server_id = :s AND device_id = :d');
        $stmt->execute(['s' => $serverId, 'd' => $deviceId]);

        return (bool) $stmt->fetchColumn();
    }

    public static function countAttached(int $serverId): int
    {
        $stmt = Database::getPdoConnection()->prepare('SELECT COUNT(*) FROM ' . self::$serversTable . ' WHERE server_id = :s');
        $stmt->execute(['s' => $serverId]);

        return (int) $stmt->fetchColumn();
    }

    public static function attach(int $serverId, int $deviceId): bool
    {
        $stmt = Database::getPdoConnection()->prepare('INSERT IGNORE INTO ' . self::$serversTable . ' (server_id, device_id) VALUES (:s, :d)');

        return $stmt->execute(['s' => $serverId, 'd' => $deviceId]);
    }

    public static function detach(int $serverId, int $deviceId): bool
    {
        $stmt = Database::getPdoConnection()->prepare('DELETE FROM ' . self::$serversTable . ' WHERE server_id = :s AND device_id = :d');

        return $stmt->execute(['s' => $serverId, 'd' => $deviceId]);
    }

    /**
     * Devices that can be used by a server on a node, with whether each one is attached.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function getForServer(int $serverId, int $nodeId): array
    {
        $stmt = Database::getPdoConnection()->prepare('SELECT d.*, (sd.id IS NOT NULL) AS attached FROM ' . self::$table . ' d
            LEFT JOIN ' . self::$nodesTable . ' dn ON dn.device_id = d.id AND dn.node_id = :n
            LEFT JOIN ' . self::$serversTable . ' sd ON sd.device_id = d.id AND sd.server_id = :s
            WHERE dn.node_id IS NOT NULL OR sd.id IS NOT NULL
            ORDER BY d.name');
        $stmt->execute(['n' => $nodeId, 's' => $serverId]);
        $out = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $device = self::format($row);
            $device['attached'] = (bool) (int) $row['attached'];
            $out[] = $device;
        }

        return $out;
    }

    /**
     * Devices for the Wings server configuration: attached to the server and enabled on its node.
     *
     * @return array<int, array{host_path: string, container_path: string, permissions: string}>
     */
    public static function getWingsDevicesForServer(int $serverId, int $nodeId): array
    {
        try {
            $stmt = Database::getPdoConnection()->prepare('SELECT d.host_path, d.container_path, d.permissions FROM ' . self::$serversTable . ' sd
                JOIN ' . self::$table . ' d ON d.id = sd.device_id
                JOIN ' . self::$nodesTable . ' dn ON dn.device_id = d.id AND dn.node_id = :n
                WHERE sd.server_id = :s ORDER BY d.id LIMIT ' . self::MAX_PER_SERVER);
            $stmt->execute(['s' => $serverId, 'n' => $nodeId]);
        } catch (\PDOException $e) {
            // Before the devices migration ran: no devices.
            return [];
        }
        $out = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $perm = self::normalizePermissions((string) $row['permissions']);
            if ($perm === null || !self::isValidDevicePath((string) $row['host_path']) || !self::isValidDevicePath((string) $row['container_path'])) {
                continue;
            }
            $out[] = ['host_path' => (string) $row['host_path'], 'container_path' => (string) $row['container_path'], 'permissions' => $perm];
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private static function format(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'uuid' => (string) $row['uuid'],
            'name' => (string) $row['name'],
            'description' => $row['description'] ?? null,
            'host_path' => (string) $row['host_path'],
            'container_path' => (string) $row['container_path'],
            'permissions' => (string) $row['permissions'],
            'user_attachable' => (bool) (int) $row['user_attachable'],
            'created_at' => $row['created_at'] ?? null,
            'updated_at' => $row['updated_at'] ?? null,
        ];
    }
}
