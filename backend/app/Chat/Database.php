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

use PDO;

class Database
{
    private $pdo;
    private $mysqli;
    private $host;
    private $dbName;
    private $username;
    private $password;
    private $port;

    /** Request-scoped shared PDO - required for transactions that span helper methods. */
    private static ?\PDO $sharedPdo = null;

    private static ?float $lastRequestFinishedAt = null;
    private static bool $lastRequestFailed = false;

    /** @var array<string, list<string>> Column names per table, cached for the process lifetime. */
    private static array $columnCache = [];

    /** @var array<string, list<array<string, mixed>>> SHOW COLUMNS rows by table */
    private static array $columnDefinitionCache = [];

    /**
     * Database constructor.
     *
     * @param string $host the hostname or path to the database
     * @param string $dbName the name of the database (not used for sqlite)
     * @param string|null $username the username for the database connection (not used for sqlite)
     * @param string|null $password the password for the database connection (not used for sqlite)
     * @param int $port the port to use for the database connection
     *
     * @throws \Exception if an unsupported database type is provided or the connection fails
     */
    public function __construct($host, $dbName, $username = null, $password = null, int $port = 3306)
    {
        $this->host = $host;
        $this->dbName = $dbName;
        $this->username = $username;
        $this->password = $password;
        $this->port = $port;

        $this->pdo = $this->connect();
    }

    /**
     * Reconnect in place when the connection died (database restart,
     * wait_timeout) while a long-running FrankenPHP worker was idle.
     *
     * @throws \Exception if the reconnect fails
     */
    public function ensureConnected(): void
    {
        if (self::isAlive($this->pdo)) {
            return;
        }

        $this->pdo = $this->connect();
    }

    public function getPdo(): \PDO
    {
        return $this->pdo;
    }

    public function getMysqli(): \mysqli
    {
        return new \mysqli($this->host, $this->username, $this->password, $this->dbName);
    }

    /**
     * Get the PDO connection.
     *
     * Reuses one connection per PHP process/request so beginTransaction() + nested
     * Chat helpers do not open a second connection and deadlock on row locks.
     *
     * @return \PDO the PDO connection
     */
    public static function getPdoConnection(): \PDO
    {
        if (self::$sharedPdo instanceof \PDO) {
            return self::$sharedPdo;
        }

        // Share the application's connection instead of opening a second one
        // to the same database (one connect less per classic request, half the
        // connections per worker, and settings reads join open transactions).
        if (isset(\App\App::$instance) && isset(\App\App::$instance->db)) {
            return self::$sharedPdo = \App\App::$instance->db->getPdo();
        }

        /**
         * Load the environment variables.
         */
        \App\App::getInstance(true)->loadEnv();
        $con = new self(
            (string) \App\App::env('DATABASE_HOST', '127.0.0.1'),
            (string) \App\App::env('DATABASE_DATABASE', ''),
            (string) \App\App::env('DATABASE_USER', ''),
            (string) \App\App::env('DATABASE_PASSWORD', ''),
            (int) \App\App::env('DATABASE_PORT', '3306'),
        );

        self::$sharedPdo = $con->getPdo();

        return self::$sharedPdo;
    }

    /**
     * Whether a PDO connection still answers. Used between requests only.
     */
    public static function isAlive(\PDO $pdo): bool
    {
        try {
            // "MySQL server has gone away" also raises a warning before the exception.
            return @$pdo->query('SELECT 1') !== false;
        } catch (\PDOException) {
            return false;
        }
    }

    /**
     * Forget the shared connection when it died, so the next
     * getPdoConnection() call opens a new one.
     */
    public static function dropDeadSharedConnection(): void
    {
        if (self::$sharedPdo instanceof \PDO && !self::isAlive(self::$sharedPdo)) {
            self::$sharedPdo = null;
        }
    }

