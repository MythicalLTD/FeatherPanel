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

namespace App\Services;

use App\Chat\Node;
use App\Chat\User;
use App\Chat\VmNode;
use App\Chat\WebNode;
use App\Chat\Database;

/**
 * Central policy resolver for Wings, Proxmox and web-hosting node visibility.
 *
 * A missing policy means unrestricted. An existing policy with no allowed-node
 * rows means deny all. When both role and user policies exist, their intersection
 * is the effective allow-list. Node visibility is independent of admin.root.
 */
final class NodeVisibilityService
{
    private const NODE_TABLES = [
        'wings' => 'featherpanel_nodes',
        'vm' => 'featherpanel_vm_nodes',
        'web' => 'featherpanel_web_nodes',
    ];

    public static function getEffectiveAllowedNodeIds(?array $user, string $nodeType): ?array
    {
        self::assertNodeType($nodeType);

        if (!is_array($user) || empty($user['uuid'])) {
            return [];
        }

        $uuid = (string) $user['uuid'];
        $roleId = isset($user['role_id']) && is_numeric($user['role_id']) ? (int) $user['role_id'] : 0;
        if ($roleId <= 0) {
            $freshUser = User::getUserByUuid($uuid);
            $roleId = isset($freshUser['role_id']) ? (int) $freshUser['role_id'] : 0;
        }

        // Read both policy subjects from one repeatable-read snapshot. Otherwise a
        // concurrent role/user policy edit could combine states that never coexisted.
        $pdo = Database::getPdoConnection();
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $pdo->beginTransaction();
        }
        try {
            // admin.root is intentionally not a node-visibility wildcard. Every
            // account, including root administrators, is subject to explicit policies.
            $rolePolicy = $roleId > 0 ? self::getPolicy('role', (string) $roleId, $nodeType) : null;
            $userPolicy = self::getPolicy('user', $uuid, $nodeType);
            if ($ownsTransaction) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($ownsTransaction) {
                $pdo->rollBack();
            }
            throw $e;
        }
        if ($rolePolicy !== null && !$rolePolicy['enabled']) {
            $rolePolicy = null;
        }
        if (!$userPolicy['enabled']) {
            $userPolicy = null;
        }

        if ($rolePolicy === null) {
            return $userPolicy['node_ids'] ?? null;
        }
        if ($userPolicy === null) {
            return $rolePolicy['node_ids'];
        }

