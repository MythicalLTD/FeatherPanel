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
 * Server service/model for CRUD operations on the featherpanel_servers table.
 */
class Server
{
    /**
     * Status written when an installation (or reinstallation) did not complete successfully.
     */
    public const STATUS_INSTALL_FAILED = 'install_failed';

    /**
     * Status of a server whose install script is running (or was running when the daemon went away).
     */
    public const STATUS_INSTALLING = 'installing';

    /**
     * Every status that means "the last install did not complete". The legacy values were
     * written by older panel versions and are still treated as failures.
     *
     * @var string[]
     */
    public const INSTALL_FAILED_STATUSES = [
        self::STATUS_INSTALL_FAILED,
        'installation_failed',
        'reinstall_failed',
    ];

    private const NOT_SUSPENDED_SQL = "(COALESCE(suspended, 0) = 0 AND COALESCE(status, '') <> 'suspended')";

    // Use the last daemon-reported state for a consistent, paginated list without polling every server.
    // These are candidates for investigation, not a live check for Docker/containerd drift.
    private const STATUS_FILTERS = [
        'all' => '1 = 1',
        'online' => self::NOT_SUSPENDED_SQL . " AND status = 'running'",
        'offline' => self::NOT_SUSPENDED_SQL . " AND status IN ('offline', 'stopped')",
        'suspended' => "COALESCE(suspended, 0) <> 0 OR status = 'suspended'",
        'needs_reconciliation' => self::NOT_SUSPENDED_SQL . " AND status IN ('crashed', 'error')",
        'active' => self::NOT_SUSPENDED_SQL,
    ];

    /**
     * @var string The servers table name
     */
    private static string $table = 'featherpanel_servers';

    /** @return list<string> */
    public static function statusFilters(): array
    {
        return array_keys(self::STATUS_FILTERS);
    }

    /**
     * Get the name of the table.
     */
    public static function getTableName(): string
    {
        return self::$table;
    }

    /**
     * Whether a server row is a system (infrastructure) server: owned by the panel, not by a user.
     * System servers have no owner and no subusers; only staff with server permissions can reach them.
     */
    public static function isSystem(?array $server): bool
    {
        return $server !== null && (int) ($server['is_system'] ?? 0) === 1;
    }

