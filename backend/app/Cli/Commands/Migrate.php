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

namespace App\Cli\Commands;

use App\Cli\App;
use App\Cache\Cache;
use App\Chat\Database;
use App\App as MainApp;
use App\Helpers\XChaCha20;
use App\Cli\CommandBuilder;
use App\Cli\Support\Output;
use App\Plugins\ObsoleteAddons;
use App\Cli\Support\Subcommands;
use App\Cli\Support\CliException;
use App\Helpers\DatabaseGrantRepair;

class Migrate extends App implements CommandBuilder
{
    private const PLUGIN_NAMESPACE_PREFIX = 'addon:';

    /**
     * Former plugin identifiers whose migration rows should count for the current identifier.
     * Key = current addon folder / identifier, value = legacy identifiers.
     *
     * @var array<string, list<string>>
     */
    private const PLUGIN_IDENTIFIER_ALIASES = [
        'featherimages' => ['imagehosting'],
    ];

    public static function execute(array $args): void
    {
        Subcommands::run(null, $args, self::getSubCommands(), [
            'run' => self::migrate(...),
            'status' => self::status(...),
        ], default: 'run', needsPanel: false);
    }

    public static function getDescription(): string
    {
        return 'Update the database to the latest version, plugins included';
    }

    public static function getSubCommands(): array
    {
        return [
            'run' => 'Run every migration that has not run yet (default)',
            'status' => 'List the migrations that have not run yet, without running them',
        ];
    }

    /**
     * Run every pending migration. Stops at the first one that fails.
     *
     * @return array{executed: int, skipped: int}
     */
    public static function runPending(\PDO $pdo): array
    {
        $pdo->exec(self::getMigrationSQL());
        $executed = $skipped = 0;
        foreach (self::collectMigrationFiles(self::getMigrationDirectories()) as $migration) {
            [$identifier, $addon] = self::identify($migration);
            if (self::migrationAlreadyExecuted($pdo, $identifier, $addon, $migration['name'])) {
                ++$skipped;
                continue;
            }
            $sql = file_get_contents($migration['path']);
            if ($sql === false) {
                throw new CliException("Cannot read migration $identifier");
            }

            $startedAt = microtime(true);
            try {
                if ($addon === null && $migration['name'] === '2024-11-15-22.17-create-settings.sql') {
                    MainApp::getInstance(true)->updateEnvValue('DATABASE_ENCRYPTION', 'xchacha20', false);
                    MainApp::getInstance(true)->updateEnvValue('DATABASE_ENCRYPTION_KEY', XChaCha20::generateStrongKey(true), true);
                    Output::line('Generated a new encryption key.');
                }
                // exec() only reports an error in the first statement of a multi statement
                // script; walk every result set so a failure later in the file is not missed.
                $stmt = $pdo->query($sql);
                if ($stmt !== false) {
                    while ($stmt->nextRowset()) {
                    }
                    $stmt->closeCursor();
                }
            } catch (\Exception $e) {
                throw new CliException("Migration $identifier failed: " . $e->getMessage(), 0, $e);
            }
            $pdo->prepare('INSERT INTO featherpanel_migrations (script, migrated) VALUES (:script, :migrated)')
                ->execute(['script' => $identifier, 'migrated' => 'true']);
            ++$executed;
            Output::success(sprintf('%s (%d ms)', $identifier, 1000 * (microtime(true) - $startedAt)));
        }

        return ['executed' => $executed, 'skipped' => $skipped];
    }

    private static function connect(): \PDO
    {
        if (!file_exists(APP_STORAGE_DIR . 'config/.env')) {
            throw new CliException('The panel is not set up yet (storage/config/.env is missing). Run "php cli setup" first');
        }
        MainApp::getInstance(true)->loadEnv();
        try {
            return (new Database(
                (string) MainApp::env('DATABASE_HOST', '127.0.0.1'),
                (string) MainApp::env('DATABASE_DATABASE', ''),
                (string) MainApp::env('DATABASE_USER', ''),
                (string) MainApp::env('DATABASE_PASSWORD', ''),
                (int) MainApp::env('DATABASE_PORT', '3306')
            ))->getPdo();
        } catch (\Exception $e) {
            throw new CliException('Cannot connect to the database: ' . $e->getMessage(), 0, $e);
        }
    }

    private static function migrate(): void
    {
        $startedAt = microtime(true);
        $pdo = self::connect();

        // Remove duplicate settings before the migration that adds a unique key on them.
        if ($pdo->query("SHOW TABLES LIKE 'featherpanel_settings'")->rowCount() > 0) {
            $removed = $pdo->exec('DELETE FROM featherpanel_settings WHERE id NOT IN (SELECT id FROM (SELECT MAX(id) as id FROM featherpanel_settings GROUP BY name) as keep_ids);');
            if ($removed > 0) {
                Output::line("Removed $removed duplicate settings.");
            }
        }

        self::cleanupObsoleteAddonDirectories();
        $result = self::runPending($pdo);
        self::repairDatabaseGrants($pdo);
        Cache::clear();
        self::seedSystemWebPlates();

        Output::success(sprintf(
            'Database is up to date: %d migrations run, %d already done (%.1f s)',
            $result['executed'],
            $result['skipped'],
            microtime(true) - $startedAt
        ));
    }

