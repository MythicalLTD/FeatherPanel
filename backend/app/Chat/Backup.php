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
 * Backup service/model for CRUD operations on the featherpanel_server_backups table.
 */
class Backup
{
    /**
     * @var string The backups table name
     */
    private static string $table = 'featherpanel_server_backups';

    /**
     * Create a new backup.
     *
     * @param array $data Associative array of backup fields
     *
     * @return int|false The new backup's ID or false on failure
     */
    public static function createBackup(array $data): int | false
    {
        // Required fields for backup creation
        $required = [
            'server_id',
            'uuid',
            'name',
            'ignored_files',
            'disk',
        ];

        $columns = self::getColumns();
        $columns = array_map(fn ($c) => $c['Field'], $columns);
        $missing = array_diff($required, $columns);
        if (!empty($missing)) {
            $sanitizedData = self::sanitizeDataForLogging($data);
            App::getInstance(true)->getLogger()->error('Missing required fields: ' . implode(', ', $missing) . ' for backup: ' . $data['uuid'] . ' with data: ' . json_encode($sanitizedData));

            return false;
        }

        foreach ($required as $field) {
            if (!isset($data[$field])) {
                $sanitizedData = self::sanitizeDataForLogging($data);
                App::getInstance(true)->getLogger()->error('Missing required field: ' . $field . ' for backup: ' . $data['uuid'] . ' with data: ' . json_encode($sanitizedData));

                return false;
            }

            // Special validation for different field types
            if (in_array($field, ['server_id'])) {
                if (!is_numeric($data[$field]) || (int) $data[$field] <= 0) {
                    $sanitizedData = self::sanitizeDataForLogging($data);
                    App::getInstance(true)->getLogger()->error('Invalid ' . $field . ': ' . $data[$field] . ' for backup: ' . $data['uuid'] . ' with data: ' . json_encode($sanitizedData));

                    return false;
                }
            } else {
                // String fields validation
                if (!is_string($data[$field]) || trim($data[$field]) === '') {
                    $sanitizedData = self::sanitizeDataForLogging($data);
                    App::getInstance(true)->getLogger()->error('Missing required field: ' . $field . ' for backup: ' . $data[$field] . ' with data: ' . json_encode($sanitizedData));

                    return false;
                }
            }
        }

        // UUID validation (basic)
        if (!preg_match('/^[a-f0-9\-]{36}$/i', $data['uuid'])) {
            $sanitizedData = self::sanitizeDataForLogging($data);
            App::getInstance(true)->getLogger()->error('Invalid UUID: ' . $data['uuid'] . ' for backup: ' . $data['name'] . ' with data: ' . json_encode($sanitizedData));

            return false;
        }

        // Validate server_id exists
        $serverRow = Server::getServerById((int) $data['server_id']);
        if (!$serverRow) {
            $sanitizedData = self::sanitizeDataForLogging($data);
            App::getInstance(true)->getLogger()->error('Invalid server_id: ' . $data['server_id'] . ' for backup: ' . $data['name'] . ' with data: ' . json_encode($sanitizedData));

            return false;
        }

        // Set default values for optional fields
        $data['is_successful'] = $data['is_successful'] ?? 0;
        $data['is_locked'] = $data['is_locked'] ?? 0;
        $data['bytes'] = $data['bytes'] ?? 0;
        $data['created_at'] = $data['created_at'] ?? date('Y-m-d H:i:s');
        $data['updated_at'] = $data['updated_at'] ?? date('Y-m-d H:i:s');

        // Build explicit fields and insert arrays (same pattern as Location.php)
        $fields = ['server_id', 'uuid', 'name', 'ignored_files', 'disk', 'is_successful', 'is_locked', 'bytes', 'created_at', 'updated_at'];
        $insert = [];
        foreach ($fields as $field) {
            $insert[$field] = $data[$field] ?? null;
        }

        // Remember where the backup came from and the server settings at that time, so it can
        // be kept when the server is deleted and used to create a new server later.
        foreach (self::provenanceFor($serverRow, $columns) as $field => $value) {
            if (!isset($data[$field])) {
                $data[$field] = $value;
            }
        }

        // Add optional fields if provided
        $optionalFields = ['upload_id', 'checksum', 'completed_at', 'destination_id', 'remote_ref', 'owner_id', 'node_id', 'source_server_uuid', 'source_server_name', 'server_snapshot'];
        foreach ($optionalFields as $field) {
            if (isset($data[$field])) {
                $insert[$field] = $data[$field];
                $fields[] = $field;
            }
        }

        // Handle optional ID for migrations (EXACT same pattern as Location.php)
        $hasId = false;
        if (isset($data['id'])) {
            if (is_int($data['id']) || (is_string($data['id']) && ctype_digit((string) $data['id']))) {
                $idValue = (int) $data['id'];
                if ($idValue > 0) {
                    $insert['id'] = $idValue;
                    $fields[] = 'id';
                    $hasId = true;
                }
            }
        }

        $pdo = Database::getPdoConnection();
        $fieldList = '`' . implode('`, `', $fields) . '`';
        $placeholders = ':' . implode(', :', $fields);
        $sql = 'INSERT INTO ' . self::$table . ' (' . $fieldList . ') VALUES (' . $placeholders . ')';
        $stmt = $pdo->prepare($sql);
        if ($stmt->execute($insert)) {
            return $hasId ? $insert['id'] : (int) $pdo->lastInsertId();
        }

        // Log database error for debugging
        $errorInfo = $stmt->errorInfo();
        App::getInstance(true)->getLogger()->error('Failed to create backup: ' . ($errorInfo[2] ?? 'Unknown error') . ' | SQLSTATE: ' . ($errorInfo[0] ?? 'N/A') . ' | Error Code: ' . ($errorInfo[1] ?? 'N/A') . ' | SQL: ' . $sql . ' | Data: ' . json_encode(self::sanitizeDataForLogging($insert)));

        return false;
    }

