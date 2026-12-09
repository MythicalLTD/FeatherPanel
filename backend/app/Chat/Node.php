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
use App\Cache\Cache;
use Symfony\Component\Yaml\Yaml;
use App\Helpers\DaemonCapabilities;

/**
 * Node service/model for CRUD operations on the featherpanel_nodes table.
 */
class Node
{
    /**
     * Backends accepted for the allocation firewall. FeatherWings reserves
     * nftables, ufw and firewalld for later versions, so they are not offered.
     */
    public const ALLOCATION_FIREWALL_BACKENDS = ['auto', 'iptables'];

    /**
     * @var string The nodes table name
     */
    private static string $table = 'featherpanel_nodes';

    /**
     * Whitelist of allowed field names for SQL queries to prevent injection.
     */
    private static array $allowedFields = [
        'id',
        'uuid',
        'name',
        'description',
        'location_id',
        'fqdn',
        'public',
        'scheme',
        'behind_proxy',
        'maintenance_mode',
        'memory',
        'memory_overallocate',
        'disk',
        'disk_overallocate',
        'upload_size',
        'daemon_token_id',
        'daemon_token',
        'daemonListen',
        'daemonSFTP',
        'fastdl_port',
        'wings_check_install_exit_code',
        'wings_cpu_shares',
        'allocation_firewall_enabled',
        'allocation_firewall_backend',
        'daemonBase',
        'daemon_type',
        'public_ip_v4',
        'public_ip_v6',
        'sftp_subdomain',
    ];

    /**
     * Get the name of the table.
     */
    public static function getTableName(): string
    {
        return self::$table;
    }

