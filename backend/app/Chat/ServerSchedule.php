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
use Cron\Schedule\CrontabSchedule;

/**
 * ServerSchedule service/model for CRUD operations on the featherpanel_server_schedules table.
 */
class ServerSchedule
{
    /**
     * @var string The server_schedules table name
     */
    private static string $table = 'featherpanel_server_schedules';

    private static ?bool $hasChainState = null;

    /**
     * Create a new server schedule.
     *
     * @param array $data Associative array of schedule fields
     *
     * @return int|false The new schedule's ID or false on failure
     */
    public static function createSchedule(array $data): int | false
    {
        // Required fields for schedule creation
        $required = [
            'server_id',
            'name',
            'cron_day_of_week',
            'cron_month',
            'cron_day_of_month',
            'cron_hour',
            'cron_minute',
            'is_active',
            'is_processing',
        ];

        $columns = self::getColumns();
        $columns = array_map(fn ($c) => $c['Field'], $columns);
        $missing = array_diff($required, $columns);
        if (!empty($missing)) {
            $sanitizedData = self::sanitizeDataForLogging($data);
            App::getInstance(true)->getLogger()->error('Missing required fields: ' . implode(', ', $missing) . ' for schedule: ' . $data['name'] . ' with data: ' . json_encode($sanitizedData));

            return false;
        }

        foreach ($required as $field) {
            if (!isset($data[$field])) {
                $sanitizedData = self::sanitizeDataForLogging($data);
                App::getInstance(true)->getLogger()->error('Missing required field: ' . $field . ' for schedule: ' . $data['name'] . ' with data: ' . json_encode($sanitizedData));

                return false;
            }

            // Special validation for different field types
            if (in_array($field, ['server_id'])) {
                if (!is_numeric($data[$field]) || (int) $data[$field] <= 0) {
                    $sanitizedData = self::sanitizeDataForLogging($data);
                    App::getInstance(true)->getLogger()->error('Invalid ' . $field . ': ' . $data[$field] . ' for schedule: ' . $data['name'] . ' with data: ' . json_encode($sanitizedData));

                    return false;
                }
            } elseif (in_array($field, ['is_active', 'is_processing'])) {
                $normalized = self::normalizeBooleanFlag($data[$field]);
                if ($normalized === null) {
                    $sanitizedData = self::sanitizeDataForLogging($data);
                    App::getInstance(true)->getLogger()->error('Invalid ' . $field . ': ' . $data[$field] . ' for schedule: ' . $data['name'] . ' with data: ' . json_encode($sanitizedData));

                    return false;
                }
                $data[$field] = $normalized;
            } else {
                // String fields validation
                if (!is_string($data[$field]) || trim($data[$field]) === '') {
                    $sanitizedData = self::sanitizeDataForLogging($data);
                    App::getInstance(true)->getLogger()->error('Missing required field: ' . $field . ' for schedule: ' . $data['name'] . ' with data: ' . json_encode($sanitizedData));

                    return false;
                }
            }
        }

        // Validate server_id exists
        if (!Server::getServerById($data['server_id'])) {
            $sanitizedData = self::sanitizeDataForLogging($data);
            App::getInstance(true)->getLogger()->error('Invalid server_id: ' . $data['server_id'] . ' for schedule: ' . $data['name'] . ' with data: ' . json_encode($sanitizedData));

            return false;
        }

        // Set default values for optional fields
        if (isset($data['only_when_online'])) {
            $onlyWhenOnline = self::normalizeBooleanFlag($data['only_when_online']);
            if ($onlyWhenOnline === null) {
                $sanitizedData = self::sanitizeDataForLogging($data);
                App::getInstance(true)->getLogger()->error('Invalid only_when_online: ' . $data['only_when_online'] . ' for schedule: ' . $data['name'] . ' with data: ' . json_encode($sanitizedData));

                return false;
            }
            $data['only_when_online'] = $onlyWhenOnline;
        } else {
            $data['only_when_online'] = 0;
        }
        $data['created_at'] = $data['created_at'] ?? date('Y-m-d H:i:s');
        $data['updated_at'] = $data['updated_at'] ?? date('Y-m-d H:i:s');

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
            return (int) $pdo->lastInsertId();
        }

