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
 * L4 proxies (FeatherProxy): a TCP or UDP listener on a node that forwards to a server's private
 * address, optionally with a PROXY protocol v2 header so the backend sees the real client.
 */
class PrivateNetworkProxy
{
    private static string $table = 'featherpanel_private_network_proxies';

    /**
     * @param array<string, mixed> $data
     *
     * @return array{0: array<string, mixed>|null, 1: string|null}
     */
    public static function validate(array $data): array
    {
        $protocol = strtolower((string) ($data['protocol'] ?? 'tcp'));
        if (!in_array($protocol, ['tcp', 'udp'], true)) {
            return [null, 'Protocol must be tcp or udp'];
        }
        $listenIp = trim((string) ($data['listen_ip'] ?? '0.0.0.0'));
        if (filter_var($listenIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return [null, 'Listen address must be an IPv4 address'];
        }
        foreach (['node_id', 'network_id', 'server_id', 'listen_port', 'target_port'] as $field) {
            if (!is_numeric($data[$field] ?? null) || (int) $data[$field] < 1) {
                return [null, $field . ' is required'];
            }
        }
        foreach (['listen_port', 'target_port'] as $field) {
            if ((int) $data[$field] > 65535) {
                return [null, $field . ' must be between 1 and 65535'];
            }
        }

        return [[
            'node_id' => (int) $data['node_id'],
            'protocol' => $protocol,
            'listen_ip' => $listenIp,
            'listen_port' => (int) $data['listen_port'],
            'network_id' => (int) $data['network_id'],
            'server_id' => (int) $data['server_id'],
            'target_port' => (int) $data['target_port'],
            'proxy_protocol' => !empty($data['proxy_protocol']),
        ], null];
    }

    /** @return list<array<string, mixed>> */
    public static function all(): array
    {
        try {
            $stmt = Database::getPdoConnection()->query('SELECT p.*, n.name AS node_name, n.uuid AS node_uuid, s.name AS server_name, s.uuid AS server_uuid,
                    pn.name AS network_name, pn.slug AS network_slug
                FROM ' . self::$table . ' p
                INNER JOIN featherpanel_nodes n ON n.id = p.node_id
                INNER JOIN featherpanel_servers s ON s.id = p.server_id
                INNER JOIN featherpanel_private_networks pn ON pn.id = p.network_id
                ORDER BY p.id ASC');

            return array_map([self::class, 'format'], $stmt ? $stmt->fetchAll(\PDO::FETCH_ASSOC) : []);
        } catch (\PDOException $e) {
            App::getInstance(true)->getLogger()->error('Failed to list private network proxies: ' . $e->getMessage());

            return [];
        }
    }

    public static function getById(int $id): ?array
    {
        foreach (self::all() as $proxy) {
            if ($proxy['id'] === $id) {
                return $proxy;
            }
        }

        return null;
    }

    public static function listenTaken(int $nodeId, string $protocol, string $ip, int $port): bool
    {
        foreach (self::all() as $p) {
            $sameSocket = $p['node_id'] === $nodeId && $p['protocol'] === $protocol && $p['listen_port'] === $port;
            if ($sameSocket && ($p['listen_ip'] === $ip || $p['listen_ip'] === '0.0.0.0' || $ip === '0.0.0.0')) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, mixed> $fields validated fields */
    public static function create(array $fields): int | false
    {
        try {
            $pdo = Database::getPdoConnection();
            $stmt = $pdo->prepare('INSERT INTO ' . self::$table . ' (uuid, node_id, protocol, listen_ip, listen_port, network_id, server_id, target_port, proxy_protocol)
                VALUES (:uuid, :node_id, :protocol, :listen_ip, :listen_port, :network_id, :server_id, :target_port, :proxy_protocol)');
            $stmt->execute(array_merge($fields, ['uuid' => UUIDUtils::generateV4(), 'proxy_protocol' => (int) $fields['proxy_protocol']]));

            return (int) $pdo->lastInsertId();
        } catch (\PDOException $e) {
            App::getInstance(true)->getLogger()->error('Failed to create private network proxy: ' . $e->getMessage());

            return false;
        }
    }

    public static function delete(int $id): bool
    {
        try {
            $stmt = Database::getPdoConnection()->prepare('DELETE FROM ' . self::$table . ' WHERE id = :id');

            return $stmt->execute(['id' => $id]);
        } catch (\PDOException $e) {
            App::getInstance(true)->getLogger()->error('Failed to delete private network proxy: ' . $e->getMessage());

            return false;
        }
    }

    /** @param array<string, mixed> $row */
    private static function format(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'uuid' => (string) $row['uuid'],
            'node_id' => (int) $row['node_id'],
            'node_uuid' => (string) ($row['node_uuid'] ?? ''),
            'node_name' => (string) ($row['node_name'] ?? ''),
            'protocol' => (string) $row['protocol'],
            'listen_ip' => (string) $row['listen_ip'],
            'listen_port' => (int) $row['listen_port'],
            'network_id' => (int) $row['network_id'],
            'network_name' => (string) ($row['network_name'] ?? ''),
            'network_slug' => (string) ($row['network_slug'] ?? ''),
            'server_id' => (int) $row['server_id'],
            'server_uuid' => (string) ($row['server_uuid'] ?? ''),
            'server_name' => (string) ($row['server_name'] ?? ''),
            'target_port' => (int) $row['target_port'],
            'proxy_protocol' => (bool) $row['proxy_protocol'],
            'created_at' => $row['created_at'] ?? null,
        ];
    }
}
