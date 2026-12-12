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
use App\Realtime\Events;
use App\Runtime\RequestContext;

class Activity
{
    private static string $table = 'featherpanel_activity';

    /**
     * Append or replace the impersonation tag on an activity context string.
     */
    public static function withImpersonationContext(string $context, string $adminName, string $userName): string
    {
        $tag = 'admin ' . $adminName . ' as user ' . $userName;
        if ($context === '' || !str_contains($context, ' as user ')) {
            return $context === '' ? $tag : ($context . ' (' . $tag . ')');
        }

        return $context;
    }

    public static function createActivity(array $data): int | false
    {
        // While an admin is impersonating, attribute the row to the admin (actor)
        // and keep user_uuid as the effective (impersonated) user. Callers may set
        // actor_uuid themselves (start/stop/request logs); we only fill it in when missing.
        if (RequestContext::isImpersonating()) {
            if (empty($data['actor_uuid'])) {
                $data['actor_uuid'] = RequestContext::impersonatorUuid();
            }
            $adminName = RequestContext::impersonatorUsername() ?? RequestContext::impersonatorUuid();
            $userName = RequestContext::effectiveUsername() ?? RequestContext::effectiveUserUuid();
            $context = isset($data['context']) ? (string) $data['context'] : '';
            $data['context'] = self::withImpersonationContext($context, (string) $adminName, (string) $userName);
        }

        $pdo = Database::getPdoConnection();
        $data = Database::filterColumns(self::$table, $data);
        if ($data === []) {
            return false;
        }
        $fields = array_keys($data);
        $placeholders = array_map(fn ($f) => ':' . $f, $fields);
        $sql = 'INSERT INTO ' . self::$table . ' (`' . implode('`, `', $fields) . '`) VALUES (' . implode(',', $placeholders) . ')';
        $stmt = $pdo->prepare($sql);
        if ($stmt->execute($data)) {
            $id = (int) $pdo->lastInsertId();
            try {
                Events::activityChanged((string) ($data['user_uuid'] ?? ''));
            } catch (\Throwable) {
                // Realtime is best-effort.
            }

            return $id;
        }

        return false;
    }

    public static function getActivityById(int $id): ?array
    {
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('SELECT * FROM ' . self::$table . ' WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $id]);

        return $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
    }

    public static function getActivitiesByUser(string $user_uuid): array
    {
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('SELECT * FROM ' . self::$table . ' WHERE user_uuid = :user_uuid ORDER BY created_at DESC LIMIT 250');
        $stmt->execute(['user_uuid' => $user_uuid]);

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    public static function getActivitiesByUserPaginated(string $userUuid, ?string $search = null, int $limit = 10, int $offset = 0): array
    {
        $pdo = Database::getPdoConnection();
        $sql = 'SELECT * FROM ' . self::$table . ' WHERE user_uuid = :user_uuid';
        $params = ['user_uuid' => $userUuid];

        if ($search !== null && trim($search) !== '') {
            $sql .= ' AND (name LIKE :search OR context LIKE :search OR ip_address LIKE :search)';
            $params['search'] = '%' . $search . '%';
        }

        $sql .= ' ORDER BY created_at DESC LIMIT :limit OFFSET :offset';
        $stmt = $pdo->prepare($sql);

        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value);
        }
        $stmt->bindValue('limit', $limit, \PDO::PARAM_INT);
        $stmt->bindValue('offset', $offset, \PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Get activities where context LIKE :contextLike and name IN :names (e.g. for VM instance history).
     *
     * @param string $contextLike e.g. '%my-vm%'
     * @param string[] $names e.g. ['vm_instance_create', 'vm_instance_update', 'vm_instance_delete']
     *
     * @return array<int, array<string, mixed>>
     */
    public static function getActivitiesByContextLikeAndNameIn(string $contextLike, array $names, int $limit = 50): array
    {
        if (empty($names)) {
            return [];
        }
        $pdo = Database::getPdoConnection();
        $placeholders = implode(',', array_fill(0, count($names), '?'));
        $sql = 'SELECT * FROM ' . self::$table . ' WHERE context LIKE ? AND name IN (' . $placeholders . ') ORDER BY created_at DESC LIMIT ' . (int) $limit;
        $stmt = $pdo->prepare($sql);
        $params = array_merge([$contextLike], $names);
        $stmt->execute($params);

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * @return string[]
     */
    public static function getDistinctIpsByUserUuid(string $userUuid): array
    {
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare(
            'SELECT DISTINCT ip_address FROM ' . self::$table
            . ' WHERE user_uuid = :user_uuid AND ip_address IS NOT NULL AND ip_address != \'\' ORDER BY ip_address'
        );
        $stmt->execute(['user_uuid' => $userUuid]);

        return array_column($stmt->fetchAll(\PDO::FETCH_ASSOC), 'ip_address');
    }

    public static function getCountByUserUuid(string $userUuid, ?string $search = null): int
    {
        $pdo = Database::getPdoConnection();
        $sql = 'SELECT COUNT(*) FROM ' . self::$table . ' WHERE user_uuid = :user_uuid';
        $params = ['user_uuid' => $userUuid];

        if ($search !== null && trim($search) !== '') {
            $sql .= ' AND (name LIKE :search OR context LIKE :search OR ip_address LIKE :search)';
            $params['search'] = '%' . $search . '%';
        }

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        return (int) $stmt->fetchColumn();
    }

    public static function getAllActivities(): array
    {
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->query('SELECT * FROM ' . self::$table . ' ORDER BY created_at DESC');

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    public static function updateActivity(int $id, array $data): bool
    {
        $pdo = Database::getPdoConnection();
        $data = Database::filterColumns(self::$table, $data);
        if ($data === []) {
            return false;
        }
        $fields = array_keys($data);
        $set = implode(', ', array_map(fn ($f) => "`$f` = :$f", $fields));
        $sql = 'UPDATE ' . self::$table . ' SET ' . $set . ' WHERE id = :id';
        $stmt = $pdo->prepare($sql);
        $data['id'] = $id;

        return $stmt->execute($data);
    }

    public static function deleteActivity(int $id): bool
    {
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('DELETE FROM ' . self::$table . ' WHERE id = :id');

        return $stmt->execute(['id' => $id]);
    }

    public static function deleteUserData(string $user_uuid): bool
    {
        try {
            $pdo = Database::getPdoConnection();
            $stmt = $pdo->prepare('DELETE FROM ' . self::$table . ' WHERE user_uuid = :user_uuid');

            return $stmt->execute(['user_uuid' => $user_uuid]);
        } catch (\Exception $e) {
            App::getInstance(true)->getLogger()->error('Failed to delete user data: ' . $e->getMessage());

            return false;
        }
    }
}