    private static function status(): void
    {
        $pdo = self::connect();
        $done = $pdo->query("SHOW TABLES LIKE 'featherpanel_migrations'")->rowCount() > 0
            ? $pdo->query("SELECT script FROM featherpanel_migrations WHERE migrated = 'true'")->fetchAll(\PDO::FETCH_COLUMN)
            : [];
        $pending = [];
        foreach (self::collectMigrationFiles(self::getMigrationDirectories()) as $migration) {
            [$identifier, $addon] = self::identify($migration);
            if (array_intersect(self::knownIdentifiers($identifier, $addon, $migration['name']), $done) === []) {
                $pending[] = $identifier;
            }
        }
        if ($pending === []) {
            Output::success('Database is up to date');

            return;
        }
        Output::line(count($pending) . ' pending:');
        Output::log($pending);
    }

    /**
     * @param array{namespace: string, path: string, name: string} $migration
     *
     * @return array{string, string|null} name in the migrations table, and the plugin it belongs to
     */
    private static function identify(array $migration): array
    {
        if ($migration['namespace'] === 'core') {
            return [$migration['name'], null];
        }

        return [
            $migration['namespace'] . ':' . $migration['name'],
            substr($migration['namespace'], strlen(self::PLUGIN_NAMESPACE_PREFIX)),
        ];
    }

    /** @return non-empty-list<string> current name first, then names from before the plugin was renamed */
    private static function knownIdentifiers(string $identifier, ?string $addon, string $name): array
    {
        $names = [$identifier];
        foreach (self::PLUGIN_IDENTIFIER_ALIASES[$addon ?? ''] ?? [] as $legacy) {
            $names[] = self::PLUGIN_NAMESPACE_PREFIX . $legacy . ':' . $name;
        }

        return $names;
    }

    /**
     * One-time step: re-issue the grants of existing MySQL/MariaDB databases on their exact name.
     * Never fails the migration; unreachable hosts keep the step pending for the next run.
     */
    private static function repairDatabaseGrants(\PDO $pdo): void
    {
        try {
            $stmt = $pdo->prepare("SELECT 1 FROM featherpanel_migrations WHERE migrated = 'true' AND script = ? LIMIT 1");
            $stmt->execute([DatabaseGrantRepair::MARKER]);
            if ($stmt->fetchColumn() !== false) {
                return;
            }

            $logger = MainApp::getInstance(true)->getLogger();
            $result = DatabaseGrantRepair::runForPanel($pdo, static function (string $line) use ($logger): void {
                Output::warning($line);
                $logger->warning('Database grant update: ' . $line);
            });

            Output::line("Database grants: {$result['updated']} updated, {$result['unchanged']} unchanged, " . ($result['skipped'] + $result['failed']) . ' pending.');

            if ($result['complete']) {
                $insert = $pdo->prepare('INSERT INTO featherpanel_migrations (script, migrated) VALUES (:script, :migrated)');
                $insert->execute(['script' => DatabaseGrantRepair::MARKER, 'migrated' => 'true']);
            } else {
                Output::warning('Some database hosts could not be updated, this step runs again on the next migrate');
            }
        } catch (\Throwable $e) {
            Output::warning('Database grant update skipped: ' . $e->getMessage());
        }
    }

    /**
     * Refresh bundled WebPlate templates (static / PHP / Node / Python).
     */
    private static function seedSystemWebPlates(): void
    {
        try {
            \App\Chat\WebPlate::seedSystemDefaults();
        } catch (\Throwable $e) {
            Output::warning('WebPlate templates could not be refreshed: ' . $e->getMessage());
        }
    }

