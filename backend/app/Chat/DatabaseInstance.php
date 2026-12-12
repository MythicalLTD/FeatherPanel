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
 * DatabaseInstance service/model for CRUD operations on the featherpanel_databases table.
 */
class DatabaseInstance
{
    /**
     * @var string The databases table name
     */
    private static string $table = 'featherpanel_databases';

    /**
     * Whitelist of allowed field names for SQL queries to prevent injection.
     */
    private static array $allowedFields = [
        'id',
        'name',
        'node_id',
        'web_node_id',
        'database_type',
        'database_port',
        'database_username',
        'database_password',
        'database_host',
        'database_subdomain',
        'feathernest_settings',
    ];

    /**
     * Create a new database instance.
     *
     * @param array $data Associative array of database fields
     *
     * @return int|false The new database's ID or false on failure
     */
    public static function createDatabase(array $data): int | false
    {
        // Required fields for database creation
        $required = [
            'name',
            'database_type',
            'database_port',
            'database_username',
            'database_password',
            'database_host',
        ];

        $columns = self::getColumns();
        $columns = array_map(fn ($c) => $c['Field'], $columns);
        $missing = array_diff($required, $columns);
        if (!empty($missing)) {
            $sanitizedData = self::sanitizeDataForLogging($data);
            App::getInstance(true)->getLogger()->error('Missing required fields: ' . implode(', ', $missing) . ' for database: ' . $data['name'] . ' with data: ' . json_encode($sanitizedData));

            return false;
        }

        foreach ($required as $field) {
            if (!isset($data[$field])) {
                $sanitizedData = self::sanitizeDataForLogging($data);
                App::getInstance(true)->getLogger()->error('Missing required field: ' . $field . ' for database: ' . $data['name'] . ' with data: ' . json_encode($sanitizedData));

                return false;
            }

            // Special validation for different field types
            if ($field === 'database_port') {
                if (!is_numeric($data[$field]) || (int) $data[$field] < 1 || (int) $data[$field] > 65535) {
                    $sanitizedData = self::sanitizeDataForLogging($data);
                    App::getInstance(true)->getLogger()->error('Invalid database_port: ' . $data[$field] . ' for database: ' . $data['name'] . ' with data: ' . json_encode($sanitizedData));

                    return false;
                }
            } elseif ($field === 'database_type') {
                $allowedTypes = ['mysql', 'postgresql', 'mariadb', 'mongodb', 'redis', 'clickhouse', 'feathernest'];
                if (!in_array($data[$field], $allowedTypes)) {
                    $sanitizedData = self::sanitizeDataForLogging($data);
                    App::getInstance(true)->getLogger()->error('Invalid database_type: ' . $data[$field] . ' for database: ' . $data['name'] . ' with data: ' . json_encode($sanitizedData));

                    return false;
                }
            } else {
                // String fields validation
                if (!is_string($data[$field]) || trim($data[$field]) === '') {
                    $sanitizedData = self::sanitizeDataForLogging($data);
                    App::getInstance(true)->getLogger()->error('Missing required field: ' . $field . ' for database: ' . $data['name'] . ' with data: ' . json_encode($sanitizedData));

                    return false;
                }
            }
        }

        // Validate node_id if provided (optional for migration purposes)
        if (isset($data['node_id']) && $data['node_id'] !== null && $data['node_id'] !== '') {
            // Handle string '0' or empty string as not provided
            if ($data['node_id'] === '0' || $data['node_id'] === 0) {
                unset($data['node_id']);
            } elseif (!is_numeric($data['node_id']) || (int) $data['node_id'] <= 0) {
                $sanitizedData = self::sanitizeDataForLogging($data);
                App::getInstance(true)->getLogger()->error('Invalid node_id: ' . $data['node_id'] . ' for database: ' . $data['name'] . ' with data: ' . json_encode($sanitizedData));

                return false;
            } else {
                // Validate node_id exists
                if (!Node::getNodeById($data['node_id'])) {
                    $sanitizedData = self::sanitizeDataForLogging($data);
                    App::getInstance(true)->getLogger()->error('Invalid node_id: ' . $data['node_id'] . ' for database: ' . $data['name'] . ' with data: ' . json_encode($sanitizedData));

                    return false;
                }
            }
        } else {
            // Remove node_id from data if not provided
            unset($data['node_id']);
        }

        // Encrypt sensitive fields before storing
        if (isset($data['database_password']) && is_string($data['database_password']) && $data['database_password'] !== '') {
            $data['database_password'] = App::getInstance(true)->encryptValue($data['database_password']);
        }

        if (isset($data['database_subdomain']) && !self::isValidSubdomain($data['database_subdomain'])) {
            $sanitizedData = self::sanitizeDataForLogging($data);
            App::getInstance(true)->getLogger()->error('Invalid database_subdomain: ' . $data['database_subdomain'] . ' for database: ' . ($data['name'] ?? 'unknown') . ' with data: ' . json_encode($sanitizedData));

            return false;
        }

        // Build explicit fields and insert arrays (same pattern as Location.php)
        $fields = ['name', 'database_type', 'database_port', 'database_username', 'database_password', 'database_host'];
        $insert = [];
        foreach ($fields as $field) {
            $insert[$field] = $data[$field] ?? null;
        }

        // FeatherNest node settings (JSON)
        if (array_key_exists('feathernest_settings', $data)) {
            $fields[] = 'feathernest_settings';
            $insert['feathernest_settings'] = self::encodeSettings($data['feathernest_settings']);
        }

        // Add optional custom database subdomain (display hostname)
        if (array_key_exists('database_subdomain', $data)) {
            $fields[] = 'database_subdomain';
            $insert['database_subdomain'] = $data['database_subdomain'];
        }

        // Add node_id if provided
        if (isset($data['node_id']) && $data['node_id'] !== null && $data['node_id'] !== '') {
            $fields[] = 'node_id';
            $insert['node_id'] = $data['node_id'];
        }

        // Add web_node_id if provided (NULL = available to all web nodes)
        if (array_key_exists('web_node_id', $data)) {
            if ($data['web_node_id'] === null || $data['web_node_id'] === '') {
                $fields[] = 'web_node_id';
                $insert['web_node_id'] = null;
            } elseif (is_numeric($data['web_node_id']) && (int) $data['web_node_id'] > 0) {
                if (!WebNode::getWebNodeById((int) $data['web_node_id'])) {
                    $sanitizedData = self::sanitizeDataForLogging($data);
                    App::getInstance(true)->getLogger()->error('Invalid web_node_id: ' . $data['web_node_id'] . ' for database: ' . $data['name'] . ' with data: ' . json_encode($sanitizedData));

                    return false;
                }
                $fields[] = 'web_node_id';
                $insert['web_node_id'] = (int) $data['web_node_id'];
            }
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

        $sanitizedData = self::sanitizeDataForLogging($data);
        App::getInstance(true)->getLogger()->error('Failed to create database: ' . $sql . ' for database: ' . $data['name'] . ' with data: ' . json_encode($sanitizedData) . ' and error: ' . json_encode($stmt->errorInfo()));

        return false;
    }

    /**
     * Fetch a database by ID.
     */
    public static function getDatabaseById(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('SELECT * FROM ' . self::$table . ' WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $id]);

        $row = $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
        if ($row) {
            $row = self::decryptSensitiveFields($row);
        }

        return $row;
    }

    /**
     * Fetch databases by node ID.
     */
    public static function getDatabasesByNodeId(int $nodeId): array
    {
        if ($nodeId <= 0) {
            return [];
        }
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('SELECT * FROM ' . self::$table . ' WHERE node_id = :node_id ORDER BY name ASC');
        $stmt->execute(['node_id' => $nodeId]);

        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $row = self::decryptSensitiveFields($row);
        }

        return $rows;
    }

    /**
     * Fetch all databases with optional filtering.
     */
    public static function getAllDatabases(): array
    {
        $pdo = Database::getPdoConnection();
        $sql = 'SELECT * FROM ' . self::$table;

        $sql .= ' ORDER BY name ASC';
        $stmt = $pdo->prepare($sql);
        $stmt->execute();

        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $row = self::decryptSensitiveFields($row);
        }

        return $rows;
    }