    /**
     * Validate required fields and types for node creation/update.
     */
    public static function validateNodeData(array $data, array $requiredFields = []): array
    {
        $errors = [];

        // Check required fields
        foreach ($requiredFields as $field) {
            if (!isset($data[$field]) || !is_scalar($data[$field]) || trim((string) $data[$field]) === '') {
                $errors[] = "Missing required field: $field";
            }
        }

        // Type and format validations
        if (isset($data['uuid']) && (!is_string($data['uuid']) || !self::isValidUuid($data['uuid']))) {
            $errors[] = 'Invalid UUID format';
        }

        if (isset($data['name']) && (!is_string($data['name']) || strlen($data['name']) > 100)) {
            $errors[] = 'Name must be a string with maximum 100 characters';
        }

        if (isset($data['fqdn']) && !is_string($data['fqdn'])) {
            $errors[] = 'FQDN must be a string';
        }

        if (isset($data['location_id']) && (!is_numeric($data['location_id']) || (int) $data['location_id'] <= 0)) {
            $errors[] = 'Location ID must be a positive number';
        }

        if (isset($data['memory']) && (!is_numeric($data['memory']) || (int) $data['memory'] < 0)) {
            $errors[] = 'Memory must be a non-negative number';
        }

        if (isset($data['disk']) && (!is_numeric($data['disk']) || (int) $data['disk'] < 0)) {
            $errors[] = 'Disk space must be a non-negative number';
        }

        if (isset($data['daemonListen']) && (!is_numeric($data['daemonListen']) || (int) $data['daemonListen'] < 1)) {
            $errors[] = 'Daemon port must be a positive number';
        }

        if (isset($data['daemonSFTP']) && (!is_numeric($data['daemonSFTP']) || (int) $data['daemonSFTP'] < 1)) {
            $errors[] = 'Daemon SFTP port must be a positive number';
        }

        if (isset($data['fastdl_port']) && (!is_numeric($data['fastdl_port']) || (int) $data['fastdl_port'] < 1 || (int) $data['fastdl_port'] > 65535)) {
            $errors[] = 'FastDL port must be a number between 1 and 65535';
        }

        if (isset($data['wings_cpu_shares']) && (!is_numeric($data['wings_cpu_shares']) || (int) $data['wings_cpu_shares'] < 0 || (int) $data['wings_cpu_shares'] > 262144)) {
            $errors[] = 'CPU shares must be a number between 0 and 262144';
        }

        if (array_key_exists('allocation_firewall_enabled', $data) && !in_array($data['allocation_firewall_enabled'], [0, 1, '0', '1', true, false], true)) {
            $errors[] = 'allocation_firewall_enabled must be a boolean';
        }

        if (array_key_exists('allocation_firewall_backend', $data) && !in_array($data['allocation_firewall_backend'], self::ALLOCATION_FIREWALL_BACKENDS, true)) {
            $errors[] = 'allocation_firewall_backend must be one of: ' . implode(', ', self::ALLOCATION_FIREWALL_BACKENDS);
        }

        if (isset($data['daemon_type']) && !DaemonCapabilities::isValidType((string) $data['daemon_type'])) {
            $errors[] = 'daemon_type must be one of: ' . implode(', ', DaemonCapabilities::VALID_TYPES);
        }

        if (isset($data['public_ip_v4']) && $data['public_ip_v4'] !== null && $data['public_ip_v4'] !== '') {
            if (!filter_var($data['public_ip_v4'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                $errors[] = 'public_ip_v4 must be a valid IPv4 address';
            }
        }

        if (isset($data['public_ip_v6']) && $data['public_ip_v6'] !== null && $data['public_ip_v6'] !== '') {
            if (!filter_var($data['public_ip_v6'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
                $errors[] = 'public_ip_v6 must be a valid IPv6 address';
            }
        }

        if (isset($data['sftp_subdomain']) && (!is_string($data['sftp_subdomain']) || !self::isValidSubdomain($data['sftp_subdomain']))) {
            $errors[] = 'SFTP subdomain must be a valid DNS hostname (alphanumeric, hyphens, dots only)';
        }

        return $errors;
    }

    /**
     * Create a new node.
     *
     * @param array $data Associative array of node fields
     *
     * @return int|false The new node's ID or false on failure
     */
    public static function createNode(array $data): int | false
    {
        // Required fields for node creation
        $required = [
            'uuid',
            'name',
            'fqdn',
            'location_id',
        ];

        $columns = self::getColumns();
        $columns = array_map(fn ($c) => $c['Field'], $columns);
        $missing = array_diff($required, $columns);
        if (!empty($missing)) {
            $sanitizedData = self::sanitizeDataForLogging($data);
            App::getInstance(true)->getLogger()->error('Missing required fields: ' . implode(', ', $missing) . ' for node: ' . $data['name'] . ' with data: ' . json_encode($sanitizedData));

            return false;
        }

        foreach ($required as $field) {
            if (!isset($data[$field])) {
                $sanitizedData = self::sanitizeDataForLogging($data);
                App::getInstance(true)->getLogger()->error('Missing required field: ' . $field . ' for node: ' . $data['name'] . ' with data: ' . json_encode($sanitizedData));

                return false;
            }

            // Special validation for different field types
            if ($field === 'location_id') {
                if (!is_numeric($data[$field]) || (int) $data[$field] <= 0) {
                    $sanitizedData = self::sanitizeDataForLogging($data);
                    App::getInstance(true)->getLogger()->error('Invalid location_id: ' . $data[$field] . ' for node: ' . $data['name'] . ' with data: ' . json_encode($sanitizedData));

                    return false;
                }
            } else {
                // String fields validation
                if (!is_string($data[$field]) || trim($data[$field]) === '') {
                    $sanitizedData = self::sanitizeDataForLogging($data);
                    App::getInstance(true)->getLogger()->error('Missing required field: ' . $field . ' for node: ' . $data['name'] . ' with data: ' . json_encode($sanitizedData));

                    return false;
                }
            }
        }

        // UUID validation (basic)
        if (!preg_match('/^[a-f0-9\-]{36}$/i', $data['uuid'])) {
            $sanitizedData = self::sanitizeDataForLogging($data);
            App::getInstance(true)->getLogger()->error('Invalid UUID: ' . $data['uuid'] . ' for node: ' . $data['name'] . ' with data: ' . json_encode($sanitizedData));

            return false;
        }

        // Validate location_id exists
        if (!Location::getById($data['location_id'])) {
            $sanitizedData = self::sanitizeDataForLogging($data);
            App::getInstance(true)->getLogger()->error('Invalid location_id: ' . $data['location_id'] . ' for node: ' . $data['name'] . ' with data: ' . json_encode($sanitizedData));

            return false;
        }

        // Convert boolean values to integers for database compatibility
        $booleanFields = ['public', 'behind_proxy', 'maintenance_mode', 'allocation_firewall_enabled'];
        foreach ($booleanFields as $field) {
            if (isset($data[$field])) {
                $data[$field] = $data[$field] ? 1 : 0;
            }
        }

        // Encrypt sensitive daemon credentials before storing
        if (isset($data['daemon_token_id']) && is_string($data['daemon_token_id']) && $data['daemon_token_id'] !== '') {
            $data['daemon_token_id'] = App::getInstance(true)->encryptValue($data['daemon_token_id']);
        }
        if (isset($data['daemon_token']) && is_string($data['daemon_token']) && $data['daemon_token'] !== '') {
            $data['daemon_token'] = App::getInstance(true)->encryptValue($data['daemon_token']);
        }

        if (isset($data['daemon_type'])) {
            $data['daemon_type'] = DaemonCapabilities::normalizeType((string) $data['daemon_type']);
        } else {
            $data['daemon_type'] = DaemonCapabilities::TYPE_FEATHERWINGS;
        }

        // Handle optional ID for migrations
        $hasId = isset($data['id']) && is_int($data['id']) && $data['id'] > 0;

        // Filter data to only include allowed fields
        $filteredData = array_intersect_key($data, array_flip(self::$allowedFields));

        $pdo = Database::getPdoConnection();
        $fields = array_keys($filteredData);
        $placeholders = array_map(fn ($f) => ':' . $f, $fields);
        $sql = 'INSERT INTO ' . self::$table . ' (`' . implode('`,`', $fields) . '`) VALUES (' . implode(',', $placeholders) . ')';
        $stmt = $pdo->prepare($sql);
        if ($stmt->execute($filteredData)) {
            return $hasId ? $filteredData['id'] : (int) $pdo->lastInsertId();
        }

        $sanitizedData = self::sanitizeDataForLogging($data);
        App::getInstance(true)->getLogger()->error('Failed to create node: ' . $sql . ' for node: ' . $data['name'] . ' with data: ' . json_encode($sanitizedData) . ' and error: ' . json_encode($stmt->errorInfo()));

        return false;
    }

    /**
     * Alias for createNode method.
     */
    public static function create(array $data): int | false
    {
        return self::createNode($data);
    }

    /**
     * Fetch a node by ID.
     */
    public static function getNodeById(int $id): ?array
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
     * Fetch nodes by IDs, keyed by id.
     *
     * @param int[] $ids
     *
     * @return array<int, array>
     */
    public static function getNodesByIds(array $ids): array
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
            $map[(int) $row['id']] = self::decryptSensitiveFields($row);
        }

        return $map;
    }

    /**
     * Fetch a node by UUID.
     */
    public static function getNodeByUuid(string $uuid): ?array
    {
        if (!preg_match('/^[a-f0-9\-]{36}$/i', $uuid)) {
            return null;
        }
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('SELECT * FROM ' . self::$table . ' WHERE uuid = :uuid LIMIT 1');
        $stmt->execute(['uuid' => $uuid]);

        $row = $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
        if ($row) {
            $row = self::decryptSensitiveFields($row);
        }

        return $row;
    }

    /**
     * Fetch a node by name.
     */
    public static function getNodeByName(string $name): ?array
    {
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('SELECT * FROM ' . self::$table . ' WHERE name = :name LIMIT 1');
        $stmt->execute(['name' => $name]);

        $row = $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
        if ($row) {
            $row = self::decryptSensitiveFields($row);
        }

        return $row;
    }

    /**
     * Fetch a node by FQDN.
     */
    public static function getNodeByFqdn(string $fqdn): ?array
    {
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('SELECT * FROM ' . self::$table . ' WHERE fqdn = :fqdn LIMIT 1');
        $stmt->execute(['fqdn' => $fqdn]);

        $row = $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
        if ($row) {
            $row = self::decryptSensitiveFields($row);
        }

        return $row;
    }

    /**
     * Fetch nodes by location ID.
     */
    public static function getNodesByLocationId(int $locationId): array
    {
        if ($locationId <= 0) {
            return [];
        }
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('SELECT * FROM ' . self::$table . ' WHERE location_id = :location_id ORDER BY name ASC');
        $stmt->execute(['location_id' => $locationId]);

        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $row = self::decryptSensitiveFields($row);
        }

        return $rows;
    }

    /**
     * Fetch all nodes with optional filtering.
     */
    public static function getAllNodes(): array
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
     * Search nodes with pagination and filtering.
     */
    public static function searchNodes(
        int $page = 1,
        int $limit = 10,
        string $search = '',
        array $fields = [],
        string $sortBy = 'name',
        string $sortOrder = 'ASC',
        ?int $locationId = null,
        ?int $excludeNodeId = null,
        ?array $allowedNodeIds = null,
    ): array {
        $pdo = Database::getPdoConnection();
        $offset = ($page - 1) * $limit;
        $params = [];

        $sql = 'SELECT n.*, l.name as location_name FROM ' . self::$table . ' n';
        $sql .= ' LEFT JOIN featherpanel_locations l ON n.location_id = l.id';
        $sql .= ' WHERE 1=1';

        if (!empty($search)) {
            $sql .= ' AND (n.name LIKE :search OR n.description LIKE :search OR n.fqdn LIKE :search)';
            $params['search'] = '%' . $search . '%';
        }

        if ($locationId !== null) {
            $sql .= ' AND n.location_id = :location_id';
            $params['location_id'] = $locationId;
        }

        if ($excludeNodeId !== null) {
            $sql .= ' AND n.id != :exclude_node_id';
            $params['exclude_node_id'] = $excludeNodeId;
        }

        if ($allowedNodeIds !== null) {
            $allowedNodeIds = array_values(array_unique(array_filter(array_map('intval', $allowedNodeIds), static fn (int $id): bool => $id > 0)));
            if ($allowedNodeIds === []) {
                $sql .= ' AND 1=0';
            } else {
                $holders = [];
                foreach ($allowedNodeIds as $index => $nodeId) {
                    $key = 'allowed_node_' . $index;
                    $holders[] = ':' . $key;
                    $params[$key] = $nodeId;
                }
                $sql .= ' AND n.id IN (' . implode(',', $holders) . ')';
            }
        }

        $sql .= ' ORDER BY n.' . self::sanitizeSortColumn($sortBy) . ' ' . (strtoupper($sortOrder) === 'DESC' ? 'DESC' : 'ASC');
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
     * Get total count of nodes with optional filtering.
     */
    public static function getNodesCount(
        string $search = '',
        ?int $locationId = null,
        ?int $excludeNodeId = null,
        ?array $allowedNodeIds = null,
    ): int {
        $pdo = Database::getPdoConnection();
        $params = [];

        $sql = 'SELECT COUNT(*) FROM ' . self::$table . ' WHERE 1=1';

        if (!empty($search)) {
            $sql .= ' AND (name LIKE :search OR description LIKE :search OR fqdn LIKE :search)';
            $params['search'] = '%' . $search . '%';
        }

        if ($locationId !== null) {
            $sql .= ' AND location_id = :location_id';
            $params['location_id'] = $locationId;
        }

        if ($excludeNodeId !== null) {
            $sql .= ' AND id != :exclude_node_id';
            $params['exclude_node_id'] = $excludeNodeId;
        }

        if ($allowedNodeIds !== null) {
            $allowedNodeIds = array_values(array_unique(array_filter(array_map('intval', $allowedNodeIds), static fn (int $id): bool => $id > 0)));
            if ($allowedNodeIds === []) {
                $sql .= ' AND 1=0';
            } else {
                $holders = [];
                foreach ($allowedNodeIds as $index => $nodeId) {
                    $key = 'allowed_node_' . $index;
                    $holders[] = ':' . $key;
                    $params[$key] = $nodeId;
                }
                $sql .= ' AND id IN (' . implode(',', $holders) . ')';
            }
        }

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Update a node by UUID.
     */
    public static function updateNode(string $uuid, array $data): bool
    {
        if (!self::isValidUuid($uuid)) {
            App::getInstance(true)->getLogger()->error('Invalid UUID: ' . $uuid . ' for node: ' . $data['name'] . ' with data: ' . \App\Helpers\LogRedactor::json($data));

            return false;
        }

        // Validate location_id if provided
        if (isset($data['location_id']) && !Location::getById($data['location_id'])) {
            App::getInstance(true)->getLogger()->error('Invalid location_id: ' . $data['location_id'] . ' for node: ' . $data['name'] . ' with data: ' . \App\Helpers\LogRedactor::json($data));

            return false;
        }

        // Convert boolean values to integers for database compatibility
        $booleanFields = ['public', 'behind_proxy', 'maintenance_mode', 'allocation_firewall_enabled'];
        foreach ($booleanFields as $field) {
            if (isset($data[$field])) {
                $data[$field] = $data[$field] ? 1 : 0;
            }
        }

        // Encrypt sensitive daemon credentials before storing
        if (isset($data['daemon_token_id']) && is_string($data['daemon_token_id']) && $data['daemon_token_id'] !== '') {
            $data['daemon_token_id'] = App::getInstance(true)->encryptValue($data['daemon_token_id']);
        }
        if (isset($data['daemon_token']) && is_string($data['daemon_token']) && $data['daemon_token'] !== '') {
            $data['daemon_token'] = App::getInstance(true)->encryptValue($data['daemon_token']);
        }

        if (isset($data['daemon_type'])) {
            $data['daemon_type'] = DaemonCapabilities::normalizeType((string) $data['daemon_type']);
        }

        // Filter data to only include allowed fields
        $filteredData = array_intersect_key($data, array_flip(self::$allowedFields));

        $pdo = Database::getPdoConnection();
        $fields = array_keys($filteredData);
        $set = array_map(fn ($f) => "`$f` = :$f", $fields);
        $sql = 'UPDATE ' . self::$table . ' SET ' . implode(',', $set) . ' WHERE uuid = :uuid';

        $params = $filteredData;
        $params['uuid'] = $uuid;

        $stmt = $pdo->prepare($sql);

        return $stmt->execute($params);
    }

    /**
     * Update a node by ID.
     */
    public static function updateNodeById(int $id, array $data): bool
    {
        if ($id <= 0) {
            App::getInstance(true)->getLogger()->error('Invalid ID: ' . $id . ' for node: ' . $data['name'] . ' with data: ' . \App\Helpers\LogRedactor::json($data));

            return false;
        }

        // Validate location_id if provided
        if (isset($data['location_id']) && !Location::getById($data['location_id'])) {
            App::getInstance(true)->getLogger()->error('Invalid location_id: ' . $data['location_id'] . ' for node: ' . $data['name'] . ' with data: ' . \App\Helpers\LogRedactor::json($data));

            return false;
        }

        // Convert boolean values to integers for database compatibility
        $booleanFields = ['public', 'behind_proxy', 'maintenance_mode', 'allocation_firewall_enabled'];
        foreach ($booleanFields as $field) {
            if (isset($data[$field])) {
                $data[$field] = $data[$field] ? 1 : 0;
            }
        }

        // Encrypt sensitive daemon credentials before storing
        if (isset($data['daemon_token_id']) && is_string($data['daemon_token_id']) && $data['daemon_token_id'] !== '') {
            $data['daemon_token_id'] = App::getInstance(true)->encryptValue($data['daemon_token_id']);
        }
        if (isset($data['daemon_token']) && is_string($data['daemon_token']) && $data['daemon_token'] !== '') {
            $data['daemon_token'] = App::getInstance(true)->encryptValue($data['daemon_token']);
        }

        if (isset($data['daemon_type'])) {
            $data['daemon_type'] = DaemonCapabilities::normalizeType((string) $data['daemon_type']);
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
     * Hard delete a node by ID.
     */
    public static function hardDeleteNode(int $id): bool
    {
        if ($id <= 0) {
            App::getInstance(true)->getLogger()->error('Invalid ID: ' . $id . ' for node:  with data: ' . $id);

            return false;
        }
        Mount::deletePivotLinksForMountable(Mount::MOUNTABLE_NODE, $id);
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
     * Generate a cryptographically secure UUID for nodes.
     */
    public static function generateUuid(): string
    {
        $data = random_bytes(16);
        $data[6] = chr(ord($data[6]) & 0x0F | 0x40);
        $data[8] = chr(ord($data[8]) & 0x3F | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }

    /**
     * Generate a daemon token ID (16 characters) using cryptographically secure random generation.
     */
    public static function generateDaemonTokenId(): string
    {
        $chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
        $tokenId = '';
        $randomBytes = random_bytes(16);
        for ($i = 0; $i < 16; ++$i) {
            $tokenId .= $chars[ord($randomBytes[$i]) % strlen($chars)];
        }

        return $tokenId;
    }

    /**
     * Generate a daemon token (64 characters) using cryptographically secure random generation.
     */
    public static function generateDaemonToken(): string
    {
        $chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
        $token = '';
        $randomBytes = random_bytes(64);
        for ($i = 0; $i < 64; ++$i) {
            $token .= $chars[ord($randomBytes[$i]) % strlen($chars)];
        }

        return $token;
    }

    /**
     * Validate UUID format.
     */
    public static function isValidUuid(string $uuid): bool
    {
        return (bool) preg_match('/^[a-f0-9\-]{36}$/i', $uuid);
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
     * Get the SFTP hostname for a node (subdomain or fallback to FQDN/IP).
     *
     * @param array $node Node data array
     *
     * @return string The hostname to use for SFTP connections
     */
    public static function getSftpHostname(array $node): string
    {
        // Priority 1: Use sftp_subdomain if configured
        if (!empty($node['sftp_subdomain'])) {
            return $node['sftp_subdomain'];
        }

        // Priority 2: Fallback to FQDN
        if (!empty($node['fqdn'])) {
            return $node['fqdn'];
        }

        // Priority 3: Fallback to public_ip_v4
        if (!empty($node['public_ip_v4'])) {
            return $node['public_ip_v4'];
        }

        // Priority 4: Fallback to public_ip_v6
        if (!empty($node['public_ip_v6'])) {
            return $node['public_ip_v6'];
        }

        // Ultimate fallback
        return 'localhost';
    }

    /**
     * Get node with location information.
     */
    public static function getNodeWithLocation(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('
			SELECT n.*, l.name as location_name, l.description as location_description 
			FROM ' . self::$table . ' n 
			LEFT JOIN featherpanel_locations l ON n.location_id = l.id 
			WHERE n.id = :id LIMIT 1
		');
        $stmt->execute(['id' => $id]);

        $row = $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
        if ($row) {
            $row = self::decryptSensitiveFields($row);
        }

        return $row;
    }

    /**
     * Get all nodes with location information.
     */
    public static function getAllNodesWithLocation(): array
    {
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('
			SELECT n.*, l.name as location_name, l.description as location_description 
			FROM ' . self::$table . ' n 
			LEFT JOIN featherpanel_locations l ON n.location_id = l.id 
			ORDER BY n.name ASC
		');
        $stmt->execute();

        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $row = self::decryptSensitiveFields($row);
        }

        return $rows;
    }

    public static function getNodeByWingsAuth(string $tokenId, string $tokenSecret): ?array
    {
        try {
            if ($tokenId === '' || $tokenSecret === '') {
                return null;
            }

            // Cache only the matched node ID (never tokens) to skip full-table decrypt scans
            $cacheKey = 'wings_auth_node:' . hash('sha256', $tokenId . "\0" . $tokenSecret);
            $cachedNodeId = Cache::get($cacheKey);
            if (is_numeric($cachedNodeId) && (int) $cachedNodeId > 0) {
                $cachedNode = self::getNodeById((int) $cachedNodeId);
                // getNodeById already decrypts tokens - compare plaintext
                if (
                    $cachedNode !== null
                    && hash_equals($tokenId, (string) ($cachedNode['daemon_token_id'] ?? ''))
                    && hash_equals($tokenSecret, (string) ($cachedNode['daemon_token'] ?? ''))
                ) {
                    return $cachedNode;
                }
                Cache::forget($cacheKey);
            }

            $pdo = Database::getPdoConnection();
            $stmt = $pdo->prepare('SELECT * FROM ' . self::$table);
            $stmt->execute();
            $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
            foreach ($rows as $row) {
                try {
                    $storedId = App::getInstance(true)->decryptValue($row['daemon_token_id'] ?? '');
                    $storedSecret = App::getInstance(true)->decryptValue($row['daemon_token'] ?? '');
                } catch (\Throwable) {
                    continue;
                }

                if (hash_equals($tokenId, (string) $storedId) && hash_equals($tokenSecret, (string) $storedSecret)) {
                    Cache::put($cacheKey, (int) $row['id'], 5);

                    return self::decryptSensitiveFields($row);
                }
            }
        } catch (\Throwable $e) {
            App::getInstance(true)->getLogger()->error('Wings auth fetch failed: ' . $e->getMessage());
        }

        return null;
    }

    public static function isWingsAuthValid(string $tokenId, string $tokenSecret): bool
    {
        return self::getNodeByWingsAuth($tokenId, $tokenSecret) !== null;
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
     * Panel-managed config values sent to the daemon through POST /api/update.
     * Mirrors the corresponding keys of generateWingsConfigYaml().
     *
     * @param array<string, mixed> $node
     *
     * @return array<string, mixed>
     */
    public static function buildPanelConfigurationPayload(array $node): array
    {
        $fqdn = (string) ($node['fqdn'] ?? 'localhost');

        return [
            'uuid' => (string) ($node['uuid'] ?? ''),
            'token_id' => (string) ($node['daemon_token_id'] ?? ''),
            'token' => (string) ($node['daemon_token'] ?? ''),
            'api' => [
                'host' => '0.0.0.0',
                'port' => (int) ($node['daemonListen'] ?? 8443),
                'ssl' => [
                    'enabled' => ($node['scheme'] ?? 'https') === 'https',
                    'cert' => '/etc/letsencrypt/live/' . $fqdn . '/fullchain.pem',
                    'key' => '/etc/letsencrypt/live/' . $fqdn . '/privkey.pem',
                ],
                'upload_limit' => (int) ($node['upload_size'] ?? 100),
            ],
            'system' => [
                'sftp' => [
                    'bind_port' => (int) ($node['daemonSFTP'] ?? 2022),
                ],
            ],
        ];
    }

    /**
     * Generate Wings config.yml content from node data.
     * Used by the panel to serve config to Wings via GET /api/remote/config (setup flow).
     *
     * @param array<string, mixed> $node Node record (must include uuid, daemon_token_id, daemon_token, daemonListen, scheme, fqdn, upload_size, daemonBase, daemonSFTP)
     * @param string $panelUrl Panel base URL (e.g. https://panel.example.com) for Wings to call back
     *
     * @return string YAML content for daemon config.yml
     */
    public static function generateWingsConfigYaml(array $node, string $panelUrl): string
    {
        $caps = DaemonCapabilities::fromNode($node);
        $defaults = $caps->defaults();

        $uuid = $node['uuid'] ?? '';
        $tokenId = $node['daemon_token_id'] ?? '';
        $token = $node['daemon_token'] ?? '';
        $port = (int) ($node['daemonListen'] ?? 8443);
        $scheme = ($node['scheme'] ?? 'https') === 'https';
        $fqdn = $node['fqdn'] ?? 'localhost';
        $uploadLimit = (int) ($node['upload_size'] ?? 100);
        $dataPath = $node['daemonBase'] ?? $defaults['daemon_base'];
        $sftpPort = (int) ($node['daemonSFTP'] ?? 2022);
        $fastdlPort = (int) ($node['fastdl_port'] ?? 80);
        if ($fastdlPort < 1 || $fastdlPort > 65535) {
            $fastdlPort = 80;
        }

        $remote = rtrim($panelUrl, '/');

        $yaml = "debug: false\n";
        $yaml .= 'uuid: ' . $uuid . "\n";
        $yaml .= 'token_id: ' . $tokenId . "\n";
        $yaml .= 'token: ' . $token . "\n";
        $yaml .= "api:\n";
        $yaml .= "  host: 0.0.0.0\n";
        $yaml .= '  port: ' . $port . "\n";
        $yaml .= "  ssl:\n";
        $yaml .= '    enabled: ' . ($scheme ? 'true' : 'false') . "\n";
        $yaml .= '    cert: /etc/letsencrypt/live/' . $fqdn . "/fullchain.pem\n";
        $yaml .= '    key: /etc/letsencrypt/live/' . $fqdn . "/privkey.pem\n";
        $yaml .= '  upload_limit: ' . $uploadLimit . "\n";
        $yaml .= "system:\n";
        $yaml .= '  data: ' . $dataPath . "\n";
        $yaml .= "  sftp:\n";
        $yaml .= '    bind_port: ' . $sftpPort . "\n";
        if ($caps->supports(DaemonCapabilities::FEATURE_FASTDL)) {
            $yaml .= "  fastdl:\n";
            $yaml .= "    enabled: false\n";
            $yaml .= '    bind_port: ' . $fastdlPort . "\n";
            $yaml .= '    public_hostname: ' . $fqdn . "\n";
            $yaml .= "    nginx_config_path: /etc/nginx/sites-available/featherwings-fastdl\n";
        }
        if ($caps->supports(DaemonCapabilities::FEATURE_INSTALL_EXIT_CODE)) {
            $yaml .= '  check_install_exit_code: ' . (!empty($node['wings_check_install_exit_code']) ? 'true' : 'false') . "\n";
        }
        if ($caps->supports(DaemonCapabilities::FEATURE_ALLOC_FIREWALL)) {
            $yaml .= "  allocation_firewall:\n";
            $yaml .= '    enabled: ' . (!empty($node['allocation_firewall_enabled']) ? 'true' : 'false') . "\n";
            $yaml .= '    backend: ' . self::allocationFirewallBackend($node) . "\n";
        }
        if ($caps->supports(DaemonCapabilities::FEATURE_CPU_SHARES)) {
            $yaml .= "docker:\n";
            $yaml .= '  cpu_shares: ' . max(0, (int) ($node['wings_cpu_shares'] ?? 1024)) . "\n";
        }
        $allowedMounts = Mount::getAllowedSourcesForNode((int) ($node['id'] ?? 0));
        $yaml .= rtrim(Yaml::dump(['allowed_mounts' => $allowedMounts], 3, 2, Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE)) . "\n";
        $yaml .= "remote: '" . $remote . "'\n";

        return $yaml;
    }

    /**
     * Backend written to system.allocation_firewall.backend for a node row.
     *
     * @param array<string, mixed> $node
     */
    public static function allocationFirewallBackend(array $node): string
    {
        $backend = strtolower(trim((string) ($node['allocation_firewall_backend'] ?? 'auto')));

        return in_array($backend, self::ALLOCATION_FIREWALL_BACKENDS, true) ? $backend : 'auto';
    }

    /**
     * Allowlist for ORDER BY column names in searchNodes(). $sortBy is not
     * currently passed through from any route (index() uses the defaults),
     * but validating it here closes the SQL injection vector defensively in
     * case that changes later, consistent with Spell::getColumns()/Mount.php.
     */
    private static function sanitizeSortColumn(string $sortBy): string
    {
        $allowed = ['id', 'uuid', 'name', 'fqdn', 'location_id', 'created_at', 'updated_at'];

        return in_array($sortBy, $allowed, true) ? $sortBy : 'name';
    }

    /**
     * Sanitize data for logging by excluding sensitive fields.
     */
    private static function sanitizeDataForLogging(array $data): array
    {
        $sensitiveFields = [
            'daemon_token',
            'daemon_token_id',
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
    private static function decryptSensitiveFields(array $row): array
    {
        try {
            if (isset($row['daemon_token_id']) && is_string($row['daemon_token_id']) && $row['daemon_token_id'] !== '') {
                $row['daemon_token_id'] = App::getInstance(true)->decryptValue($row['daemon_token_id']);
            }
            if (isset($row['daemon_token']) && is_string($row['daemon_token']) && $row['daemon_token'] !== '') {
                $row['daemon_token'] = App::getInstance(true)->decryptValue($row['daemon_token']);
            }
        } catch (\Throwable $e) {
            App::getInstance(true)->getLogger()->error('Failed to decrypt node sensitive fields: ' . $e->getMessage());
        }

        return $row;
    }
}