    private static function getMigrationSQL(): string
    {
        return "CREATE TABLE IF NOT EXISTS `featherpanel_migrations` (
            `id` INT NOT NULL AUTO_INCREMENT COMMENT 'The id of the migration!',
            `script` TEXT NOT NULL COMMENT 'The script to be migrated!',
            `migrated` ENUM('true','false') NOT NULL DEFAULT 'true' COMMENT 'Did we migrate this already?',
            `date` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'The date from when this was executed!',
            PRIMARY KEY (`id`)
        ) ENGINE = InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT = 'The migrations table is table where save the sql migrations!';";
    }

    /**
     * Get all migration directories, including core and plugin migrations.
     *
     * @return array<string, string>
     */
    private static function getMigrationDirectories(): array
    {
        $directories = [
            'core' => __DIR__ . '/../../../storage/migrations/',
        ];

        $addonsRoot = __DIR__ . '/../../../storage/addons/';
        if (is_dir($addonsRoot)) {
            $addons = array_filter(scandir($addonsRoot) ?: [], static function (string $entry) use ($addonsRoot): bool {
                if ($entry === '.' || $entry === '..') {
                    return false;
                }

                if (ObsoleteAddons::isObsolete($entry)) {
                    return false;
                }

                return is_dir($addonsRoot . $entry);
            });

            sort($addons);

            foreach ($addons as $addon) {
                $migrationDirectory = $addonsRoot . $addon . '/Migrations/';
                if (is_dir($migrationDirectory)) {
                    $directories[self::PLUGIN_NAMESPACE_PREFIX . $addon] = $migrationDirectory;
                }
            }
        }

        return $directories;
    }

    /**
     * Whether a migration script is already recorded as executed.
     * Also accepts legacy addon identifiers and rewrites them to the current key.
     */
    private static function migrationAlreadyExecuted(
        \PDO $pdo,
        string $scriptIdentifier,
        ?string $addonName,
        string $migrationName,
    ): bool {
        $candidates = self::knownIdentifiers($scriptIdentifier, $addonName, $migrationName);
        $placeholders = implode(', ', array_fill(0, count($candidates), '?'));
        $stmt = $pdo->prepare(
            "SELECT script FROM featherpanel_migrations WHERE migrated = 'true' AND script IN ({$placeholders}) LIMIT 1"
        );
        $stmt->execute($candidates);
        $matchedScript = $stmt->fetchColumn();

        if ($matchedScript === false) {
            return false;
        }

        // Normalize legacy rows to the current addon identifier so future runs stay clean.
        if ($matchedScript !== $scriptIdentifier) {
            $existsStmt = $pdo->prepare(
                "SELECT COUNT(*) FROM featherpanel_migrations WHERE script = :script AND migrated = 'true'"
            );
            $existsStmt->execute(['script' => $scriptIdentifier]);
            if ((int) $existsStmt->fetchColumn() > 0) {
                $delete = $pdo->prepare('DELETE FROM featherpanel_migrations WHERE script = :old_script');
                $delete->execute(['old_script' => $matchedScript]);
            } else {
                $update = $pdo->prepare('UPDATE featherpanel_migrations SET script = :new_script WHERE script = :old_script');
                $update->execute([
                    'new_script' => $scriptIdentifier,
                    'old_script' => $matchedScript,
                ]);
            }
        }

        return true;
    }

    /**
     * Collects migration files from the provided directories.
     *
     * @param array<string, string> $directories
     *
     * @return array<int, array{namespace: string, path: string, name: string}>
     */
    private static function collectMigrationFiles(array $directories): array
    {
        $migrations = [];

        foreach ($directories as $namespace => $directory) {
            if (!is_dir($directory)) {
                continue;
            }

            $files = array_filter(scandir($directory) ?: [], static function (string $file) use ($directory): bool {
                if ($file === '.' || $file === '..') {
                    return false;
                }

                if (pathinfo($file, PATHINFO_EXTENSION) !== 'sql') {
                    return false;
                }

                return is_file($directory . $file);
            });

            sort($files);

            foreach ($files as $file) {
                $migrations[] = [
                    'namespace' => $namespace,
                    'path' => $directory . $file,
                    'name' => $file,
                ];
            }
        }

        return $migrations;
    }

    private static function cleanupObsoleteAddonDirectories(): void
    {
        $addonsRoot = __DIR__ . '/../../../storage/addons/';
        foreach (ObsoleteAddons::identifiers() as $addon) {
            $path = $addonsRoot . $addon;
            if (!is_dir($path)) {
                continue;
            }

            try {
                self::deleteDirectoryRecursive($path);
                Output::line("Removed obsolete plugin $addon.");
            } catch (\Throwable $e) {
                Output::warning("Could not remove obsolete plugin $addon: " . $e->getMessage());

                // Don't exit on error removing addon directory (fail gracefully).
                // Just proceed to the next one.
                continue;
            }
        }
    }

    /**
     * Recursively delete a directory, unlinking symlinks instead of following them.
     *
     * pnpm/npm trees under obsolete addons use directory symlinks; is_dir() follows
     * those links, so rmdir() later fails with "Not a directory".
     */
    private static function deleteDirectoryRecursive(string $path): void
    {
        if (is_link($path)) {
            if (!unlink($path)) {
                throw new \RuntimeException('Unable to delete symlink: ' . $path);
            }

            return;
        }

        if (!is_dir($path)) {
            if (file_exists($path) && !unlink($path)) {
                throw new \RuntimeException('Unable to delete file: ' . $path);
            }

            return;
        }

        $entries = scandir($path);
        if ($entries === false) {
            throw new \RuntimeException('Unable to read directory: ' . $path);
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $child = $path . '/' . $entry;

            // Symlinks (including dir links from package managers) must be unlinked,
            // never descended into or passed to rmdir().
            if (is_link($child) || !is_dir($child)) {
                if (!unlink($child)) {
                    throw new \RuntimeException('Unable to delete file: ' . $child);
                }
                continue;
            }

            self::deleteDirectoryRecursive($child);
        }

        if (!rmdir($path)) {
            throw new \RuntimeException('Unable to delete directory: ' . $path);
        }
    }
}
