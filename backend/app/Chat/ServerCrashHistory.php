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
 * Crashes of a server, newest first. Only the latest KEEP rows per server are kept.
 */
class ServerCrashHistory
{
    public const KEEP = 100;

    private static string $table = 'featherpanel_server_crash_history';

    /**
     * @param array{crashed_at?: string, exit_code?: int|null, oom_killed?: bool, signal?: string|null, log_tail?: string|null, auto_restarted?: bool, reason?: string|null, metadata?: array<string, mixed>|null} $data
     */
    public static function record(int $serverId, array $data): int | false
    {
        try {
            $pdo = Database::getPdoConnection();
            $stmt = $pdo->prepare('INSERT INTO ' . self::$table . ' (server_id, crashed_at, exit_code, oom_killed, `signal`, log_tail, auto_restarted, reason, metadata)
                VALUES (:server_id, :crashed_at, :exit_code, :oom_killed, :signal, :log_tail, :auto_restarted, :reason, :metadata)');
            $stmt->execute([
                'server_id' => $serverId,
                'crashed_at' => $data['crashed_at'] ?? date('Y-m-d H:i:s'),
                'exit_code' => $data['exit_code'] ?? null,
                'oom_killed' => !empty($data['oom_killed']) ? 1 : 0,
                'signal' => $data['signal'] ?? null,
                'log_tail' => $data['log_tail'] ?? null,
                'auto_restarted' => !empty($data['auto_restarted']) ? 1 : 0,
                'reason' => isset($data['reason']) ? mb_substr((string) $data['reason'], 0, 255) : null,
                'metadata' => isset($data['metadata']) ? json_encode($data['metadata'], JSON_UNESCAPED_SLASHES) : null,
            ]);
            $id = (int) $pdo->lastInsertId();
            self::prune($serverId);

            return $id;
        } catch (\PDOException $e) {
            App::getInstance(true)->getLogger()->error('Failed to record crash: ' . $e->getMessage());

            return false;
        }
    }

    /** Removes all but the latest KEEP crashes of a server. */
    public static function prune(int $serverId, int $keep = self::KEEP): void
    {
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('SELECT id FROM ' . self::$table . ' WHERE server_id = :sid ORDER BY crashed_at DESC, id DESC LIMIT 1 OFFSET ' . max(0, $keep - 1));
        $stmt->execute(['sid' => $serverId]);
        $cut = $stmt->fetchColumn();
        if ($cut === false) {
            return;
        }
        $row = $pdo->prepare('SELECT crashed_at FROM ' . self::$table . ' WHERE id = :id');
        $row->execute(['id' => $cut]);
        $at = $row->fetchColumn();
        $del = $pdo->prepare('DELETE FROM ' . self::$table . ' WHERE server_id = :sid AND (crashed_at < :at OR (crashed_at = :at2 AND id < :id))');
        $del->execute(['sid' => $serverId, 'at' => $at, 'at2' => $at, 'id' => $cut]);
    }

    /**
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public static function listForServer(int $serverId, int $page = 1, int $perPage = 20): array
    {
        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));
        $pdo = Database::getPdoConnection();
        $count = $pdo->prepare('SELECT COUNT(*) FROM ' . self::$table . ' WHERE server_id = :sid');
        $count->execute(['sid' => $serverId]);
        $stmt = $pdo->prepare('SELECT id, server_id, crashed_at, exit_code, oom_killed, `signal`, auto_restarted, reason, metadata, created_at,
                CHAR_LENGTH(COALESCE(log_tail, \'\')) > 0 AS has_log
            FROM ' . self::$table . ' WHERE server_id = :sid ORDER BY crashed_at DESC, id DESC LIMIT ' . $perPage . ' OFFSET ' . (($page - 1) * $perPage));
        $stmt->execute(['sid' => $serverId]);

        return [
            'items' => array_map([self::class, 'format'], $stmt->fetchAll(\PDO::FETCH_ASSOC)),
            'total' => (int) $count->fetchColumn(),
        ];
    }

    public static function getForServer(int $serverId, int $id): ?array
    {
        $stmt = Database::getPdoConnection()->prepare('SELECT * FROM ' . self::$table . ' WHERE server_id = :sid AND id = :id');
        $stmt->execute(['sid' => $serverId, 'id' => $id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row ? self::format($row, true) : null;
    }

    /**
     * @return array{total: int, last_24h: int, last_7d: int, oom: int, auto_restarted: int, last_crash_at: string|null}
     */
    public static function stats(int $serverId): array
    {
        $stmt = Database::getPdoConnection()->prepare('SELECT COUNT(*) AS total,
                COALESCE(SUM(crashed_at >= (NOW() - INTERVAL 1 DAY)), 0) AS last_24h,
                COALESCE(SUM(crashed_at >= (NOW() - INTERVAL 7 DAY)), 0) AS last_7d,
                COALESCE(SUM(oom_killed = 1), 0) AS oom,
                COALESCE(SUM(auto_restarted = 1), 0) AS auto_restarted,
                MAX(crashed_at) AS last_crash_at
            FROM ' . self::$table . ' WHERE server_id = :sid');
        $stmt->execute(['sid' => $serverId]);
        $r = $stmt->fetch(\PDO::FETCH_ASSOC) ?: [];

        return [
            'total' => (int) ($r['total'] ?? 0),
            'last_24h' => (int) ($r['last_24h'] ?? 0),
            'last_7d' => (int) ($r['last_7d'] ?? 0),
            'oom' => (int) ($r['oom'] ?? 0),
            'auto_restarted' => (int) ($r['auto_restarted'] ?? 0),
            'last_crash_at' => !empty($r['last_crash_at']) ? date(DATE_ATOM, (int) strtotime((string) $r['last_crash_at'])) : null,
        ];
    }

    public static function clearForServer(int $serverId): int
    {
        $stmt = Database::getPdoConnection()->prepare('DELETE FROM ' . self::$table . ' WHERE server_id = :sid');
        $stmt->execute(['sid' => $serverId]);

        return $stmt->rowCount();
    }

    /**
     * Marks the latest crash since $since as restarted by Wings, filling in the exit
     * state when the crash row does not have it yet.
     */
    public static function markAutoRestarted(int $serverId, string $since, ?int $exitCode = null, ?bool $oomKilled = null): bool
    {
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('SELECT id, exit_code FROM ' . self::$table . ' WHERE server_id = :sid AND crashed_at >= :since AND auto_restarted = 0 ORDER BY crashed_at DESC, id DESC LIMIT 1');
        $stmt->execute(['sid' => $serverId, 'since' => $since]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!$row) {
            return false;
        }
        $set = ['auto_restarted = 1'];
        $params = ['id' => $row['id']];
        if ($row['exit_code'] === null && $exitCode !== null) {
            $set[] = 'exit_code = :exit_code';
            $set[] = '`signal` = :signal';
            $params['exit_code'] = $exitCode;
            $params['signal'] = self::signalFromExitCode($exitCode);
        }
        if ($oomKilled === true) {
            $set[] = 'oom_killed = 1';
        }
        $upd = $pdo->prepare('UPDATE ' . self::$table . ' SET ' . implode(', ', $set) . ' WHERE id = :id');

        return $upd->execute($params);
    }

    /** Signal name for a container exit code above 128 (128 + signal number). */
    public static function signalFromExitCode(?int $exitCode): ?string
    {
        if ($exitCode === null || $exitCode <= 128 || $exitCode > 128 + 64) {
            return null;
        }
        $names = [1 => 'SIGHUP', 2 => 'SIGINT', 3 => 'SIGQUIT', 4 => 'SIGILL', 6 => 'SIGABRT', 7 => 'SIGBUS', 8 => 'SIGFPE', 9 => 'SIGKILL', 11 => 'SIGSEGV', 13 => 'SIGPIPE', 14 => 'SIGALRM', 15 => 'SIGTERM'];

        return $names[$exitCode - 128] ?? ('SIG' . ($exitCode - 128));
    }

    private static function format(array $row, bool $withLog = false): array
    {
        $meta = isset($row['metadata']) ? json_decode((string) $row['metadata'], true) : null;
        $out = [
            'id' => (int) $row['id'],
            'crashed_at' => date(DATE_ATOM, (int) strtotime((string) $row['crashed_at'])),
            'exit_code' => $row['exit_code'] === null ? null : (int) $row['exit_code'],
            'oom_killed' => (bool) (int) $row['oom_killed'],
            'signal' => $row['signal'] ?? null,
            'auto_restarted' => (bool) (int) $row['auto_restarted'],
            'reason' => $row['reason'] ?? null,
            'metadata' => is_array($meta) ? $meta : null,
        ];
        if ($withLog) {
            $out['log'] = \App\Services\Server\ServerCrashRecorder::decode($row['log_tail'] ?? null);
        } else {
            $out['has_log'] = (bool) (int) ($row['has_log'] ?? 0);
        }

        return $out;
    }
}
