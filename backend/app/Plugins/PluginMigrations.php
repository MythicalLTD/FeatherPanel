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

namespace App\Plugins;

use App\App;
use App\Chat\Database;

/**
 * Discover, run and clean up addon SQL migrations.
 *
 * Tracking keys match php cli migrate and marketplace installs:
 * addon:{identifier}:{filename}
 */
class PluginMigrations
{
    public const SCRIPT_PREFIX = 'addon:';

    /**
     * @return list<string> SQL filenames, sorted
     */
    public static function listFiles(string $identifier, ?string $pluginDir = null): array
    {
        $dir = self::migrationsDir($identifier, $pluginDir);
        if ($dir === null) {
            return [];
        }

        $files = [];
        foreach (scandir($dir) ?: [] as $file) {
            if ($file === '.' || $file === '..') {
                continue;
            }
            if (pathinfo($file, PATHINFO_EXTENSION) !== 'sql') {
                continue;
            }
            if (is_file($dir . '/' . $file)) {
                $files[] = $file;
            }
        }
        sort($files, SORT_STRING);

        return $files;
    }

    public static function scriptKey(string $identifier, string $filename): string
    {
        return self::SCRIPT_PREFIX . $identifier . ':' . $filename;
    }

    /**
     * @return list<string>
     */
    public static function pending(string $identifier, ?string $pluginDir = null, ?\PDO $pdo = null): array
    {
        $files = self::listFiles($identifier, $pluginDir);
        if ($files === []) {
            return [];
        }

        try {
            $pdo ??= Database::getPdoConnection();
            self::ensureMigrationsTable($pdo);
        } catch (\Throwable $e) {
            App::getInstance(true)->getLogger()->warning('Failed to inspect plugin migrations for ' . $identifier . ': ' . $e->getMessage());

            return $files;
        }

        $pending = [];
        foreach ($files as $file) {
            if (!self::hasRun($pdo, self::scriptKey($identifier, $file))) {
                $pending[] = $file;
            }
        }

        return $pending;
    }

    /**
     * @return array<string, list<string>>
     */
    public static function pendingByPlugin(?array $identifiers = null): array
    {
        $identifiers ??= PluginFrontendScanner::listPluginIdentifiers(true);
        $out = [];
        foreach ($identifiers as $identifier) {
            if (!is_string($identifier) || $identifier === '') {
                continue;
            }
            $pending = self::pending($identifier);
            if ($pending !== []) {
                $out[$identifier] = $pending;
            }
        }

        return $out;
    }

    public static function hasPending(string $identifier, ?string $pluginDir = null, ?\PDO $pdo = null): bool
    {
        return self::pending($identifier, $pluginDir, $pdo) !== [];
    }

    /**
     * @return array{executed: int, skipped: int, failed: int, lines: list<string>}
     */
    public static function run(string $identifier, ?string $pluginDir = null, ?\PDO $pdo = null): array
    {
        $lines = [];
        $executed = 0;
        $skipped = 0;
        $failed = 0;
        $dir = self::migrationsDir($identifier, $pluginDir);
        if ($dir === null) {
            $lines[] = 'No migrations directory for addon: ' . $identifier;

            return compact('executed', 'skipped', 'failed', 'lines');
        }

        try {
            $pdo ??= Database::getPdoConnection();
            self::ensureMigrationsTable($pdo);
        } catch (\Throwable $e) {
            $lines[] = 'Migration error: ' . $e->getMessage();

            return ['executed' => 0, 'skipped' => 0, 'failed' => 1, 'lines' => $lines];
        }

        $lockName = self::lockName($identifier);
        if (!self::acquireLock($pdo, $lockName)) {
            $lines[] = 'Skipped (migration already running): ' . $identifier;

            return ['executed' => 0, 'skipped' => count(self::listFiles($identifier, $pluginDir)), 'failed' => 0, 'lines' => $lines];
        }

        try {
            foreach (self::listFiles($identifier, $pluginDir) as $file) {
                $key = self::scriptKey($identifier, $file);
                if (self::hasRun($pdo, $key)) {
                    $lines[] = 'Skipped (already executed): ' . $file;
                    ++$skipped;
                    continue;
                }

                $sql = @file_get_contents($dir . '/' . $file);
                if ($sql === false) {
                    $lines[] = 'Skipped (unreadable): ' . $file;
                    ++$skipped;
                    continue;
                }

                try {
                    self::executeSql($pdo, $sql);
                    $ins = $pdo->prepare('INSERT INTO featherpanel_migrations (script, migrated) VALUES (:script, :migrated)');
                    $ins->execute(['script' => $key, 'migrated' => 'true']);
                    $ins->closeCursor();
                    $lines[] = 'Executed: ' . $file;
                    ++$executed;
                } catch (\Throwable $ex) {
                    $lines[] = 'Failed: ' . $file . ' -> ' . $ex->getMessage();
                    ++$failed;
                    try {
                        PluginIsolation::fail($identifier, 'migration', $ex, $file);
                    } catch (\Throwable $ignored) {
                    }
                }
            }

            return compact('executed', 'skipped', 'failed', 'lines');
        } finally {
            self::releaseLock($pdo, $lockName);
        }
    }

    /**
     * Apply pending migrations for every addon. Safe to call from cron or the admin plugins list.
     *
     * @return array{plugins: int, executed: int, failed: int}
     */
    public static function runAllPending(?array $identifiers = null): array
    {
        $pending = self::pendingByPlugin($identifiers);
        $executed = 0;
        $failed = 0;
        foreach (array_keys($pending) as $identifier) {
            $result = self::run($identifier);
            $executed += $result['executed'];
            $failed += $result['failed'];
        }

        return ['plugins' => count($pending), 'executed' => $executed, 'failed' => $failed];
    }

