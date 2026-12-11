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

/**
 * Daily network traffic per game server, as counted by FeatherWings. One row per
 * server, UTC day and reporting node (a transferred server has rows on both
 * nodes for the day of the move). Rows stay after a server is deleted so node
 * and panel totals stay correct, and are pruned after RETENTION_DAYS.
 */
class ServerBandwidth
{
    public const RETENTION_DAYS = 400;

    private static string $table = 'featherpanel_server_bandwidth';
    private static string $alerts = 'featherpanel_server_bandwidth_alerts';

    /**
     * Store the daily totals reported by a node. Wings reports the full total of
     * each day, so a row only ever grows.
     *
     * @param array<int, array{server_id: int, day: string, rx_bytes: int, tx_bytes: int}> $rows
     */
    public static function record(int $nodeId, array $rows): int
    {
        $rows = array_values(array_filter($rows, static fn (array $r): bool => (int) $r['server_id'] > 0 && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $r['day']) === 1));
        if ($rows === [] || $nodeId <= 0) {
            return 0;
        }
        try {
            $pdo = Database::getPdoConnection();
        } catch (\PDOException $e) {
            App::getInstance(true)->getLogger()->error('Failed to record server bandwidth: ' . $e->getMessage());

            return 0;
        }
        // All chunks or none, so a failed batch is asked for again in full on the next run.
        $ownsTransaction = !$pdo->inTransaction();
        try {
            if ($ownsTransaction) {
                $pdo->beginTransaction();
            }
            $stored = 0;
            foreach (array_chunk($rows, 500) as $chunk) {
                $values = [];
                $params = [];
                foreach ($chunk as $i => $r) {
                    $values[] = "(:s{$i}, :n{$i}, :d{$i}, :rx{$i}, :tx{$i})";
                    $params["s{$i}"] = (int) $r['server_id'];
                    $params["n{$i}"] = $nodeId;
                    $params["d{$i}"] = (string) $r['day'];
                    $params["rx{$i}"] = max(0, (int) $r['rx_bytes']);
                    $params["tx{$i}"] = max(0, (int) $r['tx_bytes']);
                }
                $stmt = $pdo->prepare(
                    'INSERT INTO ' . self::$table . ' (server_id, node_id, day, rx_bytes, tx_bytes) VALUES ' . implode(', ', $values)
                    . ' ON DUPLICATE KEY UPDATE rx_bytes = GREATEST(rx_bytes, VALUES(rx_bytes)), tx_bytes = GREATEST(tx_bytes, VALUES(tx_bytes))'
                );
                $stmt->execute($params);
                $stored += count($chunk);
            }
            if ($ownsTransaction) {
                $pdo->commit();
            }

            return $stored;
        } catch (\PDOException $e) {
            if ($ownsTransaction) {
                try {
                    $pdo->rollBack();
                } catch (\PDOException) {
                    // No transaction is left to roll back.
                }
            }
            App::getInstance(true)->getLogger()->error('Failed to record server bandwidth: ' . $e->getMessage());

            return 0;
        }
    }

    /** Newest day stored for a node, or null when it has none. */
    public static function latestDay(int $nodeId): ?string
    {
        try {
            $stmt = Database::getPdoConnection()->prepare('SELECT MAX(day) FROM ' . self::$table . ' WHERE node_id = :n');
            $stmt->execute(['n' => $nodeId]);
            $day = $stmt->fetchColumn();

            return is_string($day) && $day !== '' ? $day : null;
        } catch (\PDOException $e) {
            return null;
        }
    }

    /**
     * Traffic per day of one server from a UTC day on, oldest first. Days without traffic are left out.
     *
     * @return array<int, array{date: string, rx_bytes: int, tx_bytes: int}>
     */
    public static function daily(int $serverId, string $fromDay): array
    {
        return self::select(
            'SELECT day, SUM(rx_bytes) AS rx, SUM(tx_bytes) AS tx FROM ' . self::$table . ' WHERE server_id = :s AND day >= :f GROUP BY day ORDER BY day ASC',
            ['s' => $serverId, 'f' => $fromDay],
        );
    }

    /**
     * Traffic per day of every server, or of one node's servers, oldest first.
     *
     * @return array<int, array{date: string, rx_bytes: int, tx_bytes: int}>
     */
    public static function overallDaily(string $fromDay, ?int $nodeId = null, ?array $allowedNodeIds = null): array
    {
        $sql = 'SELECT day, SUM(rx_bytes) AS rx, SUM(tx_bytes) AS tx FROM ' . self::$table . ' WHERE day >= :f';
        $params = ['f' => $fromDay];
        if ($nodeId !== null) {
            $sql .= ' AND node_id = :n';
            $params['n'] = $nodeId;
        }
        $sql .= self::nodeFilter('node_id', $allowedNodeIds, $params);

        return self::select($sql . ' GROUP BY day ORDER BY day ASC', $params);
    }

    /**
     * Total traffic of a set of servers from a UTC day on.
     *
     * @param int[] $serverIds
     *
     * @return array<int, array{rx_bytes: int, tx_bytes: int}> keyed by server id
     */
    public static function totals(array $serverIds, string $fromDay): array
    {
        $serverIds = array_values(array_unique(array_filter(array_map('intval', $serverIds), static fn (int $id): bool => $id > 0)));
        if ($serverIds === []) {
            return [];
        }
        try {
            $out = [];
            foreach (array_chunk($serverIds, 500) as $chunk) {
                $placeholders = implode(', ', array_fill(0, count($chunk), '?'));
                $stmt = Database::getPdoConnection()->prepare(
                    'SELECT server_id, SUM(rx_bytes) AS rx, SUM(tx_bytes) AS tx FROM ' . self::$table
                    . ' WHERE server_id IN (' . $placeholders . ') AND day >= ? GROUP BY server_id'
                );
                $stmt->execute([...$chunk, $fromDay]);
                foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                    $out[(int) $row['server_id']] = ['rx_bytes' => (int) $row['rx'], 'tx_bytes' => (int) $row['tx']];
                }
            }

            return $out;
        } catch (\PDOException $e) {
            App::getInstance(true)->getLogger()->error('Failed to read server bandwidth: ' . $e->getMessage());

            return [];
        }
    }

    /**
     * Traffic per node from a UTC day on, busiest first.
     *
     * @return array<int, array{node_id: int, node_name: string|null, rx_bytes: int, tx_bytes: int}>
     */
    public static function perNode(string $fromDay, ?array $allowedNodeIds = null): array
    {
        $params = ['f' => $fromDay];
        $filter = self::nodeFilter('b.node_id', $allowedNodeIds, $params);
        try {
            $stmt = Database::getPdoConnection()->prepare(
                'SELECT b.node_id, n.name AS node_name, SUM(b.rx_bytes) AS rx, SUM(b.tx_bytes) AS tx FROM ' . self::$table . ' b'
                . ' LEFT JOIN featherpanel_nodes n ON n.id = b.node_id WHERE b.day >= :f' . $filter . ' GROUP BY b.node_id, n.name ORDER BY (SUM(b.rx_bytes) + SUM(b.tx_bytes)) DESC'
            );
            $stmt->execute($params);

            return array_map(static fn (array $r): array => [
                'node_id' => (int) $r['node_id'],
                'node_name' => $r['node_name'] !== null ? (string) $r['node_name'] : null,
                'rx_bytes' => (int) $r['rx'],
                'tx_bytes' => (int) $r['tx'],
            ], $stmt->fetchAll(\PDO::FETCH_ASSOC));
        } catch (\PDOException $e) {
            App::getInstance(true)->getLogger()->error('Failed to read node bandwidth: ' . $e->getMessage());

            return [];
        }
    }

    /**
     * The servers with the most traffic from a UTC day on. Deleted servers, and servers
     * now on a node outside $allowedNodeIds, have no name.
     *
     * @return array<int, array{server_id: int, uuid_short: string|null, name: string|null, node_id: int|null, hidden: bool, rx_bytes: int, tx_bytes: int}>
     */
    public static function topServers(string $fromDay, int $limit = 10, ?int $nodeId = null, ?array $allowedNodeIds = null): array
    {
        $limit = max(1, min(100, $limit));
        $where = 'b.day >= :f';
        $params = ['f' => $fromDay];
        if ($nodeId !== null) {
            $where .= ' AND b.node_id = :n';
            $params['n'] = $nodeId;
        }
        $where .= self::nodeFilter('b.node_id', $allowedNodeIds, $params);
        try {
            $stmt = Database::getPdoConnection()->prepare(
                'SELECT b.server_id, s.uuidShort AS uuid_short, s.name, s.node_id, SUM(b.rx_bytes) AS rx, SUM(b.tx_bytes) AS tx FROM ' . self::$table . ' b'
                . ' LEFT JOIN featherpanel_servers s ON s.id = b.server_id WHERE ' . $where
                . ' GROUP BY b.server_id, s.uuidShort, s.name, s.node_id ORDER BY (SUM(b.rx_bytes) + SUM(b.tx_bytes)) DESC LIMIT ' . $limit
            );
            $stmt->execute($params);
            $allowed = $allowedNodeIds !== null ? array_flip(array_map('intval', $allowedNodeIds)) : null;

            return array_map(static function (array $r) use ($allowed): array {
                // Traffic counted on a visible node stays in the totals, but a server that has
                // since moved to a node the viewer may not see is shown without its details.
                $visible = $r['node_id'] !== null && ($allowed === null || isset($allowed[(int) $r['node_id']]));

                return [
                    'server_id' => (int) $r['server_id'],
                    'uuid_short' => $visible && $r['uuid_short'] !== null ? (string) $r['uuid_short'] : null,
                    'name' => $visible && $r['name'] !== null ? (string) $r['name'] : null,
                    'node_id' => $visible ? (int) $r['node_id'] : null,
                    'hidden' => !$visible && $r['node_id'] !== null,
                    'rx_bytes' => (int) $r['rx'],
                    'tx_bytes' => (int) $r['tx'],
                ];
            }, $stmt->fetchAll(\PDO::FETCH_ASSOC));
        } catch (\PDOException $e) {
            App::getInstance(true)->getLogger()->error('Failed to read top server bandwidth: ' . $e->getMessage());

            return [];
        }
    }

    /**
     * Users an alert of this period and level was already delivered to. Null when
     * the deliveries cannot be read, so that nobody is sent the alert twice.
     *
     * @return int[]|null
     */
    public static function alertRecipients(int $serverId, string $period, string $level): ?array
    {
        try {
            $stmt = Database::getPdoConnection()->prepare('SELECT user_id FROM ' . self::$alerts . ' WHERE server_id = :s AND period = :p AND level = :l');
            $stmt->execute(['s' => $serverId, 'p' => $period, 'l' => $level]);

            return array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
        } catch (\PDOException $e) {
            App::getInstance(true)->getLogger()->error('Failed to read bandwidth alerts: ' . $e->getMessage());

            return null;
        }
    }

    /**
     * Record that an alert was delivered to a user. A delivery that cannot be
     * recorded is sent again on the next run, so an alert is never lost.
     */
    public static function recordAlert(int $serverId, string $period, string $level, int $userId): void
    {
        try {
            Database::getPdoConnection()
                ->prepare('INSERT IGNORE INTO ' . self::$alerts . ' (server_id, period, level, user_id) VALUES (:s, :p, :l, :u)')
                ->execute(['s' => $serverId, 'p' => $period, 'l' => $level, 'u' => $userId]);
        } catch (\PDOException $e) {
            App::getInstance(true)->getLogger()->error('Failed to record bandwidth alert: ' . $e->getMessage());
        }
    }

    /** Remove days and alerts older than the retention window. */
    public static function prune(?int $now = null): int
    {
        $cutoff = gmdate('Y-m-d', ($now ?? time()) - self::RETENTION_DAYS * 86400);
        try {
            $pdo = Database::getPdoConnection();
            $stmt = $pdo->prepare('DELETE FROM ' . self::$table . ' WHERE day < :c');
            $stmt->execute(['c' => $cutoff]);
            $pdo->prepare('DELETE FROM ' . self::$alerts . ' WHERE created_at < :c')->execute(['c' => $cutoff . ' 00:00:00']);

            return $stmt->rowCount();
        } catch (\PDOException $e) {
            App::getInstance(true)->getLogger()->error('Failed to prune server bandwidth: ' . $e->getMessage());

            return 0;
        }
    }

    /**
     * Nodes that stored traffic from a UTC day on. A node keeps the days of a server
     * that moved away, so the collector can still ask it for the last ones.
     *
     * @return int[]
     */
    public static function nodesSince(string $fromDay): array
    {
        try {
            $stmt = Database::getPdoConnection()->prepare('SELECT DISTINCT node_id FROM ' . self::$table . ' WHERE day >= :f');
            $stmt->execute(['f' => $fromDay]);

            return array_values(array_filter(array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN)), static fn (int $id): bool => $id > 0));
        } catch (\PDOException $e) {
            App::getInstance(true)->getLogger()->error('Failed to read bandwidth nodes: ' . $e->getMessage());

            return [];
        }
    }

    /**
     * SQL condition that keeps only the given nodes. Null means every node, an empty list none.
     *
     * @param int[]|null $allowedNodeIds
     * @param array<string, mixed> $params
     */
    private static function nodeFilter(string $column, ?array $allowedNodeIds, array &$params): string
    {
        if ($allowedNodeIds === null) {
            return '';
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', $allowedNodeIds), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return ' AND 1 = 0';
        }
        $names = [];
        foreach ($ids as $i => $id) {
            $names[] = ':vn' . $i;
            $params['vn' . $i] = $id;
        }

        return ' AND ' . $column . ' IN (' . implode(', ', $names) . ')';
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<int, array{date: string, rx_bytes: int, tx_bytes: int}>
     */
    private static function select(string $sql, array $params): array
    {
        try {
            $stmt = Database::getPdoConnection()->prepare($sql);
            $stmt->execute($params);

            return array_map(static fn (array $r): array => [
                'date' => (string) $r['day'],
                'rx_bytes' => (int) $r['rx'],
                'tx_bytes' => (int) $r['tx'],
            ], $stmt->fetchAll(\PDO::FETCH_ASSOC));
        } catch (\PDOException $e) {
            App::getInstance(true)->getLogger()->error('Failed to read server bandwidth: ' . $e->getMessage());

            return [];
        }
    }
}
