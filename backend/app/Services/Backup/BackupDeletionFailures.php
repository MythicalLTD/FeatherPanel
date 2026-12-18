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

use App\App;
use App\Chat\Node;
use App\Chat\Backup;
use App\Chat\Server;
use App\Chat\Database;
use App\Chat\ServerBackupRestore;
use App\Services\Storage\BackupStorageService;

/**
 * Keeps track of backup deletions the node or remote storage did not complete, and retries them.
 *
 * A failed deletion leaves the backup row in place (it still exists on the node) and only sets
 * delete_failed_at / delete_error / delete_attempts. A later successful delete or retry soft deletes
 * the row as usual and clears the marker.
 */
class BackupDeletionFailures
{
    public const MAX_ERROR_LENGTH = 1000;
    public const MAX_BATCH = 200;

    /**
     * Remember that deleting a backup failed.
     */
    public static function record(int $backupId, string $error): void
    {
        if ($backupId <= 0) {
            return;
        }
        $error = trim($error) === '' ? 'Unknown error' : trim($error);
        try {
            $stmt = Database::getPdoConnection()->prepare(
                'UPDATE featherpanel_server_backups
                 SET delete_failed_at = NOW(), delete_error = :error, delete_attempts = delete_attempts + 1
                 WHERE id = :id AND deleted_at IS NULL'
            );
            $stmt->execute(['id' => $backupId, 'error' => mb_substr($error, 0, self::MAX_ERROR_LENGTH)]);
        } catch (\Throwable $e) {
            App::getInstance(true)->getLogger()->warning('Could not record failed backup deletion ' . $backupId . ': ' . $e->getMessage());
        }
    }

    /**
     * Forget a failed deletion without deleting the backup.
     */
    public static function clear(int $backupId): bool
    {
        $stmt = Database::getPdoConnection()->prepare(
            'UPDATE featherpanel_server_backups SET delete_failed_at = NULL, delete_error = NULL, delete_attempts = 0 WHERE id = :id'
        );
        $stmt->execute(['id' => $backupId]);

        return $stmt->rowCount() > 0;
    }

    /**
     * One failed deletion by backup UUID (only rows still waiting for a retry).
     *
     * @return array<string, mixed>|null
     */
    public static function findByUuid(string $uuid): ?array
    {
        $stmt = Database::getPdoConnection()->prepare(
            'SELECT * FROM featherpanel_server_backups WHERE uuid = :uuid AND deleted_at IS NULL AND delete_failed_at IS NOT NULL LIMIT 1'
        );
        $stmt->execute(['uuid' => strtolower($uuid)]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * Failed deletions with server and node, newest attempt first.
     *
     * @param list<int>|null $allowedNodeIds null = every node
     *
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public static function list(?array $allowedNodeIds, int $page = 1, int $limit = 25, string $search = ''): array
    {
        if ($allowedNodeIds === []) {
            return ['items' => [], 'total' => 0];
        }
        $page = max(1, $page);
        $limit = max(1, min(100, $limit));
        [$where, $params] = self::whereClause($allowedNodeIds, $search);

        $pdo = Database::getPdoConnection();
        $count = $pdo->prepare('SELECT COUNT(*) FROM featherpanel_server_backups b LEFT JOIN featherpanel_servers s ON s.id = b.server_id ' . $where);
        $count->execute($params);
        $total = (int) $count->fetchColumn();

        $sql = 'SELECT b.id, b.uuid, b.name, b.disk, b.bytes, b.is_locked, b.server_id, b.source_server_name, b.source_server_uuid,
                       b.created_at, b.delete_failed_at, b.delete_error, b.delete_attempts,
                       s.name AS server_name, s.uuidShort AS server_uuid_short,
                       n.id AS node_id, n.name AS node_name
                FROM featherpanel_server_backups b
                LEFT JOIN featherpanel_servers s ON s.id = b.server_id
                LEFT JOIN featherpanel_nodes n ON n.id = COALESCE(s.node_id, b.node_id)
                ' . $where . '
                ORDER BY b.delete_failed_at DESC, b.id DESC
                LIMIT ' . $limit . ' OFFSET ' . (($page - 1) * $limit);
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];

        return ['items' => array_map([self::class, 'present'], $rows), 'total' => $total];
    }

    /**
     * Retry one failed deletion. The deleter removes the backup from the node / remote storage
     * and throws on failure; it defaults to the real node call.
     *
     * @param array<string, mixed> $backup
     * @param (callable(array<string, mixed>): void)|null $deleter
     *
     * @return array{uuid: string, name: string, success: bool, error: string|null}
     */
    public static function retry(array $backup, ?callable $deleter = null): array
    {
        $uuid = (string) ($backup['uuid'] ?? '');
        $name = (string) ($backup['name'] ?? '');
        $id = (int) ($backup['id'] ?? 0);
        if ((int) ($backup['is_locked'] ?? 0) === 1) {
            return ['uuid' => $uuid, 'name' => $name, 'success' => false, 'error' => 'Backup is locked'];
        }
        if (ServerBackupRestore::hasActiveForBackup($id)) {
            return ['uuid' => $uuid, 'name' => $name, 'success' => false, 'error' => 'Backup is being restored'];
        }

        try {
            ($deleter ?? [self::class, 'deleteFromStorage'])($backup);
        } catch (\Throwable $e) {
            self::record($id, $e->getMessage());

            return ['uuid' => $uuid, 'name' => $name, 'success' => false, 'error' => mb_substr($e->getMessage(), 0, self::MAX_ERROR_LENGTH)];
        }

        if (!Backup::deleteBackup($id)) {
            self::record($id, 'Failed to delete backup record');

            return ['uuid' => $uuid, 'name' => $name, 'success' => false, 'error' => 'Failed to delete backup record'];
        }
        self::clear($id);

        return ['uuid' => $uuid, 'name' => $name, 'success' => true, 'error' => null];
    }

    /**
     * Retry every failed deletion the caller can see (up to MAX_BATCH per call).
     *
     * @param list<int>|null $allowedNodeIds null = every node
     * @param (callable(array<string, mixed>): void)|null $deleter
     *
     * @return array{attempted: int, succeeded: int, failed: int, remaining: int, results: list<array{uuid: string, name: string, success: bool, error: string|null}>}
     */
    public static function retryAll(?array $allowedNodeIds, ?callable $deleter = null, int $limit = self::MAX_BATCH): array
    {
        $result = ['attempted' => 0, 'succeeded' => 0, 'failed' => 0, 'remaining' => 0, 'results' => []];
        if ($allowedNodeIds === []) {
            return $result;
        }
        [$where, $params] = self::whereClause($allowedNodeIds, '');
        $limit = max(1, min(self::MAX_BATCH, $limit));
        $stmt = Database::getPdoConnection()->prepare(
            'SELECT b.* FROM featherpanel_server_backups b LEFT JOIN featherpanel_servers s ON s.id = b.server_id '
            . $where . ' ORDER BY b.id ASC LIMIT ' . $limit
        );
        $stmt->execute($params);
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [] as $backup) {
            $outcome = self::retry($backup, $deleter);
            ++$result['attempted'];
            $outcome['success'] ? ++$result['succeeded'] : ++$result['failed'];
            $result['results'][] = $outcome;
        }
        $result['remaining'] = self::list($allowedNodeIds, 1, 1)['total'];

        return $result;
    }

