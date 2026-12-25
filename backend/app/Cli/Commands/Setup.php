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
use App\Helpers\XChaCha20;
use App\Cli\CommandBuilder;
use App\Cli\Support\Output;
use App\Cli\Support\Prompt;
use App\Cli\Support\Arguments;
use App\Cli\Support\Subcommands;
use App\Cli\Support\CliException;

class Setup extends App implements CommandBuilder
{
    private const OPTIONS = ['db-host', 'db-port', 'db-name', 'db-user', 'db-password', 'redis-host', 'redis-password'];

    private static function setup(Arguments $args): void
    {
        $file = APP_STORAGE_DIR . 'config/.env';
        if (file_exists($file) && !$args->has('force')) {
            throw new CliException('The panel is already set up. Replacing it creates a new encryption key, so saved node tokens and passwords become unreadable. Add --force to do it anyway');
        }

        $host = $args->get('db-host') ?? Prompt::ask('Database host', '--db-host', '127.0.0.1');
        $port = $args->has('db-port') ? (string) $args->int('db-port', 3306, 1, 65535) : Prompt::ask('Database port', '--db-port', '3306');
        $name = $args->get('db-name') ?? Prompt::ask('Database name', '--db-name', 'featherpanel');
        $user = $args->get('db-user') ?? Prompt::ask('Database user', '--db-user', 'featherpanel');
        $password = $args->get('db-password') ?? Prompt::secret('Database password', '--db-password');
        $redisHost = $args->get('redis-host') ?? Prompt::ask('Redis host', '--redis-host', '127.0.0.1');
        $redisPassword = $args->get('redis-password') ?? Prompt::secret('Redis password (empty for none)', '--redis-password');

        $env = [
            'DATABASE_HOST' => $host,
            'DATABASE_PORT' => $port,
            'DATABASE_USER' => $user,
            'DATABASE_PASSWORD' => $password,
            'DATABASE_DATABASE' => $name,
            'DATABASE_ENCRYPTION' => 'xchacha20',
            'DATABASE_ENCRYPTION_KEY' => XChaCha20::generateStrongKey(true),
            'REDIS_PASSWORD' => $redisPassword,
            'REDIS_HOST' => $redisHost,
        ];
        foreach ($env as $key => $value) {
            if (preg_match('/[\r\n]/', $value) === 1) {
                throw new CliException("$key must be on one line");
            }
        }
        try {
            new \PDO("mysql:host=$host;port=$port;dbname=$name", $user, $password, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        } catch (\PDOException $e) {
            throw new CliException('Cannot connect to the database, nothing was saved: ' . $e->getMessage(), 0, $e);
        }

        if (file_exists($file)) {
            $backup = $file . '.' . date('YmdHis') . '.bak';
            if (!copy($file, $backup)) {
                throw new CliException('Could not back up the existing .env, nothing was changed');
            }
            chmod($backup, 0600);
            Output::line("The previous setup was saved as $backup");
        }
        $content = implode("\n", array_map(static fn (string $key, string $value): string => "$key=$value", array_keys($env), $env)) . "\n";
        if (file_put_contents($file, $content) === false) {
            throw new CliException("Could not write $file");
        }
        Output::success('Connected and saved. Next: run "migrate", then "users create"');
    }

    public static function execute(array $args): void
    {
        Subcommands::run(null, ['setup', 'run', ...array_slice($args, 1)], ['run' => self::getDescription()], [
            'run' => self::setup(...),
        ], self::OPTIONS, ['force'], needsPanel: false);
    }

    public static function getDescription(): string
    {
        return 'Connect the panel to its database and write storage/config/.env. Asks for what you leave out: [--db-host] [--db-port] [--db-name] [--db-user] [--db-password] [--redis-host] [--redis-password] [--force to replace an existing setup]';
    }

    public static function getSubCommands(): array
    {
        return [];
    }
}
