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

namespace App\Services\Database;

/**
 * Table and row browser for a server database (MySQL / MariaDB).
 *
 * Table and column names are only used after they were found in information_schema for the
 * connected database, and are always quoted. Every value goes through a bound parameter.
 */
class DatabaseTableBrowser
{
    public const MAX_PER_PAGE = 100;
    public const DEFAULT_PER_PAGE = 25;
    public const MAX_CELL_LENGTH = 10000;
    public const MAX_SEARCH_COLUMNS = 40;
    public const EXACT_COUNT_LIMIT = 200000;
    public const QUERY_TIMEOUT_SECONDS = 15;

    public function __construct(private readonly \PDO $pdo)
    {
    }

    /**
     * Open a connection with the server database's own credentials.
     *
     * @param array<string, mixed> $database row from ServerDatabase::getServerDatabaseWithDetails
     */
    public static function connect(array $database): self
    {
        $host = (string) $database['database_host'];
        $port = (int) $database['database_port'];
        $name = (string) $database['database'];
        $pdo = new \PDO(
            'mysql:host=' . $host . ';port=' . $port . ';dbname=' . $name . ';charset=utf8mb4',
            (string) $database['username'],
            (string) $database['password'],
            [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_TIMEOUT => 10,
                \PDO::ATTR_EMULATE_PREPARES => false,
                \PDO::ATTR_STRINGIFY_FETCHES => false,
                self::mysqlAttribute('ATTR_MULTI_STATEMENTS') => false,
                self::mysqlAttribute('ATTR_LOCAL_INFILE') => false,
            ]
        );
        $browser = new self($pdo);
        $browser->applyTimeout();

        return $browser;
    }

    /**
     * Ask the server to stop long statements (MariaDB: max_statement_time, MySQL: max_execution_time).
     */
    public function applyTimeout(): void
    {
        foreach (
            [
                'SET SESSION max_statement_time = ' . self::QUERY_TIMEOUT_SECONDS,
                'SET SESSION max_execution_time = ' . (self::QUERY_TIMEOUT_SECONDS * 1000),
            ] as $sql
        ) {
            try {
                $this->pdo->exec($sql);
            } catch (\PDOException) {
                // Not supported by this server flavour.
            }
        }
    }

    /**
     * @return list<array{name: string, type: string, engine: string|null, rows_estimate: int, size_bytes: int, collation: string|null}>
     */
    public function tables(): array
    {
        $stmt = $this->pdo->query(
            'SELECT TABLE_NAME, TABLE_TYPE, ENGINE, TABLE_ROWS, DATA_LENGTH, INDEX_LENGTH, TABLE_COLLATION
             FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME'
        );
        $out = [];
        foreach ($stmt ? ($stmt->fetchAll(\PDO::FETCH_ASSOC) ?: []) : [] as $row) {
            $out[] = [
                'name' => (string) $row['TABLE_NAME'],
                'type' => strtoupper((string) $row['TABLE_TYPE']) === 'VIEW' ? 'view' : 'table',
                'engine' => $row['ENGINE'] !== null ? (string) $row['ENGINE'] : null,
                'rows_estimate' => (int) ($row['TABLE_ROWS'] ?? 0),
                'size_bytes' => (int) ($row['DATA_LENGTH'] ?? 0) + (int) ($row['INDEX_LENGTH'] ?? 0),
                'collation' => $row['TABLE_COLLATION'] !== null ? (string) $row['TABLE_COLLATION'] : null,
            ];
        }

        return $out;
    }

    /**
     * The table as information_schema knows it, or null when it does not exist.
     *
     * @return array{name: string, type: string, rows_estimate: int}|null
     */
    public function findTable(string $table): ?array
    {
        if (!self::plausibleIdentifier($table)) {
            return null;
        }
        $stmt = $this->pdo->prepare(
            'SELECT TABLE_NAME, TABLE_TYPE, TABLE_ROWS FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1'
        );
        $stmt->execute([$table]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!is_array($row) || (string) $row['TABLE_NAME'] !== $table) {
            return null;
        }

        return [
            'name' => (string) $row['TABLE_NAME'],
            'type' => strtoupper((string) $row['TABLE_TYPE']) === 'VIEW' ? 'view' : 'table',
            'rows_estimate' => (int) ($row['TABLE_ROWS'] ?? 0),
        ];
    }