    /**
     * Roll back transactions a request left open (an exception between
     * beginTransaction() and commit()). Under FrankenPHP worker mode the
     * connection outlives the request, so its locks and uncommitted writes
     * would otherwise leak into the next request on that thread.
     */
    public static function rollBackOpenTransactions(): void
    {
        $connections = ['shared' => self::$sharedPdo];
        if (isset(\App\App::$instance) && isset(\App\App::$instance->db)) {
            $connections['app'] = \App\App::$instance->db->getPdo();
        }

        foreach ($connections as $name => $pdo) {
            if (!$pdo instanceof \PDO) {
                continue;
            }
            try {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                    error_log('Rolled back a transaction left open by the previous request (' . $name . ' connection).');
                }
            } catch (\PDOException) {
                if ($name === 'shared') {
                    self::$sharedPdo = null;
                }
            }
        }
    }

    /**
     * Record the end of a request (see secondsSinceLastRequest()).
     *
     * @param bool $failed whether the request ended with a server error
     */
    public static function markRequestFinished(bool $failed): void
    {
        self::$lastRequestFinishedAt = microtime(true);
        self::$lastRequestFailed = $failed;
    }

    /**
     * Seconds since this process finished its previous request, or null when
     * it did not serve one yet (always the case in classic mode).
     */
    public static function secondsSinceLastRequest(): ?float
    {
        if (self::$lastRequestFinishedAt === null) {
            return null;
        }

        return microtime(true) - self::$lastRequestFinishedAt;
    }

    /**
     * Whether the previous request in this process ended with a server error.
     */
    public static function lastRequestFailed(): bool
    {
        return self::$lastRequestFailed;
    }

    /**
     * Get the column names of a table (cached per process).
     *
     * @return list<string>
     */
    public static function getTableColumns(string $table): array
    {
        if (isset(self::$columnCache[$table])) {
            return self::$columnCache[$table];
        }

        $stmt = self::getPdoConnection()->query('SHOW COLUMNS FROM ' . self::quoteIdentifier($table));
        $columns = $stmt === false ? [] : array_map(static fn ($c) => (string) $c['Field'], $stmt->fetchAll(\PDO::FETCH_ASSOC));

        return self::$columnCache[$table] = $columns;
    }

    /**
     * Get the SHOW COLUMNS rows (Field, Type, Null, Key, Default, Extra) of a table (cached per process).
     *
     * @return list<array<string, mixed>>
     */
    public static function getTableColumnDefinitions(string $table): array
    {
        if (isset(self::$columnDefinitionCache[$table])) {
            return self::$columnDefinitionCache[$table];
        }

        $stmt = self::getPdoConnection()->query('SHOW COLUMNS FROM ' . self::quoteIdentifier($table));
        $rows = $stmt === false ? [] : $stmt->fetchAll(\PDO::FETCH_ASSOC);

        return self::$columnDefinitionCache[$table] = $rows;
    }

    /**
     * Keep only the keys of $data that are real columns of $table.
     */
    public static function filterColumns(string $table, array $data): array
    {
        return array_intersect_key($data, array_flip(self::getTableColumns($table)));
    }

    /**
     * Return the keys of $data that are not columns of $table.
     *
     * @return list<string>
     */
    public static function unknownColumns(string $table, array $data): array
    {
        return array_values(array_diff(array_map('strval', array_keys($data)), self::getTableColumns($table)));
    }

    /**
     * Quote an SQL identifier (table or column name) with backticks.
     */
    public static function quoteIdentifier(string $identifier): string
    {
        return '`' . str_replace('`', '``', $identifier) . '`';
    }

    /**
     * Get the table row count.
     *
     * @param string $table the table name
     */
    public static function getTableRowCount(string $table, bool $adminSide = false): int
    {
        try {
            if ($adminSide) {
                $query = self::getPdoConnection()->query('SELECT COUNT(*) FROM ' . $table . ' WHERE deleted = "false"');
            } else {
                $query = self::getPdoConnection()->query('SELECT COUNT(*) FROM ' . $table);
            }

            return (int) $query->fetchColumn();
        } catch (\Exception $e) {
            self::db_Error('Failed to get table row count: ' . $e->getMessage());

            return 0;
        }
    }

    /**
     * Get the table column count.
     *
     * @param string $table the table name
     * @param array $where the where conditions
     * @param bool $includeDeleted whether to include deleted records
     *
     * @return int the number of rows in the table
     */
    public static function getTableColumnCount(string $table, array $where = [], bool $includeDeleted = false): int
    {
        try {
            $conditions = [];
            $params = [];

            // Add non-deleted condition by default unless includeDeleted is true
            if (!$includeDeleted) {
                $conditions[] = "deleted = 'false'";
            }

            // Process where conditions
            $columns = self::getTableColumns($table);
            foreach ($where as $key => $value) {
                if (is_array($value)) {
                    // Handle special operators like >, <, >=, <=, !=
                    if (!in_array((string) ($value[0] ?? ''), $columns, true) || !in_array($value[1] ?? null, ['=', '!=', '<>', '>', '<', '>=', '<='], true)) {
                        return 0;
                    }
                    $conditions[] = self::quoteIdentifier((string) $value[0]) . " {$value[1]} ?";
                    $params[] = $value[2] ?? null;
                } else {
                    // Standard equals condition
                    if (!in_array((string) $key, $columns, true)) {
                        return 0;
                    }
                    $conditions[] = self::quoteIdentifier((string) $key) . ' = ?';
                    $params[] = $value;
                }
            }

            $whereClause = !empty($conditions) ? 'WHERE ' . implode(' AND ', $conditions) : '';

            $query = self::getPdoConnection()->prepare('SELECT COUNT(*) FROM ' . $table . ' ' . $whereClause);
            $query->execute($params);

            return (int) $query->fetchColumn();
        } catch (\Exception $e) {
            self::db_Error('Failed to get table column count: ' . $e->getMessage());

            return 0;
        }
    }

    /**
     * Check if a table exists.
     *
     * @param string $table the table name
     *
     * @return bool true if the table exists, false otherwise
     */
    public static function tableExists(string $table): bool
    {
        try {
            $query = self::getPdoConnection()->query("SHOW TABLES LIKE '$table'");

            return $query->rowCount() > 0;
        } catch (\Exception $e) {
            self::db_Error('Failed to check if table exists: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * Get all tables in the database.
     */
    public static function getTables(): array
    {
        try {
            $query = self::getPdoConnection()->query('SHOW TABLES');

            return $query->fetchAll(\PDO::FETCH_COLUMN);
        } catch (\Exception $e) {
            self::db_Error('Failed to get tables: ' . $e->getMessage());

            return [];
        }
    }

    /**
     * Marks a record as deleted in the specified table by setting the 'deleted' column to 'true'.
     *
     * @param string $table the name of the table containing the record
     * @param int $row the ID of the record to mark as deleted
     */
    public static function markRecordAsDeleted(string $table, int $row): void
    {
        try {
            $stmt = self::getPdoConnection()->prepare('UPDATE ' . $table . " SET deleted = 'true' WHERE id = :id");
            $stmt->bindParam(':id', $row, \PDO::PARAM_INT);
            $stmt->execute();
        } catch (\Exception $e) {
            self::db_Error('Failed to mark record as deleted: ' . $e->getMessage());

            return;
        }
    }

    /**
     * Retrieves all records marked as deleted from the specified table.
     *
     * @param string $table the name of the table to query
     *
     * @return array array of deleted records in associative array format
     */
    public static function getDeletedRecords(string $table): array
    {
        try {
            $stmt = self::getPdoConnection()->prepare('SELECT * FROM ' . $table . " WHERE deleted = 'true'");
            $stmt->execute();

            return $stmt->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\Exception $e) {
            self::db_Error('Failed to get deleted records: ' . $e->getMessage());

            return [];
        }
    }

    /**
     * Restores a previously deleted record by setting the 'deleted' column to 'false'.
     *
     * @param string $table the name of the table containing the record
     * @param int $row the ID of the record to restore
     */
    public static function restoreRecord(string $table, int $row): void
    {
        try {
            $stmt = self::getPdoConnection()->prepare('UPDATE ' . $table . " SET deleted = 'false' WHERE id = :id");
            $stmt->bindParam(':id', $row, \PDO::PARAM_INT);
            $stmt->execute();
        } catch (\Exception $e) {
            self::db_Error('Failed to restore record: ' . $e->getMessage());

            return;
        }
    }

    /**
     * Permanently deletes a record from the specified table.
     *
     * @param string $table the name of the table containing the record
     * @param int $row the ID of the record to delete
     */
    public static function deleteRecord(string $table, int $row): void
    {
        try {
            $stmt = self::getPdoConnection()->prepare('DELETE FROM ' . $table . ' WHERE id = :id');
            $stmt->bindParam(':id', $row, \PDO::PARAM_INT);
            $stmt->execute();
        } catch (\Exception $e) {
            self::db_Error('Failed to delete record: ' . $e->getMessage());

            return;
        }
    }

    /**
     * Locks a record in the specified table by setting the 'locked' column to 'true'.
     *
     * @param string $table the name of the table containing the record
     * @param int $row the ID of the record to lock
     */
    public static function lockRecord(string $table, int $row): void
    {
        try {
            $stmt = self::getPdoConnection()->prepare('UPDATE ' . $table . " SET locked = 'true' WHERE id = :id");
            $stmt->bindParam(':id', $row, \PDO::PARAM_INT);
            $stmt->execute();
        } catch (\Exception $e) {
            self::db_Error('Failed to lock record: ' . $e->getMessage());

            return;
        }
    }

    /**
     * Unlocks a record in the specified table by setting the 'locked' column to 'false'.
     *
     * @param string $table the name of the table containing the record
     * @param int $row the ID of the record to unlock
     */
    public static function unlockRecord(string $table, int $row): void
    {
        try {
            $stmt = self::getPdoConnection()->prepare('UPDATE ' . $table . " SET locked = 'false' WHERE id = :id");
            $stmt->bindParam(':id', $row, \PDO::PARAM_INT);
            $stmt->execute();
        } catch (\Exception $e) {
            self::db_Error('Failed to unlock record: ' . $e->getMessage());

            return;
        }
    }

    /**
     * Checks if a specific record is locked.
     *
     * @param string $table the name of the table containing the record
     * @param int $row the ID of the record to check
     *
     * @return bool returns true if the record is locked, false otherwise
     */
    public static function isLocked(string $table, int $row): bool
    {
        try {
            $stmt = self::getPdoConnection()->prepare('SELECT locked FROM ' . $table . ' WHERE id = :id');
            $stmt->bindParam(':id', $row, \PDO::PARAM_INT);
            $stmt->execute();
            $result = $stmt->fetch(\PDO::FETCH_ASSOC);

            return isset($result['locked']) && $result['locked'] == 'true';
        } catch (\Exception $e) {
            self::db_Error('Failed to check for lock: ' . $e->getMessage());

            return false;
        }
    }

    public static function db_Error(string $message): void
    {
        $app = \App\App::getInstance(true);
        $app->getLogger()->error($message, true);
    }

    /**
     * DANGER: This function is dangerous and should only be used in special cases.
     * DANGER: This function can break the database.
     * DANGER: This function can corrupt the database.
     * DANGER: This function can crash the server.
     * DANGER: This function can brick the server.
     * DANGER: This function can brick the database.
     * DANGER: This function can brick the server and the database.
     *
     * Run a SQL query.
     *
     * @param string $sql the SQL query to run
     *
     * @return array the result of the SQL query
     */
    public static function runSQL(string $sql): array
    {
        try {
            $query = self::getPdoConnection()->query($sql);

            return $query->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\Exception $e) {
            self::db_Error('Failed to run SQL: ' . $e->getMessage());

            return [];
        }
    }

    /**
     * Get the last insert ID.
     *
     * @param string $table the table name
     *
     * @return int the last insert ID
     */
    public static function getLastInsertId(string $table): int
    {
        try {
            $query = self::getPdoConnection()->query('SELECT LAST_INSERT_ID() FROM ' . $table);

            return (int) $query->fetchColumn();
        } catch (\Exception $e) {
            self::db_Error('Failed to get last insert ID: ' . $e->getMessage());

            return 0;
        }
    }

    /**
     * Request to save and unlock a record.
     *
     * @param string $table the table name
     * @param int $row the ID of the record to save and unlock
     */
    public static function requestSaveAndUnlock(string $table, int $row): void
    {
        try {
            $stmt = self::getPdoConnection()->prepare('UPDATE ' . $table . " SET locked = 'false' WHERE id = :id");
            $stmt->bindParam(':id', $row, \PDO::PARAM_INT);
            $stmt->execute();
        } catch (\Exception $e) {
            self::db_Error('Failed to request save and unlock: ' . $e->getMessage());

            return;
        }
    }

    /**
     * Run a raw SQL query.
     *
     * @param string $query the SQL query to run
     *
     * @return array the result of the SQL query
     */
    public static function rawQuery(string $query): array
    {
        try {
            $query = self::getPdoConnection()->query($query);

            return $query->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\Exception $e) {
            self::db_Error('Failed to run raw query: ' . $e->getMessage());

            return [];
        }
    }

    /**
     * Open a new PDO connection with the stored credentials.
     *
     * @throws \Exception if the connection fails
     */
    private function connect(): \PDO
    {
        self::assertTestDatabase((string) $this->dbName);

        $dsn = "mysql:host={$this->host};port={$this->port};dbname={$this->dbName}";
        try {
            $pdo = new \PDO($dsn, $this->username, $this->password);
            $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);

            // Force the MySQL session timezone to UTC so that CURRENT_TIMESTAMP / NOW()
            // and other server-side time functions are deterministic regardless of the
            // operating system or container default. All datetime columns in the schema
            // are stored as UTC and converted to the user's preferred timezone at
            // display time on the frontend.
            try {
                $pdo->exec("SET time_zone = '+00:00'");
            } catch (\PDOException $tzException) {
                // Non-fatal: log and continue. Some constrained MySQL deployments may
                // not allow SET time_zone; behaviour falls back to the previous (buggy)
                // semantics in that case rather than refusing to boot.
                error_log('Failed to set MySQL session timezone to UTC: ' . $tzException->getMessage());
            }
        } catch (\PDOException $e) {
            throw new \Exception('Connection failed: ' . $e->getMessage());
        }

        return $pdo;
    }

    /**
     * Under PHPUnit, refuse to connect to anything but a test database. The tests create and delete
     * users, roles, nodes and servers, so pointed at a panel's own database they leave their data behind
     * in it. A test database has "test" in its name (CI uses "testing"); another one can be allowed by
     * naming it in FEATHERPANEL_TEST_DATABASE.
     *
     * @throws \RuntimeException when PHPUnit runs against a database that is not a test database
     */
    private static function assertTestDatabase(string $dbName): void
    {
        if (!defined('PHPUNIT_RUNNING') || !PHPUNIT_RUNNING || stripos($dbName, 'test') !== false) {
            return;
        }
        $allowed = getenv('FEATHERPANEL_TEST_DATABASE');
        if (is_string($allowed) && $allowed !== '' && $allowed === $dbName) {
            return;
        }

        throw new \RuntimeException(sprintf('The tests refuse to run against the database "%s": it is not a test database and the tests write to it. Point storage/config/.env at a database with "test" in its name, or set FEATHERPANEL_TEST_DATABASE=%s if this one is meant for tests.', $dbName, $dbName));
    }
}
