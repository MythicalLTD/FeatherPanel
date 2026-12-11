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
 * Run log of server schedules: one row per run with a step-by-step trace.
 */
class ServerScheduleRun
{
    public const KEEP_PER_SCHEDULE = 50;
    public const MAX_TRACE_ENTRIES = 250;

    private static string $table = 'featherpanel_server_schedule_runs';

    /**
     * Start a run (or record a skipped one). Returns the run id, or null when the table is missing.
     */
    public static function start(int $scheduleId, int $serverId, int $stepsTotal, string $status = 'running', ?string $reason = null): ?int
    {
        try {
            $pdo = Database::getPdoConnection();
            $now = gmdate('Y-m-d H:i:s');
            $stmt = $pdo->prepare('INSERT INTO ' . self::$table . ' (schedule_id, server_id, status, reason, steps_total, trace, started_at, finished_at, duration_ms) VALUES (:schedule_id, :server_id, :status, :reason, :steps_total, :trace, :started_at, :finished_at, :duration_ms)');
            $finished = $status !== 'running';
            $stmt->execute([
                'schedule_id' => $scheduleId,
                'server_id' => $serverId,
                'status' => $status,
                'reason' => $reason !== null ? mb_substr($reason, 0, 191) : null,
                'steps_total' => $stepsTotal,
                'trace' => '[]',
                'started_at' => $now,
                'finished_at' => $finished ? $now : null,
                'duration_ms' => $finished ? 0 : null,
            ]);
            $id = (int) $pdo->lastInsertId();
            self::prune($scheduleId);

            return $id > 0 ? $id : null;
        } catch (\Throwable $e) {
            App::getInstance(true)->getLogger()->warning('Could not write schedule run log: ' . $e->getMessage());

            return null;
        }
    }

    /**
     * Append one step to the trace and update the counters.
     *
     * @param array<string, mixed> $entry
     */
    public static function appendStep(?int $runId, array $entry): void
    {
        if ($runId === null || $runId <= 0) {
            return;
        }
        try {
            $pdo = Database::getPdoConnection();
            $stmt = $pdo->prepare('SELECT trace FROM ' . self::$table . ' WHERE id = :id');
            $stmt->execute(['id' => $runId]);
            $raw = $stmt->fetchColumn();
            if ($raw === false) {
                return;
            }
            $trace = json_decode((string) $raw, true);
            $trace = is_array($trace) ? $trace : [];
            if (count($trace) < self::MAX_TRACE_ENTRIES) {
                $trace[] = $entry;
            }
            $column = match ($entry['status'] ?? '') {
                'failed' => 'steps_failed',
                'skipped' => 'steps_skipped',
                default => 'steps_ok',
            };
            $update = $pdo->prepare('UPDATE ' . self::$table . ' SET trace = :trace, ' . $column . ' = ' . $column . ' + 1 WHERE id = :id');
            $update->execute([
                'trace' => json_encode($trace, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
                'id' => $runId,
            ]);
        } catch (\Throwable $e) {
            App::getInstance(true)->getLogger()->warning('Could not update schedule run log: ' . $e->getMessage());
        }
    }

    /**
     * Close a run.
     *
     * @param array<string, string> $variables
     */
    public static function finish(?int $runId, string $status, array $variables = [], ?string $reason = null): void
    {
        if ($runId === null || $runId <= 0) {
            return;
        }
        try {
            $pdo = Database::getPdoConnection();
            $stmt = $pdo->prepare('UPDATE ' . self::$table . ' SET status = :status, reason = :reason, variables = :variables, finished_at = :finished_at, duration_ms = GREATEST(0, TIMESTAMPDIFF(SECOND, started_at, :finished_at_diff) * 1000) WHERE id = :id');
            $now = gmdate('Y-m-d H:i:s');
            $stmt->execute([
                'status' => $status,
                'reason' => $reason !== null ? mb_substr($reason, 0, 191) : null,
                'variables' => json_encode((object) $variables, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
                'finished_at' => $now,
                'finished_at_diff' => $now,
                'id' => $runId,
            ]);
        } catch (\Throwable $e) {
            App::getInstance(true)->getLogger()->warning('Could not finish schedule run log: ' . $e->getMessage());
        }
    }

    /**
     * Latest runs of a schedule, newest first, with decoded trace and variables.
     *
     * @return list<array<string, mixed>>
     */
    public static function listForSchedule(int $scheduleId, int $limit = 20): array
    {
        try {
            $pdo = Database::getPdoConnection();
            $stmt = $pdo->prepare('SELECT * FROM ' . self::$table . ' WHERE schedule_id = :schedule_id ORDER BY id DESC LIMIT :limit');
            $stmt->bindValue(':schedule_id', $scheduleId, \PDO::PARAM_INT);
            $stmt->bindValue(':limit', max(1, min(50, $limit)), \PDO::PARAM_INT);
            $stmt->execute();
            $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\Throwable) {
            return [];
        }

        return array_values(array_map(static function (array $row): array {
            $trace = json_decode((string) ($row['trace'] ?? '[]'), true);
            $variables = json_decode((string) ($row['variables'] ?? '{}'), true);
            foreach (['id', 'schedule_id', 'server_id', 'steps_total', 'steps_ok', 'steps_failed', 'steps_skipped'] as $int) {
                $row[$int] = (int) ($row[$int] ?? 0);
            }
            $row['duration_ms'] = $row['duration_ms'] !== null ? (int) $row['duration_ms'] : null;
            $row['trace'] = is_array($trace) ? $trace : [];
            $row['variables'] = is_array($variables) ? $variables : [];

            return $row;
        }, $rows));
    }

    public static function prune(int $scheduleId, int $keep = self::KEEP_PER_SCHEDULE): void
    {
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('SELECT id FROM ' . self::$table . ' WHERE schedule_id = :schedule_id ORDER BY id DESC LIMIT 1 OFFSET :offset');
        $stmt->bindValue(':schedule_id', $scheduleId, \PDO::PARAM_INT);
        $stmt->bindValue(':offset', max(0, $keep - 1), \PDO::PARAM_INT);
        $stmt->execute();
        $cutoff = $stmt->fetchColumn();
        if ($cutoff === false) {
            return;
        }
        $delete = $pdo->prepare('DELETE FROM ' . self::$table . ' WHERE schedule_id = :schedule_id AND id < :cutoff');
        $delete->execute(['schedule_id' => $scheduleId, 'cutoff' => (int) $cutoff]);
    }
}