        return array_values(array_intersect($rolePolicy['node_ids'], $userPolicy['node_ids']));
    }

    public static function canViewNode(?array $user, string $nodeType, int $nodeId): bool
    {
        if ($nodeId <= 0) {
            return false;
        }
        $allowed = self::getEffectiveAllowedNodeIds($user, $nodeType);

        return $allowed === null || in_array($nodeId, $allowed, true);
    }

    /**
     * Run a callback while holding a database lock for one policy, so a read-merge-write
     * of that policy cannot interleave with another save of the same policy.
     */
    public static function withPolicyLock(string $subjectType, string $subjectId, string $nodeType, callable $callback): mixed
    {
        self::assertSubjectType($subjectType);
        self::assertNodeType($nodeType);

        return self::withLock('policy|' . $subjectType . '|' . $subjectId . '|' . $nodeType, $callback);
    }

    /**
     * Run a callback while holding a named database lock.
     */
    public static function withLock(string $key, callable $callback): mixed
    {
        $pdo = Database::getPdoConnection();
        $name = 'fp_nv_' . md5($key);
        $acquire = $pdo->prepare('SELECT GET_LOCK(:name, 10)');
        $acquire->execute(['name' => $name]);
        if ((int) $acquire->fetchColumn() !== 1) {
            throw new \RuntimeException('Could not obtain the node visibility lock.');
        }

        try {
            return $callback();
        } finally {
            $release = $pdo->prepare('SELECT RELEASE_LOCK(:name)');
            $release->execute(['name' => $name]);
            $release->fetchColumn();
        }
    }

    /**
     * True when the user has an active policy for this node family.
     */
    public static function isRestricted(?array $user, string $nodeType): bool
    {
        return self::getEffectiveAllowedNodeIds($user, $nodeType) !== null;
    }

    /**
     * Read access for a resource that may be tied to a node. A resource without a
     * node (null or 0) is shared and stays readable; a node-bound one must be visible.
     */
    public static function canViewScoped(?array $user, string $nodeType, mixed $nodeId): bool
    {
        $id = is_numeric($nodeId) ? (int) $nodeId : 0;

        return $id <= 0 || self::canViewNode($user, $nodeType, $id);
    }

    /**
     * Write access for a resource that may be tied to a node. A restricted user may
     * only change resources bound to a node they can see, never shared ones.
     */
    public static function canManageScoped(?array $user, string $nodeType, mixed $nodeId): bool
    {
        $allowed = self::getEffectiveAllowedNodeIds($user, $nodeType);
        if ($allowed === null) {
            return true;
        }
        $id = is_numeric($nodeId) ? (int) $nodeId : 0;

        return $id > 0 && in_array($id, $allowed, true);
    }

    /**
     * Keep only the ids the user is allowed to see.
     *
     * @param list<int> $ids
     *
     * @return list<int>
     */
    public static function filterVisibleIds(?array $user, string $nodeType, array $ids): array
    {
        $allowed = self::getEffectiveAllowedNodeIds($user, $nodeType);
        if ($allowed === null) {
            return array_values($ids);
        }

        return array_values(array_intersect($ids, $allowed));
    }

    /**
     * Combine a submitted id list with the already stored ids that the user cannot
     * see, so saving a partial view never drops entries outside the user's scope.
     *
     * @param list<int> $existing
     * @param list<int> $submitted
     *
     * @return list<int>
     */
    public static function keepOutOfScopeIds(?array $user, string $nodeType, array $existing, array $submitted): array
    {
        $allowed = self::getEffectiveAllowedNodeIds($user, $nodeType);
        if ($allowed === null) {
            return array_values(array_unique($submitted));
        }
        $hidden = array_diff($existing, $allowed);

        return array_values(array_unique(array_merge($submitted, $hidden)));
    }

    /**
     * @return array{enabled: bool, node_ids: list<int>}
     */
    public static function getPolicy(string $subjectType, string $subjectId, string $nodeType): array
    {
        self::assertSubjectType($subjectType);
        self::assertNodeType($nodeType);
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare(
            'SELECT id FROM featherpanel_node_visibility_policies WHERE subject_type = :subject_type AND subject_id = :subject_id AND node_type = :node_type LIMIT 1'
        );
        $stmt->execute([
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'node_type' => $nodeType,
        ]);
        $policyId = $stmt->fetchColumn();
        if ($policyId === false) {
            return ['enabled' => false, 'node_ids' => []];
        }

        $nodes = $pdo->prepare(
            'SELECT node_id FROM featherpanel_node_visibility_allowed_nodes WHERE policy_id = :policy_id ORDER BY node_id ASC'
        );
        $nodes->execute(['policy_id' => (int) $policyId]);

        return [
            'enabled' => true,
            'node_ids' => array_values(array_map('intval', $nodes->fetchAll(\PDO::FETCH_COLUMN))),
        ];
    }

    /**
     * @param array<int, int> $nodeIds
     */
    public static function savePolicy(string $subjectType, string $subjectId, string $nodeType, bool $enabled, array $nodeIds): void
    {
        self::assertSubjectType($subjectType);
        self::assertNodeType($nodeType);
        if ($subjectId === '') {
            throw new \InvalidArgumentException('A policy subject is required.');
        }

        $nodeIds = array_values(array_unique(array_filter(array_map('intval', $nodeIds), static fn (int $id): bool => $id > 0)));
        $pdo = Database::getPdoConnection();
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }

        try {
            $lookup = $pdo->prepare(
                'SELECT id FROM featherpanel_node_visibility_policies WHERE subject_type = :subject_type AND subject_id = :subject_id AND node_type = :node_type LIMIT 1'
            );
            $lookup->execute([
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
                'node_type' => $nodeType,
            ]);
            $policyId = $lookup->fetchColumn();

            if (!$enabled) {
                if ($policyId !== false) {
                    $delete = $pdo->prepare('DELETE FROM featherpanel_node_visibility_policies WHERE id = :id');
                    $delete->execute(['id' => (int) $policyId]);
                }
                if ($ownsTransaction) {
                    $pdo->commit();
                }

                return;
            }

            if ($policyId === false) {
                $insert = $pdo->prepare(
                    'INSERT INTO featherpanel_node_visibility_policies (subject_type, subject_id, node_type) VALUES (:subject_type, :subject_id, :node_type)'
                );
                $insert->execute([
                    'subject_type' => $subjectType,
                    'subject_id' => $subjectId,
                    'node_type' => $nodeType,
                ]);
                $policyId = (int) $pdo->lastInsertId();
            } else {
                $policyId = (int) $policyId;
                $deleteNodes = $pdo->prepare('DELETE FROM featherpanel_node_visibility_allowed_nodes WHERE policy_id = :policy_id');
                $deleteNodes->execute(['policy_id' => $policyId]);
            }

            if ($nodeIds !== []) {
                $insertNode = $pdo->prepare(
                    'INSERT INTO featherpanel_node_visibility_allowed_nodes (policy_id, node_id) VALUES (:policy_id, :node_id)'
                );
                foreach ($nodeIds as $nodeId) {
                    $insertNode->execute(['policy_id' => $policyId, 'node_id' => $nodeId]);
                }
            }

            if ($ownsTransaction) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($ownsTransaction) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Return non-sensitive node fields for the restriction editor.
     *
     * @return list<array{id: int, name: string, fqdn: string, location_id: int}>
     */
    public static function getAvailableNodes(string $nodeType): array
    {
        self::assertNodeType($nodeType);
        $rows = match ($nodeType) {
            'wings' => Node::getAllNodes(),
            'vm' => VmNode::getAllVmNodes(),
            'web' => WebNode::getAllWebNodes(),
            default => throw new \InvalidArgumentException('Invalid node type.'),
        };

        return array_values(array_map(
            static fn (array $node): array => [
                'id' => (int) $node['id'],
                'name' => (string) ($node['name'] ?? ''),
                'fqdn' => (string) ($node['fqdn'] ?? ''),
                'location_id' => (int) ($node['location_id'] ?? 0),
            ],
            $rows
        ));
    }

    public static function validNodeIds(string $nodeType, array $nodeIds): array
    {
        $available = array_fill_keys(
            array_column(self::getAvailableNodes($nodeType), 'id'),
            true
        );

        return array_values(array_filter(
            array_unique(array_map('intval', $nodeIds)),
            static fn (int $id): bool => isset($available[$id])
        ));
    }

    /**
     * Remove a deleted node from every policy of its family. An enabled policy
     * that loses its final node remains enabled and therefore denies all nodes.
     */
    public static function removeNodeFromPolicies(string $nodeType, int $nodeId): void
    {
        self::assertNodeType($nodeType);
        if ($nodeId <= 0) {
            return;
        }

        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare(
            'DELETE FROM featherpanel_node_visibility_allowed_nodes
             WHERE node_id = :node_id
               AND policy_id IN (
                   SELECT id FROM featherpanel_node_visibility_policies WHERE node_type = :node_type
               )'
        );
        $stmt->execute(['node_id' => $nodeId, 'node_type' => $nodeType]);
    }

    /**
     * Delete a subject's policies and their allowed-node rows.
     */
    public static function deletePoliciesForSubject(string $subjectType, string $subjectId): void
    {
        self::assertSubjectType($subjectType);
        if ($subjectId === '') {
            return;
        }

        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare(
            'DELETE FROM featherpanel_node_visibility_policies WHERE subject_type = :subject_type AND subject_id = :subject_id'
        );
        $stmt->execute(['subject_type' => $subjectType, 'subject_id' => $subjectId]);
    }

    private static function assertSubjectType(string $subjectType): void
    {
        if (!in_array($subjectType, ['user', 'role'], true)) {
            throw new \InvalidArgumentException('Invalid policy subject type.');
        }
    }

    private static function assertNodeType(string $nodeType): void
    {
        if (!isset(self::NODE_TABLES[$nodeType])) {
            throw new \InvalidArgumentException('Invalid node type.');
        }
    }
}
