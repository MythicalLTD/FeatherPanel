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
use App\Chat\Database;
use App\App as MainApp;
use App\Cli\CommandBuilder;
use App\Cli\Support\Output;
use App\Cli\Support\Prompt;
use App\Cli\Support\Arguments;
use Ifsnop\Mysqldump\Mysqldump;
use App\Cli\Support\Subcommands;
use App\Cli\Support\CliException;

class Snapshots extends App implements CommandBuilder
{
    private const BACKUPS_DIR = APP_STORAGE_DIR . 'backups';

    /**
     * Tables to exclude from backups and restore operations.
     */
    private const EXCLUDED_TABLES = [
        'featherpanel_server_activities',
        'featherpanel_featherzerotrust_scan_logs',
        'featherpanel_featherzerotrust_cron_logs',
        'featherpanel_chatbot_messages',
        'featherpanel_chatbot_conversations',
        'featherpanel_activity',
    ];

    public static function execute(array $args): void
    {
        // "-y" is the older spelling of --yes.
        $args = array_map(static fn (string $arg): string => $arg === '-y' ? '--yes' : $arg, $args);
        Subcommands::run(null, $args, self::getSubCommands(), [
            'list' => self::list(...),
            'create' => self::create(...),
            'download' => self::download(...),
            'restore' => self::restore(...),
            'delete' => self::delete(...),
        ], [], ['json', 'yes']);
    }

    public static function getDescription(): string
    {
        return 'Back up and restore the panel database';
    }

    public static function getSubCommands(): array
    {
        return [
            'list' => 'List snapshots, newest first [--json]',
            'create' => 'Create a snapshot. Activity, chat and scan logs are left out',
            'download' => 'Copy a snapshot somewhere else: snapshots download <file> [folder or file]',
            'restore' => 'Replace the database with a snapshot: snapshots restore <file> [--yes]',
            'delete' => 'Delete a snapshot: snapshots delete <file> [--yes]',
        ];
    }

    private static function list(Arguments $args): void
    {
        $rows = array_map(static fn (string $file): array => [
            'file' => basename($file),
            'size' => self::formatBytes((int) filesize($file)),
            'created_at' => date('Y-m-d H:i:s', (int) filemtime($file)),
        ], glob(self::BACKUPS_DIR . '/*.fpb') ?: []);
        usort($rows, static fn (array $a, array $b): int => $b['created_at'] <=> $a['created_at']);

        if ($args->has('json')) {
            Output::json($rows);
        } elseif ($rows === []) {
            Output::line('No snapshots found.');
        } else {
            Output::table(['file', 'size', 'created'], array_map(array_values(...), $rows));
        }
    }

    private static function create(): void
    {
        if (!is_dir(self::BACKUPS_DIR) && !mkdir(self::BACKUPS_DIR, 0755, true)) {
            throw new CliException('Cannot create the folder ' . self::BACKUPS_DIR);
        }
        $name = 'snapshot_' . date('Y-m-d_H-i-s') . '.fpb';
        $file = self::BACKUPS_DIR . '/' . $name;
        $db = self::database();
        $dumpSettings = [
            'add-drop-table' => true,
            'single-transaction' => true,
            'lock-tables' => false,
            'add-locks' => true,
            'extended-insert' => true,
            'disable-keys' => true,
            'skip-triggers' => false,
            'add-drop-trigger' => true,
            'routines' => true,
            'hex-blob' => true,
            'databases' => true,
            'add-drop-database' => false,
            'skip-tz-utc' => false,
            'no-autocommit' => true,
            'skip-comments' => false,
            'skip-dump-date' => false,
            'exclude-tables' => self::EXCLUDED_TABLES,
        ];
        try {
            (new Mysqldump("mysql:host={$db['host']};port={$db['port']};dbname={$db['name']}", $db['user'], $db['password'], $dumpSettings))->start($file);
        } catch (\Exception $e) {
            // Half a snapshot must not look like a usable one.
            if (is_file($file)) {
                unlink($file);
            }
            throw new CliException('Failed to create the snapshot: ' . $e->getMessage(), 0, $e);
        }
        Output::success("Created $name (" . self::formatBytes((int) filesize($file)) . ')');
    }