    /**
     * Remove plugin settings, migration tracking rows, and optionally declared tables.
     *
     * @param array{settings?: bool, migrations?: bool, tables?: bool} $options
     *
     * @return array{settings: int, migrations: int, tables: list<string>, errors: list<string>}
     */
    public static function cleanup(string $identifier, array $options = [], ?\PDO $pdo = null): array
    {
        $removeSettings = $options['settings'] ?? true;
        $removeMigrations = $options['migrations'] ?? true;
        $removeTables = $options['tables'] ?? true;
        $settings = 0;
        $migrations = 0;
        $tables = [];
        $errors = [];

        try {
            $pdo ??= Database::getPdoConnection();
        } catch (\Throwable $e) {
            return ['settings' => 0, 'migrations' => 0, 'tables' => [], 'errors' => [$e->getMessage()]];
        }

        if ($removeSettings) {
            try {
                $settings = PluginSettings::deleteAllSettings($identifier);
            } catch (\Throwable $e) {
                $errors[] = 'Failed to remove settings: ' . $e->getMessage();
            }
            try {
                PluginServerSettings::deleteAll($identifier);
            } catch (\Throwable $e) {
                $errors[] = 'Failed to remove server settings: ' . $e->getMessage();
            }
        }

        if ($removeMigrations) {
            try {
                $stmt = $pdo->prepare("DELETE FROM featherpanel_migrations WHERE script LIKE :prefix ESCAPE '!'");
                $stmt->execute([':prefix' => self::SCRIPT_PREFIX . self::likeEscape($identifier) . ':%']);
                $migrations = $stmt->rowCount();
                $stmt->closeCursor();
            } catch (\Throwable $e) {
                $errors[] = 'Failed to remove migration records: ' . $e->getMessage();
            }
        }

        if ($removeTables) {
            foreach (self::declaredTables($identifier) as $table) {
                try {
                    $pdo->exec('DROP TABLE IF EXISTS `' . str_replace('`', '', $table) . '`');
                    $tables[] = $table;
                } catch (\Throwable $e) {
                    $errors[] = 'Failed to drop table ' . $table . ': ' . $e->getMessage();
                }
            }
        }

        return compact('settings', 'migrations', 'tables', 'errors');
    }

    /**
     * @return list<string>
     */
    public static function declaredTables(string $identifier): array
    {
        $config = PluginHelper::getPluginConfig($identifier);
        $tables = $config['cleanup']['tables'] ?? $config['plugin']['cleanup']['tables'] ?? [];
        if (!is_array($tables)) {
            return [];
        }

        $out = [];
        foreach ($tables as $table) {
            if (!is_string($table) || $table === '') {
                continue;
            }
            if (preg_match('/^[A-Za-z0-9_]+$/', $table) !== 1) {
                continue;
            }
            $out[] = $table;
        }

        return array_values(array_unique($out));
    }

    public static function likeEscape(string $value): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
    }

    private static function migrationsDir(string $identifier, ?string $pluginDir = null): ?string
    {
        $base = $pluginDir ?? (PluginHelper::getPluginsDir() . '/' . $identifier);
        $dir = rtrim($base, '/') . '/Migrations';

        return is_dir($dir) ? $dir : null;
    }

    private static function ensureMigrationsTable(\PDO $pdo): void
    {
        $pdo->exec("CREATE TABLE IF NOT EXISTS `featherpanel_migrations` (
            `id` INT NOT NULL AUTO_INCREMENT COMMENT 'The id of the migration!',
            `script` TEXT NOT NULL COMMENT 'The script to be migrated!',
            `migrated` ENUM('true','false') NOT NULL DEFAULT 'true' COMMENT 'Did we migrate this already?',
            `date` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'The date from when this was executed!',
            PRIMARY KEY (`id`)
        ) ENGINE = InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT = 'The migrations table is table where save the sql migrations!';");
    }

    private static function hasRun(\PDO $pdo, string $scriptKey): bool
    {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM featherpanel_migrations WHERE script = :script AND migrated = 'true'");
        $stmt->execute(['script' => $scriptKey]);
        $ran = (int) $stmt->fetchColumn() > 0;
        $stmt->closeCursor();

        return $ran;
    }

    /**
     * Execute a migration script and drain every result set.
     *
     * exec() only reports an error from the first statement and leaves SELECT
     * results open, which makes the shared PDO connection unusable.
     */
    private static function executeSql(\PDO $pdo, string $sql): void
    {
        $stmt = $pdo->query($sql);
        if ($stmt !== false) {
            while ($stmt->nextRowset()) {
            }
            $stmt->closeCursor();
        }
    }

    private static function lockName(string $identifier): string
    {
        return substr('fp_plugin_mig_' . $identifier, 0, 64);
    }

    private static function acquireLock(\PDO $pdo, string $name, int $timeout = 10): bool
    {
        try {
            $stmt = $pdo->prepare('SELECT GET_LOCK(:name, :timeout)');
            $stmt->execute(['name' => $name, 'timeout' => $timeout]);
            $acquired = (int) $stmt->fetchColumn() === 1;
            $stmt->closeCursor();

            return $acquired;
        } catch (\Throwable $e) {
            return true;
        }
    }

    private static function releaseLock(\PDO $pdo, string $name): void
    {
        try {
            $stmt = $pdo->prepare('SELECT RELEASE_LOCK(:name)');
            $stmt->execute(['name' => $name]);
            $stmt->closeCursor();
        } catch (\Throwable $e) {
        }
    }
}