    /**
     * Create a new server.
     *
     * @param array $data Associative array of server fields (must include required fields)
     *
     * @return int|false The new server's ID or false on failure
     */
    public static function createServer(array $data): int | false
    {
        // Required fields for server creation (description is optional)
        $required = [
            'uuid',
            'uuidShort',
            'node_id',
            'name',
            'owner_id',
            'memory',
            'swap',
            'disk',
            'io',
            'cpu',
            'allocation_id',
            'realms_id',
            'spell_id',
            'startup',
            'image',
        ];

        // A system server belongs to the panel: it has no owner account.
        $isSystem = !empty($data['is_system']);
        if ($isSystem) {
            $required = array_values(array_diff($required, ['owner_id']));
            $data['owner_id'] = null;
        }

        $columns = self::getColumns();
        $columns = array_map(fn ($c) => $c['Field'], $columns);
        $missing = array_diff($required, $columns);
        if (!empty($missing)) {
            $sanitizedData = self::sanitizeDataForLogging($data);
            App::getInstance(true)->getLogger()->error('Missing required fields: ' . implode(', ', $missing) . ' for server: ' . $data['name'] . ' with data: ' . json_encode($sanitizedData));

            return false;
        }

        foreach ($required as $field) {
            if (!isset($data[$field])) {
                $sanitizedData = self::sanitizeDataForLogging($data);
                App::getInstance(true)->getLogger()->error('Missing required field: ' . $field . ' for server: ' . ($data['name'] ?? '[unknown]') . ' with data: ' . json_encode($sanitizedData));

                return false;
            }

            // Integer fields that must be positive (>0)
            $strictPositiveFields = [
                'node_id',
                'owner_id',
                'allocation_id',
                'realms_id',
                'spell_id',
            ];

            // Integer fields that must be non-negative (>=0, can be 0 for unlimited)
            $nonNegativeFields = [
                'memory',
                'disk',
                'io',
                'cpu',
            ];

            // Swap is special: -1 = unlimited, 0 = disabled, >0 = limited
            if ($field === 'swap') {
                if (!is_numeric($data[$field]) || (int) $data[$field] < -1) {
                    $sanitizedData = self::sanitizeDataForLogging($data);
                    App::getInstance(true)->getLogger()->error('Invalid swap: ' . $data[$field] . ' for server: ' . ($data['name'] ?? '[unknown]') . ' (must be -1 for unlimited, 0 for disabled, or >0 for limited) with data: ' . json_encode($sanitizedData));

                    return false;
                }
            } elseif (in_array($field, $strictPositiveFields, true)) {
                if (!is_numeric($data[$field]) || (int) $data[$field] <= 0) {
                    $sanitizedData = self::sanitizeDataForLogging($data);
                    App::getInstance(true)->getLogger()->error('Invalid ' . $field . ': ' . $data[$field] . ' for server: ' . ($data['name'] ?? '[unknown]') . ' with data: ' . json_encode($sanitizedData));

                    return false;
                }
            } elseif (in_array($field, $nonNegativeFields, true)) {
                if (!is_numeric($data[$field]) || (int) $data[$field] < 0) {
                    $sanitizedData = self::sanitizeDataForLogging($data);
                    App::getInstance(true)->getLogger()->error('Invalid ' . $field . ': ' . $data[$field] . ' for server: ' . ($data['name'] ?? '[unknown]') . ' with data: ' . json_encode($sanitizedData));

                    return false;
                }
            } else {
                // String fields validation
                if (!is_string($data[$field]) || trim($data[$field]) === '') {
                    $sanitizedData = self::sanitizeDataForLogging($data);
                    App::getInstance(true)->getLogger()->error('Missing required field: ' . $field . ' for server: ' . ($data['name'] ?? '[unknown]') . ' with data: ' . json_encode($sanitizedData));

                    return false;
                }
            }
        }

        // Handle optional description field - allow null or empty string
        if (isset($data['description'])) {
            if ($data['description'] === null || $data['description'] === '') {
                $data['description'] = null;
            } elseif (!is_string($data['description'])) {
                $sanitizedData = self::sanitizeDataForLogging($data);
                App::getInstance(true)->getLogger()->error('Invalid description type for server: ' . ($data['name'] ?? '[unknown]') . ' with data: ' . json_encode($sanitizedData));

                return false;
            }
        } else {
            // If description is not provided, set it to null
            $data['description'] = null;
        }

        // UUID validation (basic)
        if (!preg_match('/^[a-f0-9\-]{36}$/i', $data['uuid'])) {
            $sanitizedData = self::sanitizeDataForLogging($data);
            App::getInstance(true)->getLogger()->error('Invalid UUID: ' . $data['uuid'] . ' for server: ' . ($data['name'] ?? '[unknown]') . ' with data: ' . json_encode($sanitizedData));

            return false;
        }

        // UUID Short validation (8 hexadecimal characters)
        if (!preg_match('/^[a-f0-9]{8}$/i', $data['uuidShort'])) {
            $sanitizedData = self::sanitizeDataForLogging($data);
            App::getInstance(true)->getLogger()->error('Invalid UUID Short: ' . $data['uuidShort'] . ' for server: ' . ($data['name'] ?? '[unknown]') . ' with data: ' . json_encode($sanitizedData));

            return false;
        }

        // Validate foreign key relationships
        if (!Node::getNodeById($data['node_id'])) {
            $sanitizedData = self::sanitizeDataForLogging($data);
            App::getInstance(true)->getLogger()->error('Invalid node_id: ' . $data['node_id'] . ' for server: ' . ($data['name'] ?? '[unknown]') . ' with data: ' . json_encode($sanitizedData));

            return false;
        }

        if (!$isSystem && !User::getUserById((int) $data['owner_id'])) {
            $sanitizedData = self::sanitizeDataForLogging($data);
            App::getInstance(true)->getLogger()->error('Invalid owner_id: ' . $data['owner_id'] . ' for server: ' . ($data['name'] ?? '[unknown]') . ' with data: ' . json_encode($sanitizedData));

            return false;
        }

        if (!Allocation::getAllocationById($data['allocation_id'])) {
            $sanitizedData = self::sanitizeDataForLogging($data);
            App::getInstance(true)->getLogger()->error('Invalid allocation_id: ' . $data['allocation_id'] . ' for server: ' . ($data['name'] ?? '[unknown]') . ' with data: ' . json_encode($sanitizedData));

            return false;
        }

        if (!Realm::getById($data['realms_id'])) {
            $sanitizedData = self::sanitizeDataForLogging($data);
            App::getInstance(true)->getLogger()->error('Invalid realms_id: ' . $data['realms_id'] . ' for server: ' . ($data['name'] ?? '[unknown]') . ' with data: ' . json_encode($sanitizedData));

            return false;
        }

        if (!Spell::getSpellById($data['spell_id'])) {
            $sanitizedData = self::sanitizeDataForLogging($data);
            App::getInstance(true)->getLogger()->error('Invalid spell_id: ' . $data['spell_id'] . ' for server: ' . ($data['name'] ?? '[unknown]') . ' with data: ' . json_encode($sanitizedData));

            return false;
        }

        // Build explicit fields and insert arrays (same pattern as Location.php)
        $fields = ['uuid', 'uuidShort', 'node_id', 'name', 'owner_id', 'memory', 'swap', 'disk', 'io', 'cpu', 'allocation_id', 'realms_id', 'spell_id', 'startup', 'image'];
        $insert = [];
        foreach ($fields as $field) {
            $insert[$field] = $data[$field] ?? null;
        }
        $insert['is_system'] = $isSystem ? 1 : 0;
        $fields[] = 'is_system';

        // Add optional fields if provided
        $optionalFields = ['description', 'status', 'skip_scripts', 'skip_zerotrust', 'show_on_status', 'auto_start', 'manually_stopped', 'auto_start_delay', 'parent_id', 'external_id', 'threads', 'allocation_limit', 'database_limit', 'backup_limit', 'backup_retention_mode', 'installed_at'];
        foreach ($optionalFields as $field) {
            if (isset($data[$field])) {
                $insert[$field] = $data[$field];
                $fields[] = $field;
            }
        }

        // Handle oom_killer -> oom_disabled conversion (same as ServersController)
        if (isset($data['oom_killer'])) {
            $insert['oom_disabled'] = $data['oom_killer'] ? 0 : 1;
            $fields[] = 'oom_disabled';
        } elseif (isset($data['oom_disabled'])) {
            $insert['oom_disabled'] = (int) $data['oom_disabled'];
            $fields[] = 'oom_disabled';
        }

        // Handle optional ID for migrations (EXACT same pattern as Location.php)
        $hasId = false;
        if (isset($data['id'])) {
            // Accept both int and numeric string IDs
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

        // Log database error details
        $errorInfo = $stmt->errorInfo();
        $sanitizedData = self::sanitizeDataForLogging($insert);
        App::getInstance(true)->getLogger()->error('Database insert failed for server: ' . ($data['name'] ?? '[unknown]') . ' | SQL Error: ' . ($errorInfo[2] ?? 'Unknown error') . ' | SQL State: ' . ($errorInfo[0] ?? 'Unknown') . ' | Error Code: ' . ($errorInfo[1] ?? 'Unknown') . ' | Data: ' . json_encode($sanitizedData) . ' | SQL: ' . $sql);

        return false;
    }

    /**
     * Fetch a server by ID.
     */
    public static function getServerById(int $id, ?\PDO $pdo = null, bool $forUpdate = false): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $pdo ??= Database::getPdoConnection();
        $stmt = $pdo->prepare('SELECT * FROM ' . self::$table . ' WHERE id = :id LIMIT 1' . ($forUpdate ? ' FOR UPDATE' : ''));
        $stmt->execute(['id' => $id]);

        return $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * Fetch a server by UUID.
     */
    public static function getServerByUuid(string $uuid): ?array
    {
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('SELECT * FROM ' . self::$table . ' WHERE uuid = :uuid LIMIT 1');
        $stmt->execute(['uuid' => $uuid]);

        return $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
    }

    public static function getServerByUuidAndNodeId(string $uuid, int $nodeId): ?array
    {
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('SELECT * FROM ' . self::$table . ' WHERE uuid = :uuid AND node_id = :node_id LIMIT 1');
        $stmt->execute(['uuid' => $uuid, 'node_id' => $nodeId]);

        return $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * Fetch a server by UUID Short.
     */
    public static function getServerByUuidShort(string $uuidShort): ?array
    {
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('SELECT * FROM ' . self::$table . ' WHERE uuidShort = :uuidShort LIMIT 1');
        $stmt->execute(['uuidShort' => $uuidShort]);

        return $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * Fetch a server by external ID.
     */
    public static function getServerByExternalId(string $externalId): ?array
    {
        if ($externalId === '') {
            return null;
        }
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('SELECT * FROM ' . self::$table . ' WHERE external_id = :external_id LIMIT 1');
        $stmt->execute(['external_id' => $externalId]);

        return $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * Get all servers.
     */
    public static function getAllServers(): array
    {
        $pdo = Database::getPdoConnection();
        $sql = 'SELECT * FROM ' . self::$table;
        $stmt = $pdo->query($sql);

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Fetch servers by IDs, keyed by id.
     *
     * @param int[] $ids
     *
     * @return array<int, array>
     */
    public static function getServersByIds(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }

        $pdo = Database::getPdoConnection();
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare('SELECT * FROM ' . self::$table . ' WHERE id IN (' . $placeholders . ')');
        $stmt->execute($ids);

        $map = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $map[(int) $row['id']] = $row;
        }

        return $map;
    }

    /**
     * Get servers by owner ID.
     */
    public static function getServersByOwnerId(int $ownerId): array
    {
        if ($ownerId <= 0) {
            return [];
        }
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('SELECT * FROM ' . self::$table . ' WHERE owner_id = :owner_id');
        $stmt->execute(['owner_id' => $ownerId]);

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Get servers by node ID.
     *
     * @param bool $onlyVisibleOnStatus When true, only return servers with show_on_status enabled
     */
    public static function getServersByNodeId(int $nodeId, bool $onlyVisibleOnStatus = false): array
    {
        if ($nodeId <= 0) {
            return [];
        }
        $pdo = Database::getPdoConnection();
        $sql = 'SELECT * FROM ' . self::$table . ' WHERE node_id = :node_id';
        if ($onlyVisibleOnStatus) {
            $sql .= ' AND show_on_status = 1';
        }
        $stmt = $pdo->prepare($sql);
        $stmt->execute(['node_id' => $nodeId]);

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Count servers visible on the public status page.
     */
    public static function getStatusPageVisibleCount(): int
    {
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->query('SELECT COUNT(*) FROM ' . self::$table . ' WHERE show_on_status = 1');

        return (int) $stmt->fetchColumn();
    }

    /**
     * Get servers by realm ID.
     */
    public static function getServersByRealmId(int $realmId): array
    {
        if ($realmId <= 0) {
            return [];
        }
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('SELECT * FROM ' . self::$table . ' WHERE realms_id = :realms_id');
        $stmt->execute(['realms_id' => $realmId]);

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Get servers by spell ID.
     */
    public static function getServersBySpellId(int $spellId): array
    {
        if ($spellId <= 0) {
            return [];
        }
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('SELECT * FROM ' . self::$table . ' WHERE spell_id = :spell_id');
        $stmt->execute(['spell_id' => $spellId]);

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Get server by allocation ID.
     */
    public static function getServerByAllocationId(int $allocationId): ?array
    {
        if ($allocationId <= 0) {
            return null;
        }
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('SELECT * FROM ' . self::$table . ' WHERE allocation_id = :allocation_id LIMIT 1');
        $stmt->execute(['allocation_id' => $allocationId]);

        return $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * Search servers with pagination, filtering, and field selection.
     *
     * @param int $page Page number (1-based)
     * @param int $limit Number of results per page
     * @param string $search Search term for name/description (optional)
     * @param array $fields Fields to select (e.g. ['name', 'status']) (default: all)
     * @param string $sortBy Field to sort by (default: 'id')
     * @param string $sortOrder 'ASC' or 'DESC' (default: 'ASC')
     * @param int|null $ownerId Filter by owner ID (optional)
     * @param int|null $excludeOwnerId Exclude servers owned by this user ID (optional)
     * @param int|null $nodeId Filter by node ID (optional)
     * @param int|null $realmId Filter by realm ID (optional)
     * @param int|null $spellId Filter by spell ID (optional)
     * @param int|null $serverId Filter by server ID (optional)
     * @param string|null $uuid Filter by UUID (optional)
     * @param string|null $uuidShort Filter by short UUID (optional)
     * @param string|null $externalId Filter by external ID (optional)
     * @param string|null $status Filter by server status (optional)
     * @param int|null $locationId Filter by node location (optional)
     * @param string|null $statusFilter Admin status category (optional)
     */
    public static function searchServers(
        int $page = 1,
        int $limit = 10,
        string $search = '',
        array $fields = [],
        string $sortBy = 'id',
        string $sortOrder = 'ASC',
        ?int $ownerId = null,
        ?int $excludeOwnerId = null,
        ?int $nodeId = null,
        ?int $realmId = null,
        ?int $spellId = null,
        ?int $serverId = null,
        ?string $uuid = null,
        ?string $uuidShort = null,
        ?string $externalId = null,
        ?string $status = null,
        ?int $locationId = null,
        ?string $statusFilter = null,
        ?array $allowedNodeIds = null,
        ?bool $isSystem = null,
    ): array {
        $pdo = Database::getPdoConnection();

        if (empty($fields)) {
            $selectFields = '*';
        } else {
            $selectFields = implode(', ', $fields);
        }

        $sql = "SELECT $selectFields FROM " . self::$table;
        [$where, $params] = self::serverListConditions(
            $search,
            $ownerId,
            $excludeOwnerId,
            $nodeId,
            $realmId,
            $spellId,
            $serverId,
            $uuid,
            $uuidShort,
            $externalId,
            $status,
            $locationId,
            $allowedNodeIds,
            $isSystem,
        );
        if ($statusFilter !== null && isset(self::STATUS_FILTERS[$statusFilter])) {
            $where[] = '(' . self::STATUS_FILTERS[$statusFilter] . ')';
        }

        if (!empty($where)) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }

        // Security: only known columns may reach the ORDER BY clause.
        if (!in_array($sortBy, ['id', 'name', 'created_at', 'updated_at'], true)) {
            $sortBy = 'id';
        }
        $sortOrder = strtoupper($sortOrder) === 'DESC' ? 'DESC' : 'ASC';

        $sql .= " ORDER BY $sortBy $sortOrder";
        $offset = max(0, ($page - 1) * $limit);
        $sql .= ' LIMIT :limit OFFSET :offset';

        $stmt = $pdo->prepare($sql);

        // Bind parameters
        foreach ($params as $key => $value) {
            $stmt->bindValue(':' . $key, $value, \PDO::PARAM_STR);
        }
        $stmt->bindValue(':limit', (int) $limit, \PDO::PARAM_INT);
        $stmt->bindValue(':offset', (int) $offset, \PDO::PARAM_INT);

        $stmt->execute();

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Update a server by UUID.
     */
    public static function updateServer(string $uuid, array $data): bool
    {
        try {
            if (empty($data)) {
                App::getInstance(true)->getLogger()->error('No data to update');

                return false;
            }
            // Prevent updating primary key/id
            if (isset($data['uuid'])) {
                unset($data['uuid']);
            }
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
            $sql = 'UPDATE ' . self::$table . ' SET ' . $set . ' WHERE uuid = :uuid';
            $stmt = $pdo->prepare($sql);
            $data['uuid'] = $uuid;

            return $stmt->execute($data);
        } catch (\PDOException $e) {
            App::getInstance(true)->getLogger()->error('Failed to update server: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * Update a server by ID.
     */
    public static function updateServerById(int $id, array $data, ?\PDO $pdo = null): bool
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
            // Plugins may unsuspend by flipping the flag only: the end date must not apply to a later suspension.
            if (isset($data['suspended']) && (int) $data['suspended'] === 0 && in_array('suspension_expires_at', $columns, true)) {
                $data['suspension_expires_at'] = null;
            }
            $missing = array_diff(array_keys($data), $columns);
            if (!empty($missing)) {
                App::getInstance(true)->getLogger()->error('Missing fields: ' . implode(', ', $missing));

                return false;
            }
            $pdo ??= Database::getPdoConnection();
            $fields = array_keys($data);
            if (empty($fields)) {
                App::getInstance(true)->getLogger()->error('No fields to update');

                return false;
            }
            $set = implode(', ', array_map(fn ($f) => "`$f` = :$f", $fields));
            $sql = 'UPDATE ' . self::$table . ' SET ' . $set . ' WHERE id = :id';
            $stmt = $pdo->prepare($sql);
            $data['id'] = $id;

            $result = $stmt->execute($data);
            if (!$result) {
                $errorInfo = $stmt->errorInfo();
                App::getInstance(true)->getLogger()->error('Failed to update server: ' . ($errorInfo[2] ?? 'Unknown error') . ' | SQL: ' . $sql . ' | Data: ' . \App\Helpers\LogRedactor::json($data));

                return false;
            }

            return true;
        } catch (\PDOException $e) {
            App::getInstance(true)->getLogger()->error('Failed to update server: ' . $e->getMessage() . ' | Code: ' . $e->getCode());

            return false;
        }
    }

    /**
     * Hard-delete a server.
     *
     * @param (callable(\PDO): bool)|null $inTransaction runs in the delete transaction before the
     *                                                   server row goes; returning false rolls it back
     */
    public static function hardDeleteServer(int $id, ?callable $inTransaction = null): bool
    {
        if ($id <= 0) {
            return false;
        }

        $pdo = Database::getPdoConnection();
        $pdo->beginTransaction();
        try {
            if (!Allocation::unassignAllByServerId($id, $pdo)) {
                $pdo->rollBack();

                return false;
            }
            if (!Mount::deletePivotLinksForMountable(Mount::MOUNTABLE_SERVER, $id, $pdo)) {
                $pdo->rollBack();

                return false;
            }
            if ($inTransaction !== null && !$inTransaction($pdo)) {
                $pdo->rollBack();

                return false;
            }
            $stmt = $pdo->prepare('DELETE FROM ' . self::$table . ' WHERE id = :id');
            if (!$stmt->execute(['id' => $id])) {
                $pdo->rollBack();

                return false;
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            App::getInstance(true)->getLogger()->error('hardDeleteServer transaction failed for id ' . $id . ': ' . $e->getMessage());

            return false;
        }

        try {
            Allocation::cleanupOrphans();
        } catch (\Throwable $e) {
            App::getInstance(true)->getLogger()->error('cleanupOrphans after server delete failed: ' . $e->getMessage());
        }

        return true;
    }

    /**
     * Get server with related data (owner, node, realm, spell).
     */
    public static function getServerWithRelations(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $pdo = Database::getPdoConnection();
        $sql = 'SELECT s.*, 
                       u.username as owner_username, u.email as owner_email,
                       n.name as node_name, n.location_id as node_location_id,
                       r.name as realm_name, r.description as realm_description,
                       sp.name as spell_name, sp.description as spell_description
                FROM ' . self::$table . ' s
                LEFT JOIN featherpanel_users u ON s.owner_id = u.id
                LEFT JOIN featherpanel_nodes n ON s.node_id = n.id
                LEFT JOIN featherpanel_realms r ON s.realms_id = r.id
                LEFT JOIN featherpanel_spells sp ON s.spell_id = sp.id
                WHERE s.id = :id LIMIT 1';
        $stmt = $pdo->prepare($sql);
        $stmt->execute(['id' => $id]);

        return $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * Get all servers with related data.
     */
    public static function getAllServersWithRelations(): array
    {
        $pdo = Database::getPdoConnection();
        $sql = 'SELECT s.*, 
                       u.username as owner_username, u.email as owner_email,
                       n.name as node_name, n.location_id as node_location_id,
                       r.name as realm_name, r.description as realm_description,
                       sp.name as spell_name, sp.description as spell_description
                FROM ' . self::$table . ' s
                LEFT JOIN featherpanel_users u ON s.owner_id = u.id
                LEFT JOIN featherpanel_nodes n ON s.node_id = n.id
                LEFT JOIN featherpanel_realms r ON s.realms_id = r.id
                LEFT JOIN featherpanel_spells sp ON s.spell_id = sp.id';
        $stmt = $pdo->query($sql);

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Get the total number of servers.
     *
     * @param int|null $excludeOwnerId Exclude servers owned by this user ID (optional)
     * @param string|null $status Filter by server status (optional)
     */
    public static function getCount(
        string $search = '',
        ?int $ownerId = null,
        ?int $nodeId = null,
        ?int $realmId = null,
        ?int $spellId = null,
        ?int $excludeOwnerId = null,
        ?int $serverId = null,
        ?string $uuid = null,
        ?string $uuidShort = null,
        ?string $externalId = null,
        ?string $status = null,
        ?int $locationId = null,
        ?array $allowedNodeIds = null,
        ?bool $isSystem = null,
    ): int {
        $pdo = Database::getPdoConnection();
        $sql = 'SELECT COUNT(*) FROM ' . self::$table;
        [$where, $params] = self::serverListConditions(
            $search,
            $ownerId,
            $excludeOwnerId,
            $nodeId,
            $realmId,
            $spellId,
            $serverId,
            $uuid,
            $uuidShort,
            $externalId,
            $status,
            $locationId,
            $allowedNodeIds,
            $isSystem,
        );
        if (!empty($where)) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }

        $stmt = $pdo->prepare($sql);
        if (!empty($params)) {
            $stmt->execute($params);
        } else {
            $stmt->execute();
        }

        return (int) $stmt->fetchColumn();
    }

    /**
     * Count each admin status category against the same filters as the unpaginated search.
     *
     * @return array<string, int>
     */
    public static function getStatusCounts(
        string $search = '',
        ?int $ownerId = null,
        ?int $nodeId = null,
        ?int $realmId = null,
        ?int $spellId = null,
        ?int $serverId = null,
        ?string $uuid = null,
        ?string $uuidShort = null,
        ?string $externalId = null,
        ?int $locationId = null,
        ?array $allowedNodeIds = null,
        ?bool $isSystem = null,
    ): array {
        [$where, $params] = self::serverListConditions(
            $search,
            $ownerId,
            null,
            $nodeId,
            $realmId,
            $spellId,
            $serverId,
            $uuid,
            $uuidShort,
            $externalId,
            null,
            $locationId,
            $allowedNodeIds,
            $isSystem,
        );
        $columns = [];
        foreach (self::STATUS_FILTERS as $key => $condition) {
            $columns[] = 'COUNT(CASE WHEN ' . $condition . ' THEN 1 END) AS `' . $key . '`';
        }

        $sql = 'SELECT ' . implode(', ', $columns) . ' FROM ' . self::$table;
        if ($where !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }

        $stmt = Database::getPdoConnection()->prepare($sql);
        $stmt->execute($params);

        return array_map('intval', $stmt->fetch(\PDO::FETCH_ASSOC));
    }

    /**
     * Get table columns.
     */
    public static function getColumns(): array
    {
        return Database::getTableColumnDefinitions(self::$table);
    }

    /**
     * Generate a UUID for a new server.
     */
    public static function generateUuid(): string
    {
        return sprintf(
            '%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
            mt_rand(0, 0xFFFF),
            mt_rand(0, 0xFFFF),
            mt_rand(0, 0xFFFF),
            mt_rand(0, 0x0FFF) | 0x4000,
            mt_rand(0, 0x3FFF) | 0x8000,
            mt_rand(0, 0xFFFF),
            mt_rand(0, 0xFFFF),
            mt_rand(0, 0xFFFF)
        );
    }

    /**
     * Generate a UUID Short for a new server.
     */
    public static function generateUuidShort(): string
    {
        return sprintf('%08x', mt_rand(0, 0xFFFFFFFF));
    }

    /**
     * Reset server statuses for a node after the daemon (re)booted.
     *
     * Runtime states are cleared (the daemon reports fresh ones right after), but an install that
     * was still running when the daemon went away can never complete, so it is marked as
     * install_failed. Servers that already failed to install or are suspended keep their status.
     *
     * @return bool True if successful, false otherwise
     */
    public static function resetAllServerStatuses(int $nodeId): bool
    {
        try {
            $pdo = Database::getPdoConnection();
            $preserved = array_merge(self::INSTALL_FAILED_STATUSES, ['suspended']);
            $placeholders = [];
            foreach ($preserved as $i => $status) {
                $placeholders[] = ':preserved_' . $i;
            }

            $stmt = $pdo->prepare(
                'UPDATE ' . self::$table . ' SET `status` = CASE WHEN `status` = :installing THEN :install_failed ELSE NULL END'
                . ' WHERE node_id = :node_id AND (`status` IS NULL OR `status` NOT IN (' . implode(', ', $placeholders) . '))'
            );
            $stmt->bindValue(':installing', self::STATUS_INSTALLING, \PDO::PARAM_STR);
            $stmt->bindValue(':install_failed', self::STATUS_INSTALL_FAILED, \PDO::PARAM_STR);
            $stmt->bindValue(':node_id', $nodeId, \PDO::PARAM_INT);
            foreach ($preserved as $i => $status) {
                $stmt->bindValue(':preserved_' . $i, $status, \PDO::PARAM_STR);
            }

            return $stmt->execute();
        } catch (\Exception $e) {
            App::getInstance(true)->getLogger()->error('Failed to reset server statuses: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * Update a server's status.
     *
     * @param int $serverId The server ID
     * @param string|null $status The new status
     *
     * @return bool True if successful, false otherwise
     */
    public static function updateServerStatus(int $serverId, ?string $status): bool
    {
        try {
            $pdo = Database::getPdoConnection();
            $stmt = $pdo->prepare('UPDATE ' . self::$table . ' SET `status` = :status WHERE id = :server_id');
            $stmt->bindValue(':status', $status, \PDO::PARAM_STR);
            $stmt->bindValue(':server_id', $serverId, \PDO::PARAM_INT);

            return $stmt->execute();
        } catch (\Exception $e) {
            App::getInstance(true)->getLogger()->error('Failed to update server status: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * Mark a server as installing after a reinstall was accepted by the daemon.
     *
     * The update is skipped when the daemon already reported the install result after $since
     * (installed_at is written by the install callback), so a fast install cannot be overwritten.
     *
     * @param int $serverId The server ID
     * @param \DateTimeImmutable $since When the reinstall request was sent
     *
     * @return bool True if successful, false otherwise
     */
    public static function markInstalling(int $serverId, \DateTimeImmutable $since): bool
    {
        try {
            $pdo = Database::getPdoConnection();
            $stmt = $pdo->prepare(
                'UPDATE ' . self::$table . ' SET `status` = :status'
                . ' WHERE id = :server_id AND (`status` IS NULL OR `status` <> :suspended)'
                . ' AND (`installed_at` IS NULL OR `installed_at` < :since)'
            );
            $stmt->bindValue(':status', self::STATUS_INSTALLING, \PDO::PARAM_STR);
            $stmt->bindValue(':suspended', 'suspended', \PDO::PARAM_STR);
            $stmt->bindValue(':since', $since->format('Y-m-d H:i:s'), \PDO::PARAM_STR);
            $stmt->bindValue(':server_id', $serverId, \PDO::PARAM_INT);

            return $stmt->execute();
        } catch (\Exception $e) {
            App::getInstance(true)->getLogger()->error('Failed to mark server as installing: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * Update a server's installation status and timestamp.
     *
     * @param int $serverId The server ID
     * @param string $status The new status
     * @param \DateTimeImmutable|null $installedAt The installation timestamp (optional)
     *
     * @return bool True if successful, false otherwise
     */
    public static function updateServerInstallationStatus(int $serverId, string $status, ?\DateTimeImmutable $installedAt = null): bool
    {
        try {
            $pdo = Database::getPdoConnection();
            $stmt = $pdo->prepare('UPDATE ' . self::$table . ' SET `status` = :status, `installed_at` = :installed_at WHERE id = :server_id');
            $stmt->bindValue(':status', $status, \PDO::PARAM_STR);

            // Use provided timestamp or current time
            $timestamp = $installedAt ? $installedAt->format('Y-m-d H:i:s') : date('Y-m-d H:i:s');
            $stmt->bindValue(':installed_at', $timestamp, \PDO::PARAM_STR);
            $stmt->bindValue(':server_id', $serverId, \PDO::PARAM_INT);

            return $stmt->execute();
        } catch (\Exception $e) {
            App::getInstance(true)->getLogger()->error('Failed to update server installation status: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * Get the count of servers based on conditions.
     */
    public static function count(array $conditions): int
    {
        if (Database::unknownColumns(self::$table, $conditions) !== []) {
            return 0;
        }
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM ' . self::$table . ' WHERE ' . implode(' AND ', array_map(fn ($k) => "`$k` = :$k", array_keys($conditions))));
        $stmt->execute($conditions);

        return (int) $stmt->fetchColumn();
    }

    /** @return array{list<string>, array<string, int|string>} */
    private static function serverListConditions(
        string $search,
        ?int $ownerId,
        ?int $excludeOwnerId,
        ?int $nodeId,
        ?int $realmId,
        ?int $spellId,
        ?int $serverId,
        ?string $uuid,
        ?string $uuidShort,
        ?string $externalId,
        ?string $status,
        ?int $locationId,
        ?array $allowedNodeIds = null,
        ?bool $isSystem = null,
    ): array {
        $where = [];
        $params = [];

        if ($search !== '') {
            $where[] = '(name LIKE :search OR description LIKE :search_description)';
            $params['search'] = $params['search_description'] = '%' . $search . '%';
        }

        if ($ownerId !== null) {
            $where[] = 'owner_id = :owner_id';
            $params['owner_id'] = $ownerId;
        }

        if ($excludeOwnerId !== null) {
            // System servers have no owner (NULL) and are not "owned by" the excluded user either.
            $where[] = '(owner_id IS NULL OR owner_id != :exclude_owner_id)';
            $params['exclude_owner_id'] = $excludeOwnerId;
        }

        if ($isSystem !== null) {
            $where[] = $isSystem ? 'is_system = 1' : 'is_system = 0';
        }

        if ($nodeId !== null) {
            $where[] = 'node_id = :node_id';
            $params['node_id'] = $nodeId;
        }

        if ($realmId !== null) {
            $where[] = 'realms_id = :realms_id';
            $params['realms_id'] = $realmId;
        }

        if ($spellId !== null) {
            $where[] = 'spell_id = :spell_id';
            $params['spell_id'] = $spellId;
        }

        if ($serverId !== null) {
            $where[] = 'id = :server_id';
            $params['server_id'] = $serverId;
        }

        if ($uuid !== null && $uuid !== '') {
            $where[] = 'uuid = :uuid';
            $params['uuid'] = $uuid;
        }

        if ($uuidShort !== null && $uuidShort !== '') {
            $where[] = 'uuidShort = :uuid_short';
            $params['uuid_short'] = $uuidShort;
        }

        if ($externalId !== null && $externalId !== '') {
            $where[] = 'external_id = :external_id';
            $params['external_id'] = $externalId;
        }

        if ($status !== null && $status !== '') {
            $where[] = 'status = :status';
            $params['status'] = $status;
        }

        if ($locationId !== null) {
            $where[] = 'node_id IN (SELECT id FROM featherpanel_nodes WHERE location_id = :location_id)';
            $params['location_id'] = $locationId;
        }

        if ($allowedNodeIds !== null) {
            $allowedNodeIds = array_values(array_unique(array_filter(array_map('intval', $allowedNodeIds), static fn (int $id): bool => $id > 0)));
            if ($allowedNodeIds === []) {
                $where[] = '1=0';
            } else {
                $holders = [];
                foreach ($allowedNodeIds as $index => $nodeId) {
                    $key = 'allowed_node_' . $index;
                    $holders[] = ':' . $key;
                    $params[$key] = $nodeId;
                }
                $where[] = 'node_id IN (' . implode(',', $holders) . ')';
            }
        }

        return [$where, $params];
    }

    /**
     * Sanitize data for logging (remove sensitive fields).
     */
    private static function sanitizeDataForLogging(array $data): array
    {
        $sensitiveFields = ['password', 'remember_token', 'two_fa_key'];
        $sanitized = $data;

        foreach ($sensitiveFields as $field) {
            if (isset($sanitized[$field])) {
                $sanitized[$field] = '[REDACTED]';
            }
        }

        return $sanitized;
    }
}