    /**
     * @return list<array{name: string, data_type: string, column_type: string, nullable: bool, default: string|null, key: string, extra: string, auto_increment: bool, primary: bool}>
     */
    public function columns(string $table): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT COLUMN_NAME, DATA_TYPE, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, COLUMN_KEY, EXTRA
             FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION'
        );
        $stmt->execute([$table]);
        $primary = $this->primaryKey($table);
        $out = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [] as $row) {
            $extra = strtolower((string) ($row['EXTRA'] ?? ''));
            $out[] = [
                'name' => (string) $row['COLUMN_NAME'],
                'data_type' => strtolower((string) $row['DATA_TYPE']),
                'column_type' => (string) $row['COLUMN_TYPE'],
                'nullable' => strtoupper((string) $row['IS_NULLABLE']) === 'YES',
                'default' => $row['COLUMN_DEFAULT'] !== null ? (string) $row['COLUMN_DEFAULT'] : null,
                'key' => (string) ($row['COLUMN_KEY'] ?? ''),
                'extra' => $extra,
                'auto_increment' => str_contains($extra, 'auto_increment'),
                'generated' => self::isGeneratedExtra($extra),
                'primary' => in_array((string) $row['COLUMN_NAME'], $primary, true),
            ];
        }

        return $out;
    }

    /**
     * Primary key columns in key order.
     *
     * @return list<string>
     */
    public function primaryKey(string $table): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT COLUMN_NAME FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = 'PRIMARY' ORDER BY SEQ_IN_INDEX"
        );
        $stmt->execute([$table]);

        return array_map('strval', $stmt->fetchAll(\PDO::FETCH_COLUMN) ?: []);
    }

    /**
     * Rows of a table, paginated.
     *
     * @param list<array<string, mixed>> $columns from columns()
     *
     * @return array{rows: list<array<string, mixed>>, total: int, total_is_estimate: bool, page: int, per_page: int, total_pages: int, sort_col: string|null, sort_dir: string}
     */
    public function rows(array $table, array $columns, int $page, int $perPage, string $search = '', ?string $sortCol = null, string $sortDir = 'asc'): array
    {
        $tableName = (string) $table['name'];
        $page = max(1, min(1000000, $page));
        $perPage = max(1, min(self::MAX_PER_PAGE, $perPage));
        $sortDir = strtolower($sortDir) === 'desc' ? 'DESC' : 'ASC';
        $names = array_column($columns, 'name');
        if ($sortCol !== null && !in_array($sortCol, $names, true)) {
            $sortCol = null;
        }
        if ($sortCol === null) {
            $primary = array_values(array_filter($columns, static fn (array $c): bool => !empty($c['primary'])));
            $sortCol = $primary !== [] ? (string) $primary[0]['name'] : null;
        }

        $where = '';
        $params = [];
        $search = trim($search);
        if ($search !== '' && $names !== []) {
            $parts = [];
            foreach (array_slice($names, 0, self::MAX_SEARCH_COLUMNS) as $name) {
                $parts[] = 'CAST(' . self::quote($name) . ' AS CHAR) LIKE ?';
                $params[] = '%' . addcslashes(mb_substr($search, 0, 200), '%_\\') . '%';
            }
            $where = ' WHERE (' . implode(' OR ', $parts) . ')';
        }

        $estimate = false;
        if ($where === '' && (int) ($table['rows_estimate'] ?? 0) > self::EXACT_COUNT_LIMIT) {
            $total = (int) $table['rows_estimate'];
            $estimate = true;
        } else {
            $count = $this->pdo->prepare('SELECT COUNT(*) FROM ' . self::quote($tableName) . $where);
            $count->execute($params);
            $total = (int) $count->fetchColumn();
        }

        $sql = 'SELECT * FROM ' . self::quote($tableName) . $where
            . ($sortCol !== null ? ' ORDER BY ' . self::quote($sortCol) . ' ' . $sortDir : '')
            . ' LIMIT ' . $perPage . ' OFFSET ' . (($page - 1) * $perPage);
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $rows = [];
        while (($row = $stmt->fetch(\PDO::FETCH_ASSOC)) !== false) {
            $out = [];
            foreach ($row as $key => $value) {
                $out[(string) $key] = self::presentValue($value);
            }
            $rows[] = $out;
        }

        return [
            'rows' => $rows,
            'total' => $total,
            'total_is_estimate' => $estimate,
            'page' => $page,
            'per_page' => $perPage,
            'total_pages' => max(1, (int) ceil($total / $perPage)),
            'sort_col' => $sortCol,
            'sort_dir' => strtolower($sortDir),
        ];
    }

    /**
     * @param list<array<string, mixed>> $columns
     * @param array<mixed> $values column => value
     *
     * @return array{affected_rows: int, insert_id: string|null}
     */
    public function insert(array $table, array $columns, array $values): array
    {
        $this->assertWritable($table);
        $assignments = $this->validValues($columns, $values);
        $quoted = array_map([self::class, 'quote'], array_keys($assignments));
        $sql = 'INSERT INTO ' . self::quote((string) $table['name'])
            . ' (' . implode(', ', $quoted) . ') VALUES (' . implode(', ', array_fill(0, count($assignments), '?')) . ')';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(array_values($assignments));
        $id = $this->pdo->lastInsertId();

        return ['affected_rows' => $stmt->rowCount(), 'insert_id' => $id !== false && $id !== '0' ? (string) $id : null];
    }

    /**
     * @param list<array<string, mixed>> $columns
     * @param array<mixed> $key primary key column => value
     * @param array<mixed> $values column => value
     *
     * @return array{affected_rows: int}
     */
    public function update(array $table, array $columns, array $key, array $values): array
    {
        $this->assertWritable($table);
        [$whereSql, $whereParams] = $this->keyClause((string) $table['name'], $key);
        $assignments = $this->validValues($columns, $values);
        if ($assignments === []) {
            throw new DatabaseBrowserException('Nothing to update', 'NO_VALUES', 422);
        }
        $sets = [];
        foreach (array_keys($assignments) as $name) {
            $sets[] = self::quote($name) . ' = ?';
        }
        $stmt = $this->pdo->prepare('UPDATE ' . self::quote((string) $table['name']) . ' SET ' . implode(', ', $sets) . $whereSql . ' LIMIT 1');
        $stmt->execute(array_merge(array_values($assignments), $whereParams));

        return ['affected_rows' => $stmt->rowCount()];
    }

    /**
     * @param array<mixed> $key primary key column => value
     *
     * @return array{affected_rows: int}
     */
    public function delete(array $table, array $key): array
    {
        $this->assertWritable($table);
        [$whereSql, $whereParams] = $this->keyClause((string) $table['name'], $key);
        $stmt = $this->pdo->prepare('DELETE FROM ' . self::quote((string) $table['name']) . $whereSql . ' LIMIT 1');
        $stmt->execute($whereParams);

        return ['affected_rows' => $stmt->rowCount()];
    }

    /**
     * Quote a MySQL identifier (backticks doubled).
     */
    public static function quote(string $identifier): string
    {
        return '`' . str_replace('`', '``', $identifier) . '`';
    }

    /**
     * Whether an information_schema EXTRA value marks a generated (computed) column.
     *
     * MySQL 8 reports DEFAULT_GENERATED for plain columns with an expression default such as
     * CURRENT_TIMESTAMP; those stay writable. Only VIRTUAL / STORED / PERSISTENT GENERATED count.
     */
    public static function isGeneratedExtra(string $extra): bool
    {
        $extra = str_replace('default_generated', '', strtolower($extra));

        return str_contains($extra, 'generated') || str_contains($extra, 'virtual')
            || str_contains($extra, 'stored') || str_contains($extra, 'persistent');
    }

    /**
     * Shape check before an identifier is looked up: 1 to 64 characters, no control characters.
     */
    public static function plausibleIdentifier(string $identifier): bool
    {
        return $identifier !== '' && mb_strlen($identifier) <= 64 && preg_match('/[\x00-\x1F\x7F]/', $identifier) !== 1;
    }

    /**
     * Make a cell JSON safe: binary data and very long values are summarised (and read only).
     */
    public static function presentValue(mixed $value): mixed
    {
        if ($value === null || is_int($value) || is_float($value) || is_bool($value)) {
            return $value;
        }
        $value = (string) $value;
        if (!mb_check_encoding($value, 'UTF-8')) {
            return ['__binary' => true, 'length' => strlen($value), 'hex' => bin2hex(substr($value, 0, 32))];
        }
        if (mb_strlen($value) > self::MAX_CELL_LENGTH) {
            return ['__truncated' => true, 'length' => mb_strlen($value), 'preview' => mb_substr($value, 0, 500)];
        }

        return $value;
    }

    /**
     * A MySQL driver attribute (Pdo\\Mysql constants on PHP 8.4+, PDO::MYSQL_* before).
     */
    private static function mysqlAttribute(string $name): int
    {
        $modern = 'Pdo\\Mysql::' . $name;
        if (defined($modern)) {
            return (int) constant($modern);
        }

        return (int) constant('PDO::MYSQL_' . $name);
    }

    /**
     * @param array<string, mixed> $table
     */
    private function assertWritable(array $table): void
    {
        if (($table['type'] ?? 'table') === 'view') {
            throw new DatabaseBrowserException('Views cannot be edited here', 'TABLE_IS_VIEW', 422);
        }
    }

    /**
     * @param list<array<string, mixed>> $columns
     * @param array<mixed> $values
     *
     * @return array<string, int|float|string|null>
     */
    private function validValues(array $columns, array $values): array
    {
        $byName = [];
        foreach ($columns as $column) {
            $byName[(string) $column['name']] = $column;
        }
        $out = [];
        foreach ($values as $name => $value) {
            $name = (string) $name;
            if (!isset($byName[$name])) {
                throw new DatabaseBrowserException('Unknown column: ' . mb_substr($name, 0, 64), 'UNKNOWN_COLUMN', 422);
            }
            if (!empty($byName[$name]['generated'])) {
                throw new DatabaseBrowserException('Generated columns cannot be written: ' . $name, 'GENERATED_COLUMN', 422);
            }
            $out[$name] = self::bindable($value);
        }

        return $out;
    }

    /**
     * @param array<mixed> $key
     *
     * @return array{0: string, 1: list<int|float|string|null>}
     */
    private function keyClause(string $table, array $key): array
    {
        $primary = $this->primaryKey($table);
        if ($primary === []) {
            throw new DatabaseBrowserException('This table has no primary key, so single rows cannot be edited here', 'NO_PRIMARY_KEY', 422);
        }
        $given = array_map('strval', array_keys($key));
        sort($given);
        $expected = $primary;
        sort($expected);
        if ($given !== $expected) {
            throw new DatabaseBrowserException('The row key must contain exactly the primary key columns', 'INVALID_ROW_KEY', 422);
        }
        $parts = [];
        $params = [];
        foreach ($primary as $name) {
            $value = self::bindable($key[$name]);
            if ($value === null) {
                throw new DatabaseBrowserException('Primary key values cannot be null', 'INVALID_ROW_KEY', 422);
            }
            $parts[] = self::quote($name) . ' = ?';
            $params[] = $value;
        }

        return [' WHERE ' . implode(' AND ', $parts), $params];
    }

    private static function bindable(mixed $value): int | float | string | null
    {
        if ($value === null || is_int($value) || is_float($value) || is_string($value)) {
            return $value;
        }
        if (is_bool($value)) {
            return $value ? 1 : 0;
        }

        throw new DatabaseBrowserException('Values must be text, numbers, booleans or null', 'INVALID_VALUE', 422);
    }
}
