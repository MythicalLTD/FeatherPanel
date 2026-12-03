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

/**
 * Restores queued for servers created from a backup (featherpanel_server_backup_restores).
 *
 * pending:   the server was created; the restore starts when Wings reports the install finished.
 * running:   Wings accepted the restore request.
 * completed / failed: Wings reported the result (or the request was refused).
 */
class ServerBackupRestore
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_RUNNING = 'running';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_FAILED = 'failed';

    private static string $table = 'featherpanel_server_backup_restores';

    public static function create(int $serverId, array $backup, bool $startOnCompletion, ?int $createdBy): int | false
    {
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('INSERT INTO ' . self::$table . ' (server_id, backup_id, backup_uuid, status, start_on_completion, created_by) VALUES (:server_id, :backup_id, :backup_uuid, :status, :start, :created_by)');
        $ok = $stmt->execute([
            'server_id' => $serverId,
            'backup_id' => (int) $backup['id'],
            'backup_uuid' => (string) $backup['uuid'],
            'status' => self::STATUS_PENDING,
            'start' => $startOnCompletion ? 1 : 0,
            'created_by' => $createdBy,
        ]);

        return $ok ? (int) $pdo->lastInsertId() : false;
    }

    /**
     * Latest restore of a server in one of the given states.
     *
     * @param list<string> $statuses
     *
     * @return array<string, mixed>|null
     */
    public static function latestForServer(int $serverId, array $statuses = []): ?array
    {
        if ($serverId <= 0) {
            return null;
        }
        $sql = 'SELECT * FROM ' . self::$table . ' WHERE server_id = :server_id';
        $params = ['server_id' => $serverId];
        if ($statuses !== []) {
            $in = [];
            foreach (array_values($statuses) as $i => $status) {
                $in[] = ':s' . $i;
                $params['s' . $i] = $status;
            }
            $sql .= ' AND status IN (' . implode(', ', $in) . ')';
        }
        $sql .= ' ORDER BY id DESC LIMIT 1';
        $stmt = Database::getPdoConnection()->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
    }

    public static function setStatus(int $id, string $status, ?string $error = null): bool
    {
        $stmt = Database::getPdoConnection()->prepare('UPDATE ' . self::$table . ' SET status = :status, error = :error WHERE id = :id');

        return $stmt->execute([
            'status' => $status,
            'error' => $error !== null ? mb_substr($error, 0, 2000) : null,
            'id' => $id,
        ]);
    }

    /**
     * Move a restore from one state to another only if it is still in the expected state,
     * so two callbacks cannot both act on it.
     */
    public static function transition(int $id, string $from, string $to, ?string $error = null): bool
    {
        $stmt = Database::getPdoConnection()->prepare('UPDATE ' . self::$table . ' SET status = :to, error = :error WHERE id = :id AND status = :from');
        $stmt->execute([
            'to' => $to,
            'from' => $from,
            'error' => $error !== null ? mb_substr($error, 0, 2000) : null,
            'id' => $id,
        ]);

        return $stmt->rowCount() > 0;
    }
}