    /**
     * Search databases with pagination and filtering.
     */
    public static function searchDatabases(
        int $page = 1,
        int $limit = 10,
        string $search = '',
        array $fields = [],
        string $sortBy = 'name',
        string $sortOrder = 'ASC',
        ?int $nodeId = null,
        ?array $allowedNodeIds = null,
        ?array $allowedWebNodeIds = null,
    ): array {
        $pdo = Database::getPdoConnection();
        $offset = ($page - 1) * $limit;
        $params = [];

        $sql = 'SELECT d.*, n.name as node_name FROM ' . self::$table . ' d';
        $sql .= ' LEFT JOIN featherpanel_nodes n ON d.node_id = n.id';
        $sql .= ' WHERE 1=1';

        if (!empty($search)) {
            $sql .= ' AND (d.name LIKE :search OR d.database_host LIKE :search)';
            $params['search'] = '%' . $search . '%';
        }

        if ($nodeId !== null) {
            $sql .= ' AND d.node_id = :node_id';
            $params['node_id'] = $nodeId;
        }
        $sql .= self::nodeScopeSql('d', $allowedNodeIds, $allowedWebNodeIds);

        // Security: only known columns may reach the ORDER BY clause.
        if (!in_array($sortBy, ['id', 'name', 'node_id', 'database_type', 'database_port', 'database_username', 'database_host', 'database_subdomain', 'created_at', 'updated_at'], true)) {
            $sortBy = 'name';
        }
        $sortOrder = strtoupper($sortOrder) === 'DESC' ? 'DESC' : 'ASC';

        $sql .= ' ORDER BY d.' . $sortBy . ' ' . $sortOrder;
        $sql .= ' LIMIT :limit OFFSET :offset';

        $stmt = $pdo->prepare($sql);
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value);
        }
        $stmt->bindValue('limit', $limit, \PDO::PARAM_INT);
        $stmt->bindValue('offset', $offset, \PDO::PARAM_INT);
        $stmt->execute();

        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $row = self::decryptSensitiveFields($row);
        }

        return $rows;
    }

    /**
     * Get total count of databases with optional filtering.
     */
    public static function getDatabasesCount(
        string $search = '',
        ?int $nodeId = null,
        ?array $allowedNodeIds = null,
        ?array $allowedWebNodeIds = null,
    ): int {
        $pdo = Database::getPdoConnection();
        $params = [];

        $sql = 'SELECT COUNT(*) FROM ' . self::$table . ' d WHERE 1=1';

        if (!empty($search)) {
            $sql .= ' AND (d.name LIKE :search OR d.database_host LIKE :search)';
            $params['search'] = '%' . $search . '%';
        }

        if ($nodeId !== null) {
            $sql .= ' AND d.node_id = :node_id';
            $params['node_id'] = $nodeId;
        }
        $sql .= self::nodeScopeSql('d', $allowedNodeIds, $allowedWebNodeIds);

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Update a database by ID.
     */
    public static function updateDatabase(int $id, array $data): bool
    {
        if ($id <= 0) {
            App::getInstance(true)->getLogger()->error('Invalid ID: ' . $id . ' for database update with data: ' . \App\Helpers\LogRedactor::json($data));

            return false;
        }

        // Validate node_id if present (null = all nodes / global host)
        if (array_key_exists('node_id', $data)) {
            if ($data['node_id'] !== null && $data['node_id'] !== '') {
                if (!is_numeric($data['node_id']) || (int) $data['node_id'] <= 0 || !Node::getNodeById((int) $data['node_id'])) {
                    App::getInstance(true)->getLogger()->error('Invalid node_id: ' . $data['node_id'] . ' for database update with data: ' . \App\Helpers\LogRedactor::json($data));

                    return false;
                }
            }
        }

        // Validate web_node_id if present (null = all web nodes)
        if (array_key_exists('web_node_id', $data)) {
            if ($data['web_node_id'] !== null && $data['web_node_id'] !== '') {
                if (!is_numeric($data['web_node_id']) || (int) $data['web_node_id'] <= 0 || !WebNode::getWebNodeById((int) $data['web_node_id'])) {
                    App::getInstance(true)->getLogger()->error('Invalid web_node_id: ' . $data['web_node_id'] . ' for database update with data: ' . \App\Helpers\LogRedactor::json($data));

                    return false;
                }
                $data['web_node_id'] = (int) $data['web_node_id'];
            } else {
                $data['web_node_id'] = null;
            }
        }

        // Validate database_type if provided
        if (isset($data['database_type'])) {
            $allowedTypes = ['mysql', 'postgresql', 'mariadb', 'mongodb', 'redis', 'clickhouse', 'feathernest'];
            if (!in_array($data['database_type'], $allowedTypes)) {
                App::getInstance(true)->getLogger()->error('Invalid database_type: ' . $data['database_type'] . ' for database update with data: ' . \App\Helpers\LogRedactor::json($data));

                return false;
            }
        }

        // Validate database_port if provided
        if (isset($data['database_port'])) {
            if (!is_numeric($data['database_port']) || (int) $data['database_port'] < 1 || (int) $data['database_port'] > 65535) {
                App::getInstance(true)->getLogger()->error('Invalid database_port: ' . $data['database_port'] . ' for database update with data: ' . \App\Helpers\LogRedactor::json($data));

                return false;
            }
        }

        // Encrypt sensitive fields before storing
        if (isset($data['database_password']) && is_string($data['database_password']) && $data['database_password'] !== '') {
            $data['database_password'] = App::getInstance(true)->encryptValue($data['database_password']);
        }

        if (isset($data['database_subdomain']) && !self::isValidSubdomain($data['database_subdomain'])) {
            App::getInstance(true)->getLogger()->error('Invalid database_subdomain: ' . $data['database_subdomain'] . ' for database update with data: ' . json_encode(self::sanitizeDataForLogging($data)));

            return false;
        }

        if (array_key_exists('feathernest_settings', $data)) {
            $data['feathernest_settings'] = self::encodeSettings($data['feathernest_settings']);
        }

        // Filter data to only include allowed fields
        $filteredData = array_intersect_key($data, array_flip(self::$allowedFields));

        $pdo = Database::getPdoConnection();
        $fields = array_keys($filteredData);
        $set = array_map(fn ($f) => "`$f` = :$f", $fields);
        $sql = 'UPDATE ' . self::$table . ' SET ' . implode(',', $set) . ' WHERE id = :id';

        $params = $filteredData;
        $params['id'] = $id;

        $stmt = $pdo->prepare($sql);

        return $stmt->execute($params);
    }

    /**
     * Hard delete a database by ID.
     */
    public static function hardDeleteDatabase(int $id): bool
    {
        if ($id <= 0) {
            App::getInstance(true)->getLogger()->error('Invalid ID: ' . $id . ' for database deletion');

            return false;
        }
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('DELETE FROM ' . self::$table . ' WHERE id = :id');

        return $stmt->execute(['id' => $id]);
    }

    /**
     * Get table columns information.
     */
    public static function getColumns(): array
    {
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('DESCRIBE ' . self::$table);
        $stmt->execute();

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Get database with node information.
     */
    public static function getDatabaseWithNode(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('
            SELECT d.*, n.name as node_name, n.description as node_description 
            FROM ' . self::$table . ' d 
            LEFT JOIN featherpanel_nodes n ON d.node_id = n.id 
            WHERE d.id = :id LIMIT 1
        ');
        $stmt->execute(['id' => $id]);

        $row = $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
        if ($row) {
            $row = self::decryptSensitiveFields($row);
        }

        return $row;
    }

    /**
     * Get all databases with node information.
     */
    public static function getAllDatabasesWithNode(): array
    {
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('
            SELECT d.*, n.name as node_name, n.description as node_description 
            FROM ' . self::$table . ' d 
            LEFT JOIN featherpanel_nodes n ON d.node_id = n.id 
            ORDER BY d.name ASC
        ');
        $stmt->execute();

        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $row = self::decryptSensitiveFields($row);
        }

        return $rows;
    }

    /**
     * Database hosts available for servers on a given Wings node:
     * global hosts (node_id NULL) plus hosts tied to that node.
     */
    public static function getDatabasesForServerNode(int $serverNodeId): array
    {
        if ($serverNodeId <= 0) {
            return [];
        }
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('
            SELECT d.*, n.name as node_name, n.description as node_description
            FROM ' . self::$table . ' d
            LEFT JOIN featherpanel_nodes n ON d.node_id = n.id
            WHERE d.node_id IS NULL OR d.node_id = :node_id
            ORDER BY d.name ASC
        ');
        $stmt->execute(['node_id' => $serverNodeId]);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $row = self::decryptSensitiveFields($row);
        }

        return $rows;
    }

    /**
     * Database hosts available for WebSpaces on a given web node:
     * global hosts (web_node_id NULL) plus hosts tied to that web node.
     *
     * @return list<array<string, mixed>>
     */
    public static function getDatabasesForWebNode(int $webNodeId): array
    {
        if ($webNodeId <= 0) {
            return [];
        }

        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('
            SELECT d.*, wn.name as web_node_name
            FROM ' . self::$table . ' d
            LEFT JOIN featherpanel_web_nodes wn ON d.web_node_id = wn.id
            WHERE (d.web_node_id IS NULL OR d.web_node_id = :web_node_id)
              AND d.database_type <> \'feathernest\'
            ORDER BY d.name ASC
        ');
        $stmt->execute(['web_node_id' => $webNodeId]);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $row = self::decryptSensitiveFields($row);
        }

        return $rows;
    }

    public static function count(array $conditions = []): int
    {
        if (Database::unknownColumns(self::$table, $conditions) !== []) {
            return 0;
        }
        $pdo = Database::getPdoConnection();
        if ($conditions === []) {
            $stmt = $pdo->query('SELECT COUNT(*) FROM ' . self::$table);

            return (int) $stmt->fetchColumn();
        }

        $stmt = $pdo->prepare('SELECT COUNT(*) FROM ' . self::$table . ' WHERE ' . implode(' AND ', array_map(fn ($k) => "`$k` = :$k", array_keys($conditions))));
        $stmt->execute($conditions);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Validate subdomain format according to RFC 1123 DNS hostname rules.
     *
     * @param string|null $subdomain The subdomain to validate
     *
     * @return bool True if valid or null, false otherwise
     */
    public static function isValidSubdomain(?string $subdomain): bool
    {
        if ($subdomain === null || $subdomain === '') {
            return true; // Null/empty is valid (optional field)
        }

        // DNS hostname validation:
        // - Length: 1-253 characters total
        // - Labels: separated by dots, each 1-63 characters
        // - Characters: alphanumeric and hyphens
        // - Cannot start or end with hyphen
        // - Case insensitive

        if (strlen($subdomain) > 253) {
            return false;
        }

        // RFC 1123 hostname pattern
        $pattern = '/^(?!-)(?:[a-zA-Z0-9-]{1,63}(?<!-)\.)*[a-zA-Z0-9-]{1,63}(?<!-)$/';

        return (bool) preg_match($pattern, $subdomain);
    }

    /**
     * Get the database hostname for a database instance (subdomain or fallback to host).
     *
     * @param array $database Database data array
     *
     * @return string The hostname to use for database connections
     */
    public static function getDatabaseHostname(array $database): string
    {
        if (!empty($database['database_subdomain'])) {
            return $database['database_subdomain'];
        }

        // Fallback to database_host
        return $database['database_host'] ?? 'localhost';
    }

    /**
     * SQL fragment that hides hosts bound to a node outside the allowed lists.
     * Hosts that are not bound to a node stay visible. A null list means no limit.
     *
     * @param list<int>|null $allowedNodeIds
     * @param list<int>|null $allowedWebNodeIds
     */
    private static function nodeScopeSql(string $alias, ?array $allowedNodeIds, ?array $allowedWebNodeIds): string
    {
        $sql = '';
        foreach ([['node_id', $allowedNodeIds], ['web_node_id', $allowedWebNodeIds]] as [$column, $allowed]) {
            if ($allowed === null) {
                continue;
            }
            $ids = array_values(array_unique(array_filter(array_map('intval', $allowed), static fn (int $id): bool => $id > 0)));
            $sql .= ' AND (' . $alias . '.' . $column . ' IS NULL'
                . ($ids === [] ? '' : ' OR ' . $alias . '.' . $column . ' IN (' . implode(',', $ids) . ')')
                . ')';
        }

        return $sql;
    }

    /**
     * Sanitize data for logging by excluding sensitive fields.
     */
    private static function sanitizeDataForLogging(array $data): array
    {
        $sensitiveFields = [
            'database_password',
        ];

        $sanitized = $data;
        foreach ($sensitiveFields as $field) {
            if (isset($sanitized[$field])) {
                $sanitized[$field] = '[REDACTED]';
            }
        }

        return $sanitized;
    }

    /**
     * Decrypt sensitive fields for application usage.
     */
    /**
     * Store FeatherNest settings as JSON (accepts an array or a JSON string).
     */
    private static function encodeSettings(mixed $settings): ?string
    {
        if ($settings === null || $settings === '') {
            return null;
        }
        if (is_string($settings)) {
            $settings = json_decode($settings, true);
        }

        return is_array($settings) ? (string) json_encode(\App\Services\FeatherNest\FeatherNestHost::normalizeSettings($settings)) : null;
    }

    private static function decryptSensitiveFields(array $row): array
    {
        try {
            if (isset($row['database_password']) && is_string($row['database_password']) && $row['database_password'] !== '') {
                $row['database_password'] = App::getInstance(true)->decryptValue($row['database_password']);
            }
        } catch (\Throwable $e) {
            App::getInstance(true)->getLogger()->error('Failed to decrypt database sensitive fields: ' . $e->getMessage());
        }

        return $row;
    }
}