    private static function download(Arguments $args): void
    {
        $file = self::find($args);
        $target = $args->positional(1) ?? Prompt::ask('Copy to', 'the destination after the file name', (string) getcwd());
        if (is_dir($target)) {
            $target = rtrim($target, '/') . '/' . basename($file);
        }
        if (file_exists($target)) {
            throw new CliException("$target already exists");
        }
        if (!copy($file, $target)) {
            throw new CliException("Could not write $target");
        }
        // It holds password hashes and encrypted secrets.
        chmod($target, 0600);
        Output::success("Copied to $target");
    }

    private static function restore(Arguments $args): void
    {
        $file = self::find($args);
        // Checked before anything is dropped.
        self::assertUsable($file);
        $db = self::database();
        Prompt::confirm("Replace all data in the database \"{$db['name']}\" with " . basename($file) . '? This cannot be undone.', $args->has('yes'));

        $pdo = Database::getPdoConnection();
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        try {
            foreach ($pdo->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN) as $table) {
                if (!in_array($table, self::EXCLUDED_TABLES, true)) {
                    $pdo->exec('DROP TABLE IF EXISTS `' . str_replace('`', '``', (string) $table) . '`');
                }
            }
            self::import($file, $db);
        } finally {
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        }
        Output::success('Database restored from ' . basename($file));

        // The snapshot may be older than the panel.
        $result = Migrate::runPending($pdo);
        \App\Cache\Cache::clear();
        Output::line("{$result['executed']} newer migrations run.");
        Output::line('Only the panel database was restored: servers and files on the nodes are unchanged.');
    }

    private static function delete(Arguments $args): void
    {
        $file = self::find($args);
        Prompt::confirm('Delete ' . basename($file) . '?', $args->has('yes'));
        if (!unlink($file)) {
            throw new CliException('Could not delete the snapshot');
        }
        Output::success('Deleted ' . basename($file));
    }

    private static function find(Arguments $args): string
    {
        $file = self::BACKUPS_DIR . '/' . basename($args->requirePositional(0, 'file'));

        return is_file($file) ? $file : throw new CliException('No snapshot named ' . basename($file) . '. Run "snapshots list" to see them');
    }

    /** @return array{host: string, port: int, name: string, user: string, password: string} */
    private static function database(): array
    {
        return [
            'host' => (string) MainApp::env('DATABASE_HOST', '127.0.0.1'),
            'port' => (int) MainApp::env('DATABASE_PORT', '3306'),
            'name' => (string) MainApp::env('DATABASE_DATABASE', ''),
            'user' => (string) MainApp::env('DATABASE_USER', ''),
            'password' => (string) MainApp::env('DATABASE_PASSWORD', ''),
        ];
    }

    /** A complete dump creates tables and ends with the "Dump completed" comment. */
    private static function assertUsable(string $file): void
    {
        $handle = fopen($file, 'r');
        if ($handle === false) {
            throw new CliException('Cannot read ' . basename($file));
        }
        $createsTables = false;
        while (!$createsTables && ($line = fgets($handle)) !== false) {
            $createsTables = str_starts_with($line, 'CREATE TABLE');
        }
        fseek($handle, -min(1024, (int) filesize($file)), SEEK_END);
        $complete = str_contains((string) stream_get_contents($handle), 'Dump completed');
        fclose($handle);
        if (!$createsTables || !$complete) {
            throw new CliException(basename($file) . ' is not a complete snapshot, nothing was changed');
        }
    }

    /** @param array{host: string, port: int, name: string, user: string, password: string} $db */
    private static function import(string $file, array $db): void
    {
        // The password goes through the environment: arguments are visible to every user of the machine.
        $process = proc_open(
            ['mysql', '-h', $db['host'], '-P', (string) $db['port'], '-u', $db['user'], $db['name']],
            [0 => ['file', $file, 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            ['MYSQL_PWD' => $db['password']] + getenv()
        );
        if (!is_resource($process)) {
            throw new CliException('Could not start the mysql client');
        }
        $errors = trim((string) stream_get_contents($pipes[2]));
        fclose($pipes[2]);
        if (proc_close($process) !== 0) {
            throw new CliException('The import failed, the database is incomplete. Fix the problem and restore again: ' . $errors);
        }
    }

    /**
     * Format bytes to human-readable format.
     */
    private static function formatBytes(int $bytes, int $precision = 2): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];

        for ($i = 0; $bytes > 1024 && $i < count($units) - 1; ++$i) {
            $bytes /= 1024;
        }

        return round($bytes, $precision) . ' ' . $units[$i];
    }
}