        return false;
    }

    /**
     * Fetch a schedule by ID.
     */
    public static function getScheduleById(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('SELECT * FROM ' . self::$table . ' WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $id]);

        return $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * Get all schedules.
     */
    public static function getAllSchedules(): array
    {
        $pdo = Database::getPdoConnection();
        $sql = 'SELECT * FROM ' . self::$table;
        $stmt = $pdo->query($sql);

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Get schedules by server ID.
     */
    public static function getSchedulesByServerId(int $serverId): array
    {
        if ($serverId <= 0) {
            return [];
        }
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('SELECT * FROM ' . self::$table . ' WHERE server_id = :server_id ORDER BY created_at DESC');
        $stmt->execute(['server_id' => $serverId]);

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Get active schedules by server ID.
     */
    public static function getActiveSchedulesByServerId(int $serverId): array
    {
        if ($serverId <= 0) {
            return [];
        }
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('SELECT * FROM ' . self::$table . ' WHERE server_id = :server_id AND is_active = 1 ORDER BY created_at DESC');
        $stmt->execute(['server_id' => $serverId]);

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Get schedules that are currently processing.
     */
    public static function getProcessingSchedules(): array
    {
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('SELECT * FROM ' . self::$table . ' WHERE is_processing = 1');
        $stmt->execute();

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Reset schedules stuck in processing for longer than the given minutes.
     * Returns the number of schedules reset.
     *
     * A schedule that is part way through its task chain (`chain_next_at` set)
     * is not stuck: it is waiting for its next task's time offset, and the next
     * tick carries on from where it stopped. Only rows without chain state and
     * without a live tick lease are reset. Chains of schedules that were turned
     * off are dropped so they do not resume when the schedule is turned on again.
     */
    public static function resetStuckProcessing(int $stuckAfterMinutes = 15): int
    {
        if ($stuckAfterMinutes < 1) {
            return 0;
        }
        $pdo = Database::getPdoConnection();
        $now = gmdate('Y-m-d H:i:s');
        $stmt = $pdo->prepare(
            'UPDATE ' . self::$table . ' SET is_processing = 0, ' . self::chainResetSql() . ', updated_at = NOW()'
            . ' WHERE is_processing = 1 AND (chain_locked_until IS NULL OR chain_locked_until <= :now)'
            . ' AND ((chain_next_at IS NULL AND updated_at < DATE_SUB(NOW(), INTERVAL :minutes MINUTE)) OR is_active = 0)'
        );
        $stmt->bindValue(':now', $now, \PDO::PARAM_STR);
        $stmt->bindValue(':minutes', $stuckAfterMinutes, \PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->rowCount();
    }

    /**
     * Get schedules that are due to run.
     *
     * That is a new run (`next_run_at` reached and not processing) or a running
     * task chain whose next task is due (`chain_next_at` reached). Schedules
     * held by a live tick lease are left out.
     *
     * Comparison is done in UTC: PHP's `date()` is pinned to UTC by App.php
     * and `next_run_at` is persisted as a UTC literal by
     * {@see calculateNextRunTime()}, so this query is timezone-deterministic
     * regardless of the schedule's authoring zone.
     */
    public static function getDueSchedules(): array
    {
        $pdo = Database::getPdoConnection();
        $now = gmdate('Y-m-d H:i:s');
        $stmt = $pdo->prepare('SELECT * FROM ' . self::$table . ' WHERE ' . self::dueCondition() . ' ORDER BY id ASC');
        self::bindDueNow($stmt, $now);
        $stmt->execute();

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Atomically take the tick lease on a due schedule.
     *
     * The UPDATE only matches while the schedule is still due and no other cron
     * run holds a live lease, so when two runs overlap only one of them gets the
     * row. The claim token is stored with the lease; every later write of that
     * tick goes through {@see saveChainState()} and only lands while the token is
     * still there. Returns the fresh row on success, null when someone else has
     * it or it is no longer due.
     *
     * @param int $now Unix time (UTC)
     * @param int $leaseUntil Unix time the lease expires
     */
    public static function claimForTick(int $id, int $now, int $leaseUntil, string $token): ?array
    {
        if ($id <= 0 || $token === '') {
            return null;
        }
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('UPDATE ' . self::$table . ' SET chain_locked_until = :until, chain_claim = :token WHERE id = :id AND ' . self::dueCondition());
        $stmt->bindValue(':until', gmdate('Y-m-d H:i:s', $leaseUntil), \PDO::PARAM_STR);
        $stmt->bindValue(':token', $token, \PDO::PARAM_STR);
        $stmt->bindValue(':id', $id, \PDO::PARAM_INT);
        self::bindDueNow($stmt, gmdate('Y-m-d H:i:s', $now));
        $stmt->execute();
        if ($stmt->rowCount() !== 1) {
            return null;
        }

        return self::getScheduleById($id);
    }

    /**
     * Write the run state of a schedule, only while it still carries the claim token.
     *
     * Returns false when the claim is gone (schedule deleted or turned off, or
     * another run took it over after the lease ran out); the caller must stop
     * without sending anything. A write that changes no value but still owns
     * the claim counts as done.
     *
     * @param array<string, int|string|null> $fields
     */
    public static function saveChainState(int $id, string $token, array $fields): bool
    {
        $allowed = ['is_processing', 'next_run_at', 'last_run_at', 'chain_next_at', 'chain_done_tasks', 'chain_executed', 'chain_failed', 'chain_locked_until', 'chain_claim', 'chain_state'];
        $fields = array_intersect_key($fields, array_flip($allowed));
        // chain_state arrives with the programmable steps migration; drop it until that ran.
        if (array_key_exists('chain_state', $fields) && !self::hasChainStateColumn()) {
            unset($fields['chain_state']);
        }
        if ($id <= 0 || $token === '' || $fields === []) {
            return false;
        }

        $pdo = Database::getPdoConnection();
        $set = implode(', ', array_map(static fn (string $f): string => "`$f` = :set_$f", array_keys($fields)));
        $stmt = $pdo->prepare('UPDATE ' . self::$table . ' SET ' . $set . ' WHERE id = :id AND chain_claim = :token');
        foreach ($fields as $field => $value) {
            $stmt->bindValue(':set_' . $field, $value, $value === null ? \PDO::PARAM_NULL : (is_int($value) ? \PDO::PARAM_INT : \PDO::PARAM_STR));
        }
        $stmt->bindValue(':id', $id, \PDO::PARAM_INT);
        $stmt->bindValue(':token', $token, \PDO::PARAM_STR);
        $stmt->execute();
        if ($stmt->rowCount() > 0) {
            return true;
        }

        // Nothing changed: still fine as long as the row still carries our claim.
        $check = $pdo->prepare('SELECT COUNT(*) FROM ' . self::$table . ' WHERE id = :id AND chain_claim = :token');
        $check->bindValue(':id', $id, \PDO::PARAM_INT);
        $check->bindValue(':token', $token, \PDO::PARAM_STR);
        $check->execute();

        return (int) $check->fetchColumn() > 0;
    }

    /**
     * Search schedules with pagination, filtering, and field selection.
     *
     * @param int $page Page number (1-based)
     * @param int $limit Number of results per page
     * @param string $search Search term for name (optional)
     * @param array $fields Fields to select (e.g. ['name', 'is_active']) (default: all)
     * @param string $sortBy Field to sort by (default: 'id')
     * @param string $sortOrder 'ASC' or 'DESC' (default: 'DESC')
     * @param int|null $serverId Filter by server ID (optional)
     * @param bool|null $isActive Filter by active status (optional)
     * @param bool|null $isProcessing Filter by processing status (optional)
     */
    public static function searchSchedules(
        int $page = 1,
        int $limit = 10,
        string $search = '',
        array $fields = [],
        string $sortBy = 'id',
        string $sortOrder = 'DESC',
        ?int $serverId = null,
        ?bool $isActive = null,
        ?bool $isProcessing = null,
    ): array {
        $pdo = Database::getPdoConnection();

        if (empty($fields)) {
            $selectFields = '*';
        } else {
            $selectFields = implode(', ', $fields);
        }

        $sql = "SELECT $selectFields FROM " . self::$table;
        $where = [];
        $params = [];

        if (!empty($search)) {
            $where[] = 'name LIKE :search';
            $params['search'] = '%' . $search . '%';
        }

        if ($serverId !== null) {
            $where[] = 'server_id = :server_id';
            $params['server_id'] = $serverId;
        }

        if ($isActive !== null) {
            $where[] = 'is_active = :is_active';
            $params['is_active'] = $isActive ? 1 : 0;
        }

        if ($isProcessing !== null) {
            $where[] = 'is_processing = :is_processing';
            $params['is_processing'] = $isProcessing ? 1 : 0;
        }

        if (!empty($where)) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }

        // Security: only known columns may reach the ORDER BY clause.
        if (!in_array($sortBy, ['id', 'name', 'created_at', 'next_run_at', 'last_run_at', 'is_active'], true)) {
            $sortBy = 'id';
        }
        $sortOrder = strtoupper($sortOrder) === 'ASC' ? 'ASC' : 'DESC';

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
     * Update a schedule by ID.
     */
    public static function updateSchedule(int $id, array $data): bool
    {
        try {
            if ($id <= 0) {
                return false;
            }
            if (empty($data)) {
                App::getInstance(true)->getLogger()->error('No data to update');

                return false;
            }

            foreach (['is_active', 'is_processing', 'only_when_online'] as $flag) {
                if (!isset($data[$flag])) {
                    continue;
                }

                $normalized = self::normalizeBooleanFlag($data[$flag]);
                if ($normalized === null) {
                    App::getInstance(true)->getLogger()->error('Invalid ' . $flag . ' for schedule update: ' . $data[$flag]);

                    return false;
                }
                $data[$flag] = $normalized;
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
            // Turning a schedule off cancels the rest of its current run (and the
            // claim of a cron tick working on it), so turning it back on starts a
            // new run instead of resuming the old one.
            if (array_key_exists('is_active', $data) && $data['is_active'] === 0 && in_array('chain_claim', $columns, true)) {
                $data += self::chainResetValues();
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
            App::getInstance(true)->getLogger()->error('Failed to update schedule: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * Update a schedule's processing status.
     */
    public static function updateProcessingStatus(int $id, bool $isProcessing): bool
    {
        try {
            if ($id <= 0) {
                return false;
            }
            $pdo = Database::getPdoConnection();
            $stmt = $pdo->prepare('UPDATE ' . self::$table . ' SET is_processing = :is_processing, updated_at = NOW() WHERE id = :id');
            $stmt->bindValue(':is_processing', $isProcessing ? 1 : 0, \PDO::PARAM_INT);
            $stmt->bindValue(':id', $id, \PDO::PARAM_INT);

            return $stmt->execute();
        } catch (\Exception $e) {
            App::getInstance(true)->getLogger()->error('Failed to update schedule processing status: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * Update a schedule's last run time.
     */
    public static function updateLastRunTime(int $id, ?string $lastRunAt = null): bool
    {
        try {
            if ($id <= 0) {
                return false;
            }
            $pdo = Database::getPdoConnection();
            $timestamp = $lastRunAt ?: date('Y-m-d H:i:s');
            $stmt = $pdo->prepare('UPDATE ' . self::$table . ' SET last_run_at = :last_run_at, updated_at = NOW() WHERE id = :id');
            $stmt->bindValue(':last_run_at', $timestamp, \PDO::PARAM_STR);
            $stmt->bindValue(':id', $id, \PDO::PARAM_INT);

            return $stmt->execute();
        } catch (\Exception $e) {
            App::getInstance(true)->getLogger()->error('Failed to update schedule last run time: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * Update a schedule's next run time.
     */
    public static function updateNextRunTime(int $id, ?string $nextRunAt = null): bool
    {
        try {
            if ($id <= 0) {
                return false;
            }
            $pdo = Database::getPdoConnection();
            $timestamp = $nextRunAt ?: date('Y-m-d H:i:s');
            $stmt = $pdo->prepare('UPDATE ' . self::$table . ' SET next_run_at = :next_run_at, updated_at = NOW() WHERE id = :id');
            $stmt->bindValue(':next_run_at', $timestamp, \PDO::PARAM_STR);
            $stmt->bindValue(':id', $id, \PDO::PARAM_INT);

            return $stmt->execute();
        } catch (\Exception $e) {
            App::getInstance(true)->getLogger()->error('Failed to update schedule next run time: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * Toggle a schedule's active status.
     */
    public static function toggleActiveStatus(int $id): bool
    {
        try {
            if ($id <= 0) {
                return false;
            }
            $pdo = Database::getPdoConnection();
            // Turning it off also cancels the rest of the current run (see updateSchedule()).
            $stmt = $pdo->prepare('UPDATE ' . self::$table . ' SET is_active = NOT is_active, updated_at = NOW() WHERE id = :id');
            $stmt->bindValue(':id', $id, \PDO::PARAM_INT);
            if (!$stmt->execute()) {
                return false;
            }
            $stmt = $pdo->prepare('UPDATE ' . self::$table . ' SET is_processing = 0, ' . self::chainResetSql() . ' WHERE id = :id AND is_active = 0');
            $stmt->bindValue(':id', $id, \PDO::PARAM_INT);

            return $stmt->execute();
        } catch (\Exception $e) {
            App::getInstance(true)->getLogger()->error('Failed to toggle schedule active status: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * Delete a schedule.
     */
    public static function deleteSchedule(int $id): bool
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
     * Delete all schedules for a server.
     */
    public static function deleteSchedulesByServerId(int $serverId): bool
    {
        if ($serverId <= 0) {
            return false;
        }
        $pdo = Database::getPdoConnection();
        $sql = 'DELETE FROM ' . self::$table . ' WHERE server_id = :server_id';
        $stmt = $pdo->prepare($sql);

        return $stmt->execute(['server_id' => $serverId]);
    }

    /**
     * Get schedule with related server data.
     */
    public static function getScheduleWithServer(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $pdo = Database::getPdoConnection();
        $sql = 'SELECT s.*, sr.name as server_name, sr.uuid as server_uuid 
                FROM ' . self::$table . ' s 
                LEFT JOIN featherpanel_servers sr ON s.server_id = sr.id 
                WHERE s.id = :id LIMIT 1';
        $stmt = $pdo->prepare($sql);
        $stmt->execute(['id' => $id]);

        return $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * Get schedules with related server data for a specific server.
     */
    public static function getSchedulesWithServerByServerId(int $serverId): array
    {
        if ($serverId <= 0) {
            return [];
        }
        $pdo = Database::getPdoConnection();
        $sql = 'SELECT s.*, sr.name as server_name, sr.uuid as server_uuid 
                FROM ' . self::$table . ' s 
                LEFT JOIN featherpanel_servers sr ON s.server_id = sr.id 
                WHERE s.server_id = :server_id 
                ORDER BY s.created_at DESC';
        $stmt = $pdo->prepare($sql);
        $stmt->execute(['server_id' => $serverId]);

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Get table columns.
     */
    public static function getColumns(): array
    {
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('SHOW COLUMNS FROM ' . self::$table);
        $stmt->execute();

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Validate cron expression components.
     */
    public static function validateCronExpression(string $dayOfWeek, string $month, string $dayOfMonth, string $hour, string $minute): bool
    {
        $expression = self::formatCronExpression($dayOfWeek, $month, $dayOfMonth, $hour, $minute);

        // A fixed day that never exists in the chosen month (e.g. 30 2 or 31 4) never fires;
        // next-run calculation would then fall back to an unrelated date.
        if (ctype_digit(trim($dayOfMonth)) && ctype_digit(trim($month)) && trim($dayOfWeek) === '*') {
            $maxDays = [1 => 31, 2 => 29, 3 => 31, 4 => 30, 5 => 31, 6 => 30, 7 => 31, 8 => 31, 9 => 30, 10 => 31, 11 => 30, 12 => 31];
            $monthNumber = (int) $month;
            if (isset($maxDays[$monthNumber]) && (int) $dayOfMonth > $maxDays[$monthNumber]) {
                return false;
            }
        }

        if (class_exists(CrontabSchedule::class)) {
            try {
                new CrontabSchedule($expression);

                return true;
            } catch (\Throwable $e) {
                return false;
            }
        }

        return self::validateCronField($minute, 0, 59)
            && self::validateCronField($hour, 0, 23)
            && self::validateCronField($dayOfMonth, 1, 31)
            && self::validateCronField($month, 1, 12)
            && self::validateCronField(self::normalizeDayOfWeek($dayOfWeek), 0, 7);
    }

    /**
     * Calculate next run time based on cron expression, evaluated in the
     * caller-supplied timezone, returned as a literal UTC `Y-m-d H:i:s` string
     * suitable for storing in a `TIMESTAMP next_run_at` column.
     *
     * The cron expression is interpreted in `$timezone` (e.g. "Europe/Paris"),
     * so "0 3 * * *" means 03:00 local for the schedule owner not 03:00 UTC.
     * The returned literal is in UTC so that the database comparison
     * `next_run_at <= UTC_TIMESTAMP()` in `getDueSchedules()` is sound
     * regardless of which zone the schedule was authored in.
     *
     * @param string $dayOfWeek Cron expression day of week component
     * @param string $month Cron expression month component
     * @param string $dayOfMonth Cron expression day of month component
     * @param string $hour Cron expression hour component
     * @param string $minute Cron expression minute component
     * @param string|null $referenceTime Optional reference time (UTC literal) to maintain cadence
     * @param string $timezone IANA timezone name the cron expression is authored in (default: UTC)
     */
    public static function calculateNextRunTime(string $dayOfWeek, string $month, string $dayOfMonth, string $hour, string $minute, ?string $referenceTime = null, string $timezone = 'UTC'): string
    {
        $expression = self::formatCronExpression($dayOfWeek, $month, $dayOfMonth, $hour, $minute);
        $tz = self::resolveTimezone($timezone);
        $utc = new \DateTimeZone('UTC');

        if (class_exists(CrontabSchedule::class)) {
            try {
                $schedule = new CrontabSchedule($expression);
                $base = self::resolveBaseDateTime($referenceTime, $tz);
                $now = new \DateTime('now', $tz);

                $nextRun = clone $base;
                $nextRun->modify('+1 minute');

                // cron/cron exposes valid() rather than getNextRunDate(); scan forward
                // far enough for monthly/yearly expressions (incl. leap-day gaps).
                $limit = (clone $nextRun)->modify('+4 years');

                while ($nextRun <= $limit) {
                    if ($schedule->valid($nextRun) && $nextRun > $now) {
                        // Persist as UTC literal so DB comparisons stay deterministic.
                        return $nextRun->setTimezone($utc)->format('Y-m-d H:i:s');
                    }
                    $nextRun->modify('+1 minute');
                }
            } catch (\Throwable $e) {
                App::getInstance(true)->getLogger()->error('Failed to calculate next run time for expression ' . $expression . ': ' . $e->getMessage());
            }
        }

        return self::calculateNextRunTimeFallback($dayOfWeek, $month, $dayOfMonth, $hour, $minute, $referenceTime, $timezone);
    }

    /**
     * Every run time of a cron expression between two UTC instants (inclusive start, exclusive end).
     *
     * @return string[] UTC `Y-m-d H:i:s` literals, at most $limit entries
     */
    public static function occurrencesBetween(string $dayOfWeek, string $month, string $dayOfMonth, string $hour, string $minute, \DateTimeInterface $from, \DateTimeInterface $to, string $timezone = 'UTC', int $limit = 200): array
    {
        if (!class_exists(CrontabSchedule::class)) {
            return [];
        }
        $utc = new \DateTimeZone('UTC');
        $out = [];
        try {
            $schedule = new CrontabSchedule(self::formatCronExpression($dayOfWeek, $month, $dayOfMonth, $hour, $minute));
            $cursor = \DateTime::createFromInterface($from)->setTimezone(self::resolveTimezone($timezone));
            $cursor->setTime((int) $cursor->format('H'), (int) $cursor->format('i'));
            $end = \DateTime::createFromInterface($to);
            while ($cursor < $end && count($out) < $limit) {
                if ($schedule->valid($cursor)) {
                    $out[] = (clone $cursor)->setTimezone($utc)->format('Y-m-d H:i:s');
                }
                $cursor->modify('+1 minute');
            }
        } catch (\Throwable $e) {
            App::getInstance(true)->getLogger()->error('Failed to list cron occurrences: ' . $e->getMessage());
        }

        return $out;
    }

    /**
     * Resolve a user-supplied timezone string into a DateTimeZone, falling
     * back to UTC if the identifier is invalid.
     */
    public static function resolveTimezone(?string $timezone): \DateTimeZone
    {
        if ($timezone === null || $timezone === '') {
            return new \DateTimeZone('UTC');
        }
        try {
            return new \DateTimeZone($timezone);
        } catch (\Throwable $e) {
            return new \DateTimeZone('UTC');
        }
    }

    /**
     * Check that a timezone identifier is a valid IANA name supported by PHP.
     */
    public static function isValidTimezone(?string $timezone): bool
    {
        if (!is_string($timezone) || $timezone === '') {
            return false;
        }
        try {
            new \DateTimeZone($timezone);

            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Normalize schedule boolean flags (0/1) from JSON booleans, integers, or strings.
     */
    public static function normalizeBooleanFlag(mixed $value): ?int
    {
        if (is_bool($value)) {
            return $value ? 1 : 0;
        }

        if (is_numeric($value)) {
            $int = (int) $value;

            return in_array($int, [0, 1], true) ? $int : null;
        }

        if (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed === '') {
                return null;
            }

            $filtered = filter_var($trimmed, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($filtered === null) {
                return null;
            }

            return $filtered ? 1 : 0;
        }

        return null;
    }

    /**
     * Normalize a day-of-week cron field for weekly schedules: three-letter day names
     * (MON-SUN, any case) become numbers and Sunday written as 7 becomes 0, so
     * "0 3 * * 7", "0 3 * * SUN" and "0 3 * * 5-7" all include Sunday.
     */
    public static function normalizeDayOfWeek(string $field): string
    {
        $field = trim($field);
        if ($field === '' || $field === '*') {
            return $field === '' ? '*' : $field;
        }
        $names = ['sun' => '0', 'mon' => '1', 'tue' => '2', 'wed' => '3', 'thu' => '4', 'fri' => '5', 'sat' => '6'];
        $field = (string) preg_replace_callback('/\b(sun|mon|tue|wed|thu|fri|sat)\b/i', static fn (array $m): string => $names[strtolower($m[1])], $field);

        $parts = [];
        foreach (explode(',', $field) as $token) {
            $token = trim($token);
            if ($token === '7') {
                $parts[] = '0';
            } elseif (preg_match('/^(\d)-7$/', $token, $m) === 1) {
                $start = (int) $m[1];
                if ($start <= 6) {
                    $parts[] = $start === 6 ? '6' : $start . '-6';
                }
                $parts[] = '0';
            } else {
                $parts[] = $token;
            }
        }

        return implode(',', array_values(array_unique($parts)));
    }

    /**
     * Whether the chain_state column (Schedules 2.0 migration) exists. Cached per process.
     */
    public static function hasChainStateColumn(): bool
    {
        if (self::$hasChainState === null) {
            try {
                $columns = array_map(static fn (array $c): string => (string) $c['Field'], self::getColumns());
                self::$hasChainState = in_array('chain_state', $columns, true);
            } catch (\Throwable) {
                return false;
            }
        }

        return self::$hasChainState;
    }

    /**
     * Build cron expression string in minute-hour-dayOfMonth-month-dayOfWeek order.
     */
    private static function formatCronExpression(string $dayOfWeek, string $month, string $dayOfMonth, string $hour, string $minute): string
    {
        return sprintf('%s %s %s %s %s', trim($minute), trim($hour), trim($dayOfMonth), trim($month), self::normalizeDayOfWeek($dayOfWeek));
    }

    /**
     * Resolve base date time for cron calculation using the greater of now or reference time,
     * evaluated in the schedule's authoring timezone.
     *
     * The reference time argument is expected to be a UTC `Y-m-d H:i:s` literal
     * (the format we persist `next_run_at` in), so it is parsed as UTC before
     * being shifted into the schedule's zone for comparison.
     */
    private static function resolveBaseDateTime(?string $referenceTime, \DateTimeZone $tz): \DateTime
    {
        $base = new \DateTime('now', $tz);

        if ($referenceTime !== null) {
            try {
                $reference = new \DateTime($referenceTime, new \DateTimeZone('UTC'));
                $reference->setTimezone($tz);
                if ($reference > $base) {
                    $base = $reference;
                }
            } catch (\Exception $e) {
                // Ignore invalid reference times and continue with current time
            }
        }

        $base->setTime((int) $base->format('H'), (int) $base->format('i'), 0);

        return $base;
    }

    /**
     * Fallback calculation when external cron library is unavailable.
     *
     * Searches minute-by-minute up to 4 years ahead so monthly and yearly
     * expressions (e.g. "0 4 1 * *" after the 1st) resolve correctly instead
     * of incorrectly falling back to near-immediate execution.
     */
    private static function calculateNextRunTimeFallback(string $dayOfWeek, string $month, string $dayOfMonth, string $hour, string $minute, ?string $referenceTime = null, string $timezone = 'UTC'): string
    {
        $tz = self::resolveTimezone($timezone);
        $utc = new \DateTimeZone('UTC');

        $currentTime = new \DateTime('now', $tz);
        $searchStart = clone $currentTime;

        if ($referenceTime !== null) {
            try {
                $reference = new \DateTime($referenceTime, $utc);
                $reference->setTimezone($tz);
                if ($reference > $searchStart) {
                    $searchStart = $reference;
                }
            } catch (\Exception $e) {
                // Ignore invalid reference times and fall back to current time
            }
        }

        $searchStart->setTime((int) $searchStart->format('H'), (int) $searchStart->format('i'), 0);
        $currentTime->setTime((int) $currentTime->format('H'), (int) $currentTime->format('i'), 0);

        $nextRun = clone $searchStart;
        $nextRun->add(new \DateInterval('PT1M'));

        $found = false;
        // 4 years covers leap-day schedules; previously 7 days caused monthly
        // cron expressions whose next match was >7 days away to fall back to +1 day.
        $limit = (clone $searchStart)->modify('+4 years');

        while ($nextRun <= $limit) {
            if (self::timeMatchesCron($nextRun, self::normalizeDayOfWeek($dayOfWeek), $month, $dayOfMonth, $hour, $minute)) {
                if ($nextRun > $currentTime) {
                    $found = true;
                    break;
                }
            }

            $nextRun->add(new \DateInterval('PT1M'));
        }

        if (!$found) {
            // Unsatisfiable expression (e.g. 31 February); keep a deterministic
            // placeholder rather than scheduling immediately.
            App::getInstance(true)->getLogger()->warning(
                'No matching cron run found within 4 years for expression '
                . self::formatCronExpression($dayOfWeek, $month, $dayOfMonth, $hour, $minute)
            );
            $nextRun = clone $currentTime;
            $nextRun->add(new \DateInterval('P1D'));
        }

        return $nextRun->setTimezone($utc)->format('Y-m-d H:i:s');
    }

    /**
     * Validate a single cron field.
     */
    private static function validateCronField(string $field, int $min, int $max): bool
    {
        // Handle wildcard
        if ($field === '*') {
            return true;
        }

        // Handle step values (e.g., */5, */15)
        if (preg_match('/^\*\/(\d+)$/', $field, $matches)) {
            $step = (int) $matches[1];

            return $step > 0 && $step <= ($max - $min + 1);
        }

        // Handle ranges (e.g., 1-5, 0-6)
        if (preg_match('/^(\d+)-(\d+)$/', $field, $matches)) {
            $start = (int) $matches[1];
            $end = (int) $matches[2];

            return $start >= $min && $end <= $max && $start <= $end;
        }

        // Handle ranges with step (e.g., 1-5/2)
        if (preg_match('/^(\d+)-(\d+)\/(\d+)$/', $field, $matches)) {
            $start = (int) $matches[1];
            $end = (int) $matches[2];
            $step = (int) $matches[3];

            return $start >= $min && $end <= $max && $start <= $end && $step > 0;
        }

        // Handle comma-separated values (e.g., 1,3,5)
        if (strpos($field, ',') !== false) {
            $values = explode(',', $field);
            foreach ($values as $value) {
                if (!self::validateCronField(trim($value), $min, $max)) {
                    return false;
                }
            }

            return true;
        }

        // Handle single numeric value
        if (is_numeric($field)) {
            $value = (int) $field;

            return $value >= $min && $value <= $max;
        }

        // Handle special values for day of week (0 and 7 both represent Sunday)
        if ($min === 0 && $max === 7 && ($field === '0' || $field === '7')) {
            return true;
        }

        return false;
    }

    /**
     * Check if a specific time matches the cron expression.
     */
    private static function timeMatchesCron(\DateTime $time, string $dayOfWeek, string $month, string $dayOfMonth, string $hour, string $minute): bool
    {
        return self::cronFieldMatches($time->format('i'), $minute, 0, 59)
            && self::cronFieldMatches($time->format('H'), $hour, 0, 23)
            && self::cronFieldMatches($time->format('j'), $dayOfMonth, 1, 31)
            && self::cronFieldMatches($time->format('n'), $month, 1, 12)
            && self::cronFieldMatches($time->format('w'), $dayOfWeek, 0, 7);
    }

    /**
     * Check if a value matches a cron field.
     */
    private static function cronFieldMatches(string $value, string $cronField, int $min, int $max): bool
    {
        $numValue = (int) $value;

        // Handle wildcard
        if ($cronField === '*') {
            return true;
        }

        // Handle step values (e.g., */5)
        if (preg_match('/^\*\/(\d+)$/', $cronField, $matches)) {
            $step = (int) $matches[1];

            return $numValue % $step === 0;
        }

        // Handle ranges (e.g., 1-5)
        if (preg_match('/^(\d+)-(\d+)$/', $cronField, $matches)) {
            $start = (int) $matches[1];
            $end = (int) $matches[2];

            return $numValue >= $start && $numValue <= $end;
        }

        // Handle ranges with step (e.g., 1-5/2)
        if (preg_match('/^(\d+)-(\d+)\/(\d+)$/', $cronField, $matches)) {
            $start = (int) $matches[1];
            $end = (int) $matches[2];
            $step = (int) $matches[3];

            return $numValue >= $start && $numValue <= $end && ($numValue - $start) % $step === 0;
        }

        // Handle comma-separated values (e.g., 1,3,5)
        if (strpos($cronField, ',') !== false) {
            $values = explode(',', $cronField);
            foreach ($values as $cronValue) {
                if (self::cronFieldMatches($value, trim($cronValue), $min, $max)) {
                    return true;
                }
            }

            return false;
        }

        // Handle single numeric value
        if (is_numeric($cronField)) {
            return $numValue === (int) $cronField;
        }

        // Handle special values for day of week (0 and 7 both represent Sunday)
        if ($min === 0 && $max === 7 && ($cronField === '0' || $cronField === '7')) {
            return $numValue === 0 || $numValue === 7;
        }

        return false;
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

    /**
     * SQL condition for a schedule that a cron tick should handle (bind with {@see bindDueNow()}).
     */
    private static function dueCondition(): string
    {
        return 'is_active = 1 AND (chain_locked_until IS NULL OR chain_locked_until <= :due_now_lock)'
            . ' AND ((is_processing = 0 AND next_run_at <= :due_now_run)'
            . ' OR (is_processing = 1 AND chain_next_at IS NOT NULL AND chain_next_at <= :due_now_chain))';
    }

    /**
     * Bind the `:due_now_*` placeholders of {@see dueCondition()}.
     */
    private static function bindDueNow(\PDOStatement $stmt, string $now): void
    {
        foreach (['lock', 'run', 'chain'] as $suffix) {
            $stmt->bindValue(':due_now_' . $suffix, $now, \PDO::PARAM_STR);
        }
    }

    /**
     * Column values that clear the run state of a schedule.
     *
     * @return array<string, int|null>
     */
    private static function chainResetValues(): array
    {
        $values = [
            'is_processing' => 0,
            'chain_next_at' => null,
            'chain_done_tasks' => null,
            'chain_executed' => 0,
            'chain_failed' => 0,
            'chain_locked_until' => null,
            'chain_claim' => null,
        ];
        if (self::hasChainStateColumn()) {
            $values['chain_state'] = null;
        }

        return $values;
    }

    /**
     * SQL SET list that clears the chain columns (without is_processing).
     */
    private static function chainResetSql(): string
    {
        return 'chain_next_at = NULL, chain_done_tasks = NULL, chain_executed = 0, chain_failed = 0, chain_locked_until = NULL, chain_claim = NULL'
            . (self::hasChainStateColumn() ? ', chain_state = NULL' : '');
    }
}
