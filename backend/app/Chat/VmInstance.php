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

use App\Services\Backup\BackupFifoEviction;

class VmInstance
{
    private static string $table = 'featherpanel_vm_instances';

    /**
     * Paginated list of VM instances joined with node, plan, and user data.
     *
     * @return array<int, mixed>
     */
    /**
     * Whether an instance row is a system (infrastructure) VDS: owned by the panel, not by a user.
     */
    public static function isSystem(?array $instance): bool
    {
        return $instance !== null && (int) ($instance['is_system'] ?? 0) === 1;
    }

    public static function getAll(int $page = 1, int $limit = 25, ?string $search = null, ?array $allowedVmNodeIds = null, ?bool $isSystem = null): array
    {
        $pdo = Database::getPdoConnection();
        $offset = ($page - 1) * $limit;

        $whereParts = [];
        $params = [];

        if (!empty($search)) {
            $whereParts[] = '(i.hostname LIKE :search OR i.ip_address LIKE :search OR i.pve_node LIKE :search OR CAST(i.vmid AS CHAR) LIKE :search OR u.username LIKE :search OR u.email LIKE :search)';
            $params['search'] = '%' . $search . '%';
        }
        if ($isSystem !== null) {
            $whereParts[] = $isSystem ? 'i.is_system = 1' : 'i.is_system = 0';
        }
        if ($allowedVmNodeIds !== null) {
            $allowedVmNodeIds = array_values(array_unique(array_filter(array_map('intval', $allowedVmNodeIds), static fn (int $id): bool => $id > 0)));
            if ($allowedVmNodeIds === []) {
                $whereParts[] = '1=0';
            } else {
                $holders = [];
                foreach ($allowedVmNodeIds as $index => $nodeId) {
                    $key = 'allowed_vm_node_' . $index;
                    $holders[] = ':' . $key;
                    $params[$key] = $nodeId;
                }
                $whereParts[] = 'i.vm_node_id IN (' . implode(',', $holders) . ')';
            }
        }
        $where = $whereParts === [] ? '' : 'WHERE ' . implode(' AND ', $whereParts);

        $stmt = $pdo->prepare("
            SELECT
                i.*,
                n.name  AS node_name,
                n.fqdn  AS node_fqdn,
                NULL    AS plan_name,
                NULL    AS plan_memory,
                NULL    AS plan_cpus,
                NULL    AS plan_cores,
                NULL    AS plan_disk,
                u.username    AS user_username,
                u.email       AS user_email,
                u.first_name  AS user_first_name,
                u.last_name   AS user_last_name,
                u.avatar      AS user_avatar,
                ip.ip         AS ip_pool_address,
                ip.cidr       AS ip_pool_cidr,
                ip.gateway    AS ip_pool_gateway
            FROM featherpanel_vm_instances i
            LEFT JOIN featherpanel_vm_nodes n     ON n.id  = i.vm_node_id
            LEFT JOIN featherpanel_users u        ON u.uuid = i.user_uuid
            LEFT JOIN featherpanel_vm_ips ip      ON ip.id = i.vm_ip_id
            $where
            ORDER BY i.created_at DESC
            LIMIT :limit OFFSET :offset
        ");

        foreach ($params as $key => $val) {
            $stmt->bindValue(':' . $key, $val);
        }
        $stmt->bindValue(':limit', $limit, \PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, \PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * @param \PDO|null $pdo Optional connection (e.g. when inside a transaction)
     */
    public static function getById(int $id, ?\PDO $pdo = null): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $pdo = $pdo ?? Database::getPdoConnection();
        $stmt = $pdo->prepare('
            SELECT
                i.*,
                n.name  AS node_name,
                n.fqdn  AS node_fqdn,
                NULL    AS plan_name,
                u.username   AS user_username,
                u.email      AS user_email,
                u.first_name AS user_first_name,
                u.last_name  AS user_last_name,
                u.avatar     AS user_avatar,
                ip.ip        AS ip_pool_address,
                ip.cidr      AS ip_pool_cidr,
                ip.gateway   AS ip_pool_gateway
            FROM featherpanel_vm_instances i
            LEFT JOIN featherpanel_vm_nodes n ON n.id  = i.vm_node_id
            LEFT JOIN featherpanel_users u    ON u.uuid = i.user_uuid
            LEFT JOIN featherpanel_vm_ips ip  ON ip.id = i.vm_ip_id
            WHERE i.id = :id LIMIT 1
        ');
        $stmt->execute(['id' => $id]);

        return $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * Find an instance by the ID a billing system gave it (WHMCS service ID and the like).
     */
    public static function getByExternalId(string $externalId): ?array
    {
        $externalId = trim($externalId);
        if ($externalId === '') {
            return null;
        }
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('SELECT id FROM featherpanel_vm_instances WHERE external_id = :external_id LIMIT 1');
        $stmt->execute(['external_id' => $externalId]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : self::getById((int) $id, $pdo);
    }

    /**
     * Set or clear the external ID. Kept out of update() so only admin callers can change it.
     */
    public static function setExternalId(int $id, ?string $externalId): bool
    {
        $externalId = $externalId === null ? null : trim($externalId);
        if ($externalId === '') {
            $externalId = null;
        }
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('UPDATE featherpanel_vm_instances SET external_id = :external_id WHERE id = :id');

        return $stmt->execute(['external_id' => $externalId, 'id' => $id]);
    }

    public static function getByVmidAndNode(int $vmid, int $nodeId): ?array
    {
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('SELECT * FROM featherpanel_vm_instances WHERE vmid = :vmid AND vm_node_id = :node_id LIMIT 1');
        $stmt->execute(['vmid' => $vmid, 'node_id' => $nodeId]);

        return $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
    }

    public static function getByNodeId(int $nodeId): array
    {
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('SELECT * FROM featherpanel_vm_instances WHERE vm_node_id = :node_id ORDER BY vmid ASC');
        $stmt->execute(['node_id' => $nodeId]);

        return $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];
    }

    public static function countAll(?string $search = null, ?array $allowedVmNodeIds = null, ?bool $isSystem = null): int
    {
        $pdo = Database::getPdoConnection();

        $whereParts = [];
        $params = [];

        if (!empty($search)) {
            $whereParts[] = '(i.hostname LIKE :search OR i.ip_address LIKE :search OR i.pve_node LIKE :search OR CAST(i.vmid AS CHAR) LIKE :search OR u.username LIKE :search OR u.email LIKE :search)';
            $params['search'] = '%' . $search . '%';
        }
        if ($isSystem !== null) {
            $whereParts[] = $isSystem ? 'i.is_system = 1' : 'i.is_system = 0';
        }
        if ($allowedVmNodeIds !== null) {
            $allowedVmNodeIds = array_values(array_unique(array_filter(array_map('intval', $allowedVmNodeIds), static fn (int $id): bool => $id > 0)));
            if ($allowedVmNodeIds === []) {
                $whereParts[] = '1=0';
            } else {
                $holders = [];
                foreach ($allowedVmNodeIds as $index => $nodeId) {
                    $key = 'allowed_vm_node_' . $index;
                    $holders[] = ':' . $key;
                    $params[$key] = $nodeId;
                }
                $whereParts[] = 'i.vm_node_id IN (' . implode(',', $holders) . ')';
            }
        }
        $where = $whereParts === [] ? '' : 'WHERE ' . implode(' AND ', $whereParts);

        $stmt = $pdo->prepare("
            SELECT COUNT(*)
            FROM featherpanel_vm_instances i
            LEFT JOIN featherpanel_users u ON u.uuid = i.user_uuid
            $where
        ");
        $stmt->execute($params);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Paginated VM instances for a specific owner user UUID.
     *
     * @return array<int, mixed>
     */
    public static function getByUserUuid(string $userUuid, int $page = 1, int $limit = 25, ?string $search = null, ?array $allowedVmNodeIds = null): array
    {
        $pdo = Database::getPdoConnection();
        $offset = ($page - 1) * $limit;

        $where = 'WHERE i.user_uuid = :user_uuid';
        $params = ['user_uuid' => $userUuid];
        if ($allowedVmNodeIds !== null) {
            $allowedVmNodeIds = array_values(array_unique(array_filter(array_map('intval', $allowedVmNodeIds), static fn (int $id): bool => $id > 0)));
            if ($allowedVmNodeIds === []) {
                $where .= ' AND 1=0';
            } else {
                $holders = [];
                foreach ($allowedVmNodeIds as $index => $nodeId) {
                    $key = 'allowed_vm_node_' . $index;
                    $holders[] = ':' . $key;
                    $params[$key] = $nodeId;
                }
                $where .= ' AND i.vm_node_id IN (' . implode(',', $holders) . ')';
            }
        }

        if (!empty($search)) {
            $where .= ' AND (
                i.hostname LIKE :search
                OR i.ip_address LIKE :search
                OR i.pve_node LIKE :search
                OR CAST(i.vmid AS CHAR) LIKE :search
            )';
            $params['search'] = '%' . $search . '%';
        }

        $stmt = $pdo->prepare("
            SELECT
                i.*,
                n.name  AS node_name,
                n.fqdn  AS node_fqdn,
                u.username    AS user_username,
                u.email       AS user_email,
                u.first_name  AS user_first_name,
                u.last_name   AS user_last_name,
                u.avatar      AS user_avatar,
                ip.ip         AS ip_pool_address,
                ip.cidr       AS ip_pool_cidr,
                ip.gateway    AS ip_pool_gateway
            FROM featherpanel_vm_instances i
            LEFT JOIN featherpanel_vm_nodes n ON n.id = i.vm_node_id
            LEFT JOIN featherpanel_users u ON u.uuid = i.user_uuid
            LEFT JOIN featherpanel_vm_ips ip ON ip.id = i.vm_ip_id
            $where
            ORDER BY i.created_at DESC
            LIMIT :limit OFFSET :offset
        ");

        foreach ($params as $key => $val) {
            $stmt->bindValue(':' . $key, $val);
        }
        $stmt->bindValue(':limit', $limit, \PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, \PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];
    }

    public static function countByUserUuid(string $userUuid, ?string $search = null, ?array $allowedVmNodeIds = null): int
    {
        $pdo = Database::getPdoConnection();

        $where = 'WHERE i.user_uuid = :user_uuid';
        $params = ['user_uuid' => $userUuid];
        if ($allowedVmNodeIds !== null) {
            $allowedVmNodeIds = array_values(array_unique(array_filter(array_map('intval', $allowedVmNodeIds), static fn (int $id): bool => $id > 0)));
            if ($allowedVmNodeIds === []) {
                $where .= ' AND 1=0';
            } else {
                $holders = [];
                foreach ($allowedVmNodeIds as $index => $nodeId) {
                    $key = 'allowed_vm_node_' . $index;
                    $holders[] = ':' . $key;
                    $params[$key] = $nodeId;
                }
                $where .= ' AND i.vm_node_id IN (' . implode(',', $holders) . ')';
            }
        }

        if (!empty($search)) {
            $where .= ' AND (
                i.hostname LIKE :search
                OR i.ip_address LIKE :search
                OR i.pve_node LIKE :search
                OR CAST(i.vmid AS CHAR) LIKE :search
            )';
            $params['search'] = '%' . $search . '%';
        }

        $stmt = $pdo->prepare("
            SELECT COUNT(*)
            FROM featherpanel_vm_instances i
            $where
        ");
        $stmt->execute($params);

        return (int) $stmt->fetchColumn();
    }

    /** Returns ['running' => N, 'stopped' => N, ...] */
    public static function countByStatus(?array $allowedVmNodeIds = null): array
    {
        $pdo = Database::getPdoConnection();
        $sql = 'SELECT status, COUNT(*) AS cnt FROM featherpanel_vm_instances';
        $params = [];
        if ($allowedVmNodeIds !== null) {
            $allowedVmNodeIds = array_values(array_unique(array_filter(array_map('intval', $allowedVmNodeIds), static fn (int $id): bool => $id > 0)));
            if ($allowedVmNodeIds === []) {
                $sql .= ' WHERE 1=0';
            } else {
                $holders = [];
                foreach ($allowedVmNodeIds as $index => $nodeId) {
                    $key = 'allowed_vm_node_' . $index;
                    $holders[] = ':' . $key;
                    $params[$key] = $nodeId;
                }
                $sql .= ' WHERE vm_node_id IN (' . implode(',', $holders) . ')';
            }
        }
        $sql .= ' GROUP BY status';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $result = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $result[$row['status']] = (int) $row['cnt'];
        }

        return $result;
    }

    /**
     * @param \PDO|null $pdo Optional connection (e.g. when inside a transaction)
     */
    public static function updateStatus(int $id, string $status, ?\PDO $pdo = null): bool
    {
        $allowed = ['running', 'stopped', 'suspended', 'creating', 'deleting', 'error', 'unknown'];
        if (!in_array($status, $allowed, true)) {
            return false;
        }
        $pdo = $pdo ?? Database::getPdoConnection();
        $stmt = $pdo->prepare('UPDATE featherpanel_vm_instances SET status = :status WHERE id = :id');
        $stmt->execute(['status' => $status, 'id' => $id]);

        return $stmt->rowCount() > 0;
    }

    /**
     * @param \PDO|null $pdo Optional connection (e.g. when inside a transaction)
     */
    public static function create(array $data, ?\PDO $pdo = null): ?array
    {
        $pdo = $pdo ?? Database::getPdoConnection();
        $stmt = $pdo->prepare('
            INSERT INTO featherpanel_vm_instances
                (vmid, vm_node_id, user_uuid, is_system, pve_node, plan_id, template_id, vm_type,
                 hostname, status, ip_address, ip6_prefix, subnet_mask, gateway, vm_ip_id, notes, backup_limit, backup_retention_mode,
                 memory, cpus, cores, disk_gb, on_boot, external_id)
            VALUES
                (:vmid, :vm_node_id, :user_uuid, :is_system, :pve_node, :plan_id, :template_id, :vm_type,
                 :hostname, :status, :ip_address, :ip6_prefix, :subnet_mask, :gateway, :vm_ip_id, :notes, :backup_limit, :backup_retention_mode,
                 :memory, :cpus, :cores, :disk_gb, :on_boot, :external_id)
        ');
        $brm = null;
        if (isset($data['backup_retention_mode']) && is_string($data['backup_retention_mode'])) {
            $t = trim($data['backup_retention_mode']);
            if ($t === 'hard_limit' || $t === 'fifo_rolling') {
                $brm = $t;
            }
        }
        $stmt->execute([
            'vmid' => (int) $data['vmid'],
            'vm_node_id' => (int) $data['vm_node_id'],
            // A system VDS belongs to the panel: it never has a user.
            'user_uuid' => !empty($data['is_system']) ? null : ($data['user_uuid'] ?? null),
            'is_system' => !empty($data['is_system']) ? 1 : 0,
            'pve_node' => $data['pve_node'] ?? null,
            'plan_id' => isset($data['plan_id']) ? (int) $data['plan_id'] : null,
            'template_id' => isset($data['template_id']) ? (int) $data['template_id'] : null,
            'vm_type' => in_array($data['vm_type'] ?? 'qemu', ['qemu', 'lxc'], true) ? $data['vm_type'] : 'qemu',
            'hostname' => $data['hostname'] ?? null,
            'status' => $data['status'] ?? 'unknown',
            'ip_address' => $data['ip_address'] ?? null,
            'ip6_prefix' => $data['ip6_prefix'] ?? null,
            'subnet_mask' => $data['subnet_mask'] ?? null,
            'gateway' => $data['gateway'] ?? null,
            'vm_ip_id' => isset($data['vm_ip_id']) ? (int) $data['vm_ip_id'] : null,
            'notes' => $data['notes'] ?? null,
            'backup_limit' => isset($data['backup_limit']) ? (int) $data['backup_limit'] : 5,
            'backup_retention_mode' => $brm,
            'memory' => isset($data['memory']) ? (int) $data['memory'] : 512,
            'cpus' => isset($data['cpus']) ? (int) $data['cpus'] : 1,
            'cores' => isset($data['cores']) ? (int) $data['cores'] : 1,
            'disk_gb' => isset($data['disk_gb']) ? (int) $data['disk_gb'] : 10,
            'on_boot' => isset($data['on_boot']) ? (int) (bool) $data['on_boot'] : 1,
            'external_id' => isset($data['external_id']) && is_string($data['external_id']) && trim($data['external_id']) !== '' ? trim($data['external_id']) : null,
        ]);

        return self::getById((int) $pdo->lastInsertId(), $pdo);
    }

    /**
     * Update instance fields. Only provided keys are updated.
     * Allowed: hostname, notes, user_uuid, vm_ip_id (when set, ip_address and gateway are filled from VmIp),
     * and resource fields memory, cpus, cores, disk_gb, on_boot.
     *
     * @param array<string, mixed> $data
     */
    public static function update(int $id, array $data): bool
    {
        $allowed = ['hostname', 'notes', 'user_uuid', 'is_system', 'vm_ip_id', 'memory', 'cpus', 'cores', 'disk_gb', 'on_boot', 'suspended', 'suspension_reason', 'suspended_at', 'suspended_by_uuid', 'backup_limit', 'backup_retention_mode', 'snapshot_limit', 'iso_mode', 'bandwidth_limit_gb', 'expires_at'];
        $updates = [];
        $params = ['id' => $id];

        foreach ($allowed as $key) {
            if (!array_key_exists($key, $data)) {
                continue;
            }
            if ($key === 'backup_limit') {
                $val = (int) $data[$key];
                if ($val < 0 || $val > 100) {
                    continue;
                }
                $updates[] = 'backup_limit = :backup_limit';
                $params['backup_limit'] = $val;

                continue;
            }
            if ($key === 'iso_mode') {
                $raw = $data[$key];
                if ($raw === null || $raw === '' || $raw === 'inherit') {
                    $updates[] = 'iso_mode = NULL';
                } elseif (in_array($raw, ['provider', 'provider_user', 'disabled'], true)) {
                    $updates[] = 'iso_mode = :iso_mode';
                    $params['iso_mode'] = $raw;
                }

                continue;
            }
            if ($key === 'expires_at') {
                // A new expiry date re-arms the "expires soon" warning.
                $raw = $data[$key];
                if ($raw === null || $raw === '') {
                    $updates[] = 'expires_at = NULL';
                } elseif (is_string($raw) && strtotime($raw) !== false) {
                    $updates[] = 'expires_at = :expires_at';
                    $params['expires_at'] = date('Y-m-d H:i:s', (int) strtotime($raw));
                } else {
                    continue;
                }
                $updates[] = 'expiry_warned_at = NULL';

                continue;
            }
            if ($key === 'bandwidth_limit_gb') {
                $raw = $data[$key];
                if ($raw === null || $raw === '') {
                    $updates[] = 'bandwidth_limit_gb = NULL';
                } elseif (is_numeric($raw) && (int) $raw >= 0 && (int) $raw <= 10000000) {
                    $updates[] = 'bandwidth_limit_gb = :bandwidth_limit_gb';
                    $params['bandwidth_limit_gb'] = (int) $raw;
                }

                continue;
            }
            if ($key === 'is_system') {
                $updates[] = 'is_system = :is_system';
                $params['is_system'] = !empty($data[$key]) ? 1 : 0;

                continue;
            }
            if ($key === 'snapshot_limit') {
                $raw = $data[$key];
                if ($raw === null || $raw === '') {
                    $updates[] = 'snapshot_limit = NULL';
                } elseif (is_numeric($raw) && (int) $raw >= 0 && (int) $raw <= 100) {
                    $updates[] = 'snapshot_limit = :snapshot_limit';
                    $params['snapshot_limit'] = (int) $raw;
                }

                continue;
            }
            if ($key === 'backup_retention_mode') {
                $raw = $data[$key];
                if ($raw === null || $raw === '') {
                    $updates[] = 'backup_retention_mode = NULL';
                } elseif (is_string($raw)) {
                    $t = strtolower(trim($raw));
                    if (in_array($t, ['inherit', 'panel', 'default'], true)) {
                        $updates[] = 'backup_retention_mode = NULL';
                    } elseif ($t === BackupFifoEviction::MODE_FIFO_ROLLING || $t === BackupFifoEviction::MODE_HARD_LIMIT) {
                        $updates[] = 'backup_retention_mode = :backup_retention_mode';
                        $params['backup_retention_mode'] = $t;
                    }
                }

                continue;
            }
            if ($key === 'user_uuid') {
                $val = $data[$key];
                if ($val !== null && (!is_string($val) || trim($val) === '')) {
                    continue;
                }
                $updates[] = 'user_uuid = :user_uuid';
                $params['user_uuid'] = $val === null || trim((string) $val) === '' ? null : trim((string) $val);
                continue;
            }
            if ($key === 'vm_ip_id') {
                $ipId = $data[$key];
                if ($ipId === null || $ipId === '') {
                    $updates[] = 'vm_ip_id = NULL';
                    $updates[] = 'ip_address = NULL';
                    $updates[] = 'gateway = NULL';
                } else {
                    $ip = VmIp::getById((int) $ipId);
                    if ($ip) {
                        $updates[] = 'vm_ip_id = :vm_ip_id';
                        $updates[] = 'ip_address = :ip_address';
                        $updates[] = 'gateway = :gateway';
                        $params['vm_ip_id'] = (int) $ipId;
                        $params['ip_address'] = $ip['ip'] ?? null;
                        $params['gateway'] = $ip['gateway'] ?? null;
                    }
                }
                continue;
            }
            if ($key === 'hostname' || $key === 'notes') {
                $updates[] = '`' . $key . '` = :' . $key;
                $params[$key] = $data[$key] === null ? null : (is_string($data[$key]) ? trim($data[$key]) : $data[$key]);
                continue;
            }
            if (in_array($key, ['memory', 'cpus', 'cores', 'disk_gb'], true)) {
                $val = (int) $data[$key];
                if ($val <= 0) {
                    continue;
                }
                $updates[] = '`' . $key . '` = :' . $key;
                $params[$key] = $val;
                continue;
            }
            if ($key === 'on_boot') {
                $updates[] = 'on_boot = :on_boot';
                $params['on_boot'] = (int) (bool) $data['on_boot'];
            }
            if ($key === 'suspended') {
                $updates[] = 'suspended = :suspended';
                $params['suspended'] = (int) (bool) $data['suspended'];

                continue;
            }
            if ($key === 'suspension_reason' || $key === 'suspended_by_uuid') {
                $updates[] = '`' . $key . '` = :' . $key;
                $params[$key] = $data[$key] === null ? null : (is_string($data[$key]) ? trim($data[$key]) : $data[$key]);

                continue;
            }
            if ($key === 'suspended_at') {
                $updates[] = 'suspended_at = :suspended_at';
                $params['suspended_at'] = $data['suspended_at'] === null ? null : $data['suspended_at'];
            }
        }

        if (empty($updates)) {
            return true;
        }

        $pdo = Database::getPdoConnection();
        $sql = 'UPDATE featherpanel_vm_instances SET ' . implode(', ', $updates) . ' WHERE id = :id';
        $stmt = $pdo->prepare($sql);

        return $stmt->execute($params);
    }

    public static function delete(int $id): bool
    {
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('DELETE FROM featherpanel_vm_instances WHERE id = :id');
        $stmt->execute(['id' => $id]);

        return $stmt->rowCount() > 0;
    }

    /** Convenience to get the internal table name for the static-method PDO queries above. */
    private function table(): string
    {
        return self::$table;
    }
}