    /**
     * Get a backup by ID.
     *
     * @param int $id The backup ID
     *
     * @return array|null The backup data or null if not found
     */
    public static function getBackupById(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('SELECT * FROM ' . self::$table . ' WHERE id = :id AND deleted_at IS NULL LIMIT 1');
        $stmt->execute(['id' => $id]);

        return $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * Get a backup by UUID.
     *
     * @param string $uuid The backup UUID
     *
     * @return array|null The backup data or null if not found
     */
    public static function getBackupByUuid(string $uuid): ?array
    {
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('SELECT * FROM ' . self::$table . ' WHERE uuid = :uuid AND deleted_at IS NULL LIMIT 1');
        $stmt->execute(['uuid' => $uuid]);

        return $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * Get backups by server ID.
     *
     * @param int $serverId The server ID
     *
     * @return array Array of backups
     */
    public static function getBackupsByServerId(int $serverId): array
    {
        if ($serverId <= 0) {
            return [];
        }
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('SELECT * FROM ' . self::$table . ' WHERE server_id = :server_id AND deleted_at IS NULL ORDER BY created_at DESC');
        $stmt->execute(['server_id' => $serverId]);

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Oldest backup eligible for FIFO rotation: not soft-deleted, not locked (unlocked or in-progress backups use lock).
     *
     * @return array<string, mixed>|null
     */
    /**
     * Count a server's (not deleted) backups; with $hostOnly, only those on the host's storage
     * (no bring-your-own destination).
     */
    public static function countForServer(int $serverId, bool $hostOnly): int
    {
        if ($serverId <= 0) {
            return 0;
        }
        $stmt = Database::getPdoConnection()->prepare(
            'SELECT COUNT(*) FROM ' . self::$table . ' WHERE server_id = :server_id AND deleted_at IS NULL' . ($hostOnly ? ' AND destination_id IS NULL' : '')
        );
        $stmt->execute(['server_id' => $serverId]);

        return (int) $stmt->fetchColumn();
    }

    public static function getOldestUnlockedBackupForServer(int $serverId, bool $samePool = false, ?int $destinationId = null): ?array
    {
        if ($serverId <= 0) {
            return null;
        }
        $pdo = Database::getPdoConnection();
        $params = ['server_id' => $serverId];
        $pool = '';
        if ($samePool) {
            // Rotation stays inside one storage pool: host storage (NULL) or one user destination.
            if ($destinationId !== null && $destinationId > 0) {
                $pool = ' AND destination_id = :destination_id';
                $params['destination_id'] = $destinationId;
            } else {
                $pool = ' AND destination_id IS NULL';
            }
        }
        $stmt = $pdo->prepare(
            'SELECT * FROM ' . self::$table . ' WHERE server_id = :server_id AND deleted_at IS NULL AND is_locked = 0' . $pool . ' ORDER BY created_at ASC, id ASC LIMIT 1'
        );
        $stmt->execute($params);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    /**
     * Update a backup.
     *
     * @param int $id The backup ID
     * @param array $data Associative array of backup fields to update
     *
     * @return bool True on success, false on failure
     */
    public static function updateBackup(int $id, array $data): bool
    {
        try {
            if ($id <= 0) {
                return false;
            }
            if (empty($data)) {
                App::getInstance(true)->getLogger()->error('No data to update');

                return false;
            }
            // Prevent updating primary key/id
            if (isset($data['id'])) {
                unset($data['id']);
            }
            $columns = self::getColumns();
            $columns = array_map(fn ($c) => $c['Field'], $columns);
            $missing = array_diff(array_keys($data), $columns);
            if (!empty($missing)) {
                App::getInstance(true)->getLogger()->error('Missing fields: ' . implode(', ', $missing));

                return false;
            }
            $pdo = Database::getPdoConnection();
            $fields = array_keys($data);
            if (empty($fields)) {
                App::getInstance(true)->getLogger()->error('No fields to update');

                return false;
            }
            $set = implode(', ', array_map(fn ($f) => "`$f` = :$f", $fields));
            $sql = 'UPDATE ' . self::$table . ' SET ' . $set . ' WHERE id = :id';
            $stmt = $pdo->prepare($sql);
            $data['id'] = $id;

            return $stmt->execute($data);
        } catch (\PDOException $e) {
            App::getInstance(true)->getLogger()->error('Failed to update backup: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * Delete a backup (soft delete).
     *
     * @param int $id The backup ID
     *
     * @return bool True on success, false on failure
     */
    public static function deleteBackup(int $id): bool
    {
        try {
            if ($id <= 0) {
                return false;
            }
            $pdo = Database::getPdoConnection();
            $stmt = $pdo->prepare('UPDATE ' . self::$table . ' SET deleted_at = :deleted_at WHERE id = :id');
            $stmt->execute([
                'deleted_at' => date('Y-m-d H:i:s'),
                'id' => $id,
            ]);

            return $stmt->rowCount() > 0;
        } catch (\PDOException $e) {
            App::getInstance(true)->getLogger()->error('Failed to delete backup: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * Hard delete a backup.
     *
     * @param int $id The backup ID
     *
     * @return bool True on success, false on failure
     */
    public static function hardDeleteBackup(int $id): bool
    {
        if ($id <= 0) {
            return false;
        }
        $pdo = Database::getPdoConnection();
        $sql = 'DELETE FROM ' . self::$table . ' WHERE id = :id';
        $stmt = $pdo->prepare($sql);

        return $stmt->execute(['id' => $id]);
    }

    /**
     * Delete all backups for a server (soft delete).
     *
     * @param int $serverId The server ID
     *
     * @return int Number of backups deleted
     */
    public static function deleteAllByServerId(int $serverId): int
    {
        if ($serverId <= 0) {
            return 0;
        }

        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('UPDATE ' . self::$table . ' SET deleted_at = :deleted_at WHERE server_id = :server_id AND deleted_at IS NULL');
        $stmt->execute([
            'deleted_at' => date('Y-m-d H:i:s'),
            'server_id' => $serverId,
        ]);

        return $stmt->rowCount();
    }

    /**
     * Hard delete all backups for a server.
     *
     * @param int $serverId The server ID
     *
     * @return int Number of backups deleted
     */
    public static function hardDeleteAllByServerId(int $serverId): int
    {
        if ($serverId <= 0) {
            return 0;
        }

        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('DELETE FROM ' . self::$table . ' WHERE server_id = :server_id');
        $stmt->execute(['server_id' => $serverId]);

        return $stmt->rowCount();
    }

    /**
     * Provenance columns for a backup of $server (only those the table has).
     *
     * @param array<string, mixed> $server
     * @param list<string> $columns
     *
     * @return array<string, mixed>
     */
    public static function provenanceFor(array $server, array $columns): array
    {
        $out = [];
        if (in_array('owner_id', $columns, true) && !empty($server['owner_id'])) {
            $out['owner_id'] = (int) $server['owner_id'];
        }
        if (in_array('node_id', $columns, true) && !empty($server['node_id'])) {
            $out['node_id'] = (int) $server['node_id'];
        }
        if (in_array('source_server_uuid', $columns, true) && !empty($server['uuid'])) {
            $out['source_server_uuid'] = (string) $server['uuid'];
        }
        if (in_array('source_server_name', $columns, true) && isset($server['name'])) {
            $out['source_server_name'] = mb_substr((string) $server['name'], 0, 191);
        }
        if (in_array('server_snapshot', $columns, true)) {
            try {
                $encoded = \App\Services\Backup\BackupServerSnapshot::encode(\App\Services\Backup\BackupServerSnapshot::build($server));
                if ($encoded !== null) {
                    $out['server_snapshot'] = $encoded;
                }
            } catch (\Throwable $e) {
                // The snapshot is a convenience for creating servers from the backup; never block a backup on it.
                App::getInstance(true)->getLogger()->warning('Could not capture server settings for backup: ' . $e->getMessage());
            }
        }

        return $out;
    }

    /**
     * Keep a server's finished backups when the server is deleted: they lose their server_id
     * (so the cascading foreign key leaves them alone) and remember owner, node and source server.
     *
     * @param array<string, mixed> $server
     * @param list<string>|null $disks Only keep backups stored with these adapters (null = all)
     *
     * @return int Number of backups kept
     */
    public static function keepForDeletedServer(array $server, ?array $disks = null, ?\PDO $pdo = null): int
    {
        $serverId = (int) ($server['id'] ?? 0);
        if ($serverId <= 0) {
            return 0;
        }
        $columns = array_map(fn ($c) => $c['Field'], self::getColumns());
        if (!in_array('kept_at', $columns, true)) {
            return 0;
        }
        $provenance = self::provenanceFor($server, $columns);
        $params = [
            'server_id' => $serverId,
            'owner_id' => $provenance['owner_id'] ?? null,
            'node_id' => $provenance['node_id'] ?? null,
            'source_server_uuid' => $provenance['source_server_uuid'] ?? null,
            'source_server_name' => $provenance['source_server_name'] ?? null,
            'server_snapshot' => $provenance['server_snapshot'] ?? null,
            'kept_at' => date('Y-m-d H:i:s'),
        ];
        $diskSql = '';
        if ($disks !== null) {
            if ($disks === []) {
                return 0;
            }
            $in = [];
            foreach (array_values($disks) as $i => $disk) {
                $in[] = ':disk' . $i;
                $params['disk' . $i] = $disk;
            }
            $diskSql = ' AND disk IN (' . implode(', ', $in) . ')';
        }
        // The owner at deletion time holds the kept backups, also after a transfer. The node stays
        // the one that made the backup, because that is where its archive is.
        $stmt = ($pdo ?? Database::getPdoConnection())->prepare(
            'UPDATE ' . self::$table . ' SET server_id = NULL, kept_at = :kept_at,'
            . ' owner_id = COALESCE(:owner_id, owner_id), node_id = COALESCE(node_id, :node_id),'
            . ' source_server_uuid = COALESCE(source_server_uuid, :source_server_uuid),'
            . ' source_server_name = COALESCE(source_server_name, :source_server_name),'
            . ' server_snapshot = COALESCE(server_snapshot, :server_snapshot)'
            . ' WHERE server_id = :server_id AND deleted_at IS NULL AND is_successful = 1' . $diskSql
        );
        $stmt->execute($params);

        return $stmt->rowCount();
    }

    /**
     * A backup row for the server backup endpoints. The stored server settings hold variable
     * values a subuser may not see, so they stay out of these responses.
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    public static function forResponse(array $row): array
    {
        unset($row['server_snapshot']);

        return $row;
    }

    /**
     * Number of finished backups of a server stored with one of the given adapters.
     *
     * @param list<string> $disks
     */
    public static function countFinishedByDisks(int $serverId, array $disks): int
    {
        if ($serverId <= 0 || $disks === []) {
            return 0;
        }
        $params = ['server_id' => $serverId];
        $in = [];
        foreach (array_values($disks) as $i => $disk) {
            $in[] = ':disk' . $i;
            $params['disk' . $i] = $disk;
        }
        $stmt = Database::getPdoConnection()->prepare('SELECT COUNT(*) FROM ' . self::$table . ' WHERE server_id = :server_id AND deleted_at IS NULL AND is_successful = 1 AND disk IN (' . implode(', ', $in) . ')');
        $stmt->execute($params);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Kept backups (server deleted) owned by a user.
     *
     * @return list<array<string, mixed>>
     */
    public static function getKeptByOwner(int $ownerId): array
    {
        if ($ownerId <= 0) {
            return [];
        }
        $stmt = Database::getPdoConnection()->prepare(
            'SELECT * FROM ' . self::$table . ' WHERE server_id IS NULL AND kept_at IS NOT NULL AND owner_id = :owner_id AND deleted_at IS NULL ORDER BY created_at DESC'
        );
        $stmt->execute(['owner_id' => $ownerId]);

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Backups across all servers for the admin backup browser, including kept ones.
     *
     * @param array{scope?: string, search?: string, node_id?: int, owner_id?: int, allowed_node_ids?: list<int>|null} $filters
     *
     * @return array{data: list<array<string, mixed>>, total: int}
     */
    public static function searchForAdmin(int $page, int $perPage, array $filters = []): array
    {
        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));
        $where = ['b.deleted_at IS NULL'];
        $params = [];
        $scope = (string) ($filters['scope'] ?? 'all');
        if ($scope === 'kept') {
            $where[] = 'b.server_id IS NULL AND b.kept_at IS NOT NULL';
        } elseif ($scope === 'live') {
            $where[] = 'b.server_id IS NOT NULL';
        }
        if (!empty($filters['node_id'])) {
            $where[] = 'COALESCE(s.node_id, b.node_id) = :node_id';
            $params['node_id'] = (int) $filters['node_id'];
        }
        if (array_key_exists('allowed_node_ids', $filters) && $filters['allowed_node_ids'] !== null) {
            $allowedNodeIds = array_values(array_unique(array_filter(array_map('intval', (array) $filters['allowed_node_ids']), static fn (int $id): bool => $id > 0)));
            if ($allowedNodeIds === []) {
                $where[] = '1=0';
            } else {
                $holders = [];
                foreach ($allowedNodeIds as $index => $nodeId) {
                    $key = 'allowed_node_' . $index;
                    $holders[] = ':' . $key;
                    $params[$key] = $nodeId;
                }
                $where[] = 'COALESCE(s.node_id, b.node_id) IN (' . implode(',', $holders) . ')';
            }
        }
        if (!empty($filters['owner_id'])) {
            $where[] = 'COALESCE(s.owner_id, b.owner_id) = :owner_id';
            $params['owner_id'] = (int) $filters['owner_id'];
        }
        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $where[] = '(b.name LIKE :q1 OR b.uuid LIKE :q2 OR s.name LIKE :q3 OR b.source_server_name LIKE :q4 OR b.source_server_uuid LIKE :q5)';
            $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $search) . '%';
            foreach (['q1', 'q2', 'q3', 'q4', 'q5'] as $k) {
                $params[$k] = $like;
            }
        }
        $from = ' FROM ' . self::$table . ' b LEFT JOIN featherpanel_servers s ON s.id = b.server_id WHERE ' . implode(' AND ', $where);
        $pdo = Database::getPdoConnection();
        $count = $pdo->prepare('SELECT COUNT(*)' . $from);
        $count->execute($params);
        $total = (int) $count->fetchColumn();

        $stmt = $pdo->prepare(
            'SELECT b.id, b.uuid, b.name, b.disk, b.bytes, b.is_successful, b.is_locked, b.completed_at, b.created_at, b.server_id, b.destination_id,'
            . ' b.owner_id AS kept_owner_id, b.node_id AS kept_node_id, b.source_server_uuid, b.source_server_name, b.kept_at,'
            . ' (b.server_snapshot IS NOT NULL) AS has_snapshot,'
            . ' s.name AS server_name, s.uuid AS server_uuid, s.uuidShort AS server_uuid_short, s.node_id AS server_node_id, s.owner_id AS server_owner_id'
            . $from . ' ORDER BY b.created_at DESC, b.id DESC LIMIT :limit OFFSET :offset'
        );
        foreach ($params as $k => $v) {
            $stmt->bindValue(':' . $k, $v);
        }
        $stmt->bindValue(':limit', $perPage, \PDO::PARAM_INT);
        $stmt->bindValue(':offset', ($page - 1) * $perPage, \PDO::PARAM_INT);
        $stmt->execute();

        return ['data' => $stmt->fetchAll(\PDO::FETCH_ASSOC), 'total' => $total];
    }

    /**
     * Get all backups with pagination.
     *
     * @param int $page The page number (1-based)
     * @param int $perPage Number of items per page
     * @param array $filters Optional filters
     *
     * @return array Array with 'data' and 'pagination' keys
     */
    public static function getAllBackups(int $page = 1, int $perPage = 20, array $filters = []): array
    {
        $pdo = Database::getPdoConnection();
        $offset = max(0, ($page - 1) * $perPage);

        $whereConditions = ['deleted_at IS NULL'];
        $params = [];

        // Apply filters
        if (!empty($filters['server_id'])) {
            $whereConditions[] = 'server_id = :server_id';
            $params['server_id'] = $filters['server_id'];
        }

        if (!empty($filters['is_successful'])) {
            $whereConditions[] = 'is_successful = :is_successful';
            $params['is_successful'] = $filters['is_successful'];
        }

        if (!empty($filters['is_locked'])) {
            $whereConditions[] = 'is_locked = :is_locked';
            $params['is_locked'] = $filters['is_locked'];
        }

        $whereClause = implode(' AND ', $whereConditions);

        // Get total count
        $countStmt = $pdo->prepare('SELECT COUNT(*) FROM ' . self::$table . " WHERE {$whereClause}");
        $countStmt->execute($params);
        $total = $countStmt->fetchColumn();

        // Get data
        $sql = 'SELECT * FROM ' . self::$table . " WHERE {$whereClause} ORDER BY created_at DESC LIMIT :limit OFFSET :offset";
        $stmt = $pdo->prepare($sql);
        $stmt->bindValue(':limit', $perPage, \PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, \PDO::PARAM_INT);

        foreach ($params as $key => $value) {
            $stmt->bindValue(':' . $key, $value);
        }

        $stmt->execute();
        $data = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        return [
            'data' => $data,
            'pagination' => [
                'current_page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => ceil($total / $perPage),
                'from' => $offset + 1,
                'to' => min($offset + $perPage, $total),
            ],
        ];
    }

    /**
     * Get table columns.
     *
     * @return array Array of column information
     */
    private static function getColumns(): array
    {
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('SHOW COLUMNS FROM ' . self::$table);
        $stmt->execute();

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Sanitize data for logging (remove sensitive information).
     *
     * @param array $data The data to sanitize
     *
     * @return array The sanitized data
     */
    private static function sanitizeDataForLogging(array $data): array
    {
        $sensitiveFields = ['checksum', 'upload_id'];
        $sanitized = $data;

        foreach ($sensitiveFields as $field) {
            if (isset($sanitized[$field])) {
                $sanitized[$field] = '[REDACTED]';
            }
        }

        return $sanitized;
    }
}