    /**
     * Remove a backup from the node or remote storage. A backup the node no longer has counts
     * as removed. Throws with a readable message when it could not be removed.
     *
     * @param array<string, mixed> $backup
     */
    public static function deleteFromStorage(array $backup): void
    {
        if (ServerFromBackupService::isKept($backup)) {
            ServerFromBackupService::deleteKeptFromStorage($backup);

            return;
        }
        $server = Server::getServerById((int) ($backup['server_id'] ?? 0));
        if (!$server) {
            throw new \RuntimeException('Server not found');
        }
        if (BackupStorageService::isRemote($backup)) {
            BackupStorageService::deleteObject($backup, $server);
        }
        $node = Node::getNodeById((int) $server['node_id']);
        if (!$node) {
            throw new \RuntimeException('Node not found');
        }
        $disk = strtolower(trim((string) ($backup['disk'] ?? '')));
        $snapshot = trim((string) ($backup['checksum'] ?? ''));
        $response = ServerFromBackupService::wingsFor($node)->getServer()->deleteBackup(
            (string) $server['uuid'],
            (string) $backup['uuid'],
            $disk === 'pbs' && $snapshot !== '' ? $snapshot : null
        );
        if (!$response->isSuccessful() && $response->getStatusCode() !== 404) {
            $error = trim((string) $response->getError());
            throw new \RuntimeException('Wings returned ' . $response->getStatusCode() . ($error !== '' ? ': ' . $error : ''));
        }
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    public static function present(array $row): array
    {
        return [
            'uuid' => (string) $row['uuid'],
            'name' => (string) $row['name'],
            'disk' => (string) ($row['disk'] ?? ''),
            'bytes' => (int) ($row['bytes'] ?? 0),
            'is_locked' => (int) ($row['is_locked'] ?? 0) === 1,
            'kept' => empty($row['server_id']),
            'server' => !empty($row['server_id']) ? [
                'id' => (int) $row['server_id'],
                'name' => (string) ($row['server_name'] ?? ''),
                'uuid_short' => (string) ($row['server_uuid_short'] ?? ''),
            ] : null,
            'source_server_name' => $row['source_server_name'] ?? null,
            'node' => !empty($row['node_id']) ? ['id' => (int) $row['node_id'], 'name' => (string) ($row['node_name'] ?? '')] : null,
            'error' => $row['delete_error'] ?? null,
            'attempts' => (int) ($row['delete_attempts'] ?? 0),
            'last_tried_at' => $row['delete_failed_at'] ?? null,
            'created_at' => $row['created_at'] ?? null,
        ];
    }

    /**
     * @param list<int>|null $allowedNodeIds
     *
     * @return array{0: string, 1: array<string, mixed>}
     */
    private static function whereClause(?array $allowedNodeIds, string $search): array
    {
        $where = 'WHERE b.deleted_at IS NULL AND b.delete_failed_at IS NOT NULL';
        $params = [];
        if ($allowedNodeIds !== null) {
            $placeholders = [];
            foreach (array_values($allowedNodeIds) as $i => $nodeId) {
                $placeholders[] = ':node' . $i;
                $params['node' . $i] = (int) $nodeId;
            }
            $where .= ' AND COALESCE(s.node_id, b.node_id) IN (' . implode(',', $placeholders) . ')';
        }
        $search = trim($search);
        if ($search !== '') {
            $where .= ' AND (b.name LIKE :search OR b.uuid LIKE :search OR s.name LIKE :search OR b.source_server_name LIKE :search)';
            $params['search'] = '%' . $search . '%';
        }

        return [$where, $params];
    }
}
