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

namespace App\Services\FeatherNest;

use App\App;
use App\Chat\ServerDatabase;
use App\Chat\DatabaseInstance;
use App\Helpers\RemoteDatabaseProvisioner;

/**
 * Provisions and removes server databases that live on FeatherNest nodes.
 *
 * Each instance is also a row in featherpanel_server_databases, so the rest of
 * the panel (database list, limits, Database Browser, query runner, import and
 * export) keeps working: the nest_* columns override the host's address, port
 * and type for that row.
 */
class FeatherNestInstances
{
    /** Agent identifiers are capped at 32 characters. */
    public const MAX_NAME_LENGTH = 32;

    /**
     * Create an instance on a FeatherNest node and record it for the server.
     *
     * @param array<string, mixed> $server
     * @param array<string, mixed> $host FeatherNest host row (decrypted)
     *
     * @throws FeatherNestException when the node refuses or cannot be reached
     * @throws \InvalidArgumentException on invalid input
     *
     * @return array<string, mixed> the stored server database row
     */
    public static function provision(array $server, array $host, string $engine, string $namePart, ?FeatherNestClient $client = null): array
    {
        if (!FeatherNestHost::isFeatherNest($host)) {
            throw new \InvalidArgumentException('Database host is not a FeatherNest node');
        }
        $settings = FeatherNestHost::settings($host);
        if (!in_array($engine, $settings['engines'], true)) {
            throw new \InvalidArgumentException('This node does not offer ' . $engine . '. Available: ' . implode(', ', $settings['engines']));
        }

        $serverId = (int) $server['id'];
        $max = $settings['max_instances_per_server'];
        if ($max > 0 && self::countOnHost($serverId, (int) $host['id']) >= $max) {
            throw new \InvalidArgumentException('This server already has the maximum of ' . $max . ' instances on this node');
        }

        $databaseName = 's' . $serverId . '_' . $namePart;
        $nameError = RemoteDatabaseProvisioner::validateDatabaseName($namePart, $databaseName);
        if ($nameError !== null) {
            throw new \InvalidArgumentException($nameError);
        }
        if (strlen($databaseName) > self::MAX_NAME_LENGTH) {
            throw new \InvalidArgumentException('Database name is too long. Use at most ' . (self::MAX_NAME_LENGTH - strlen('s' . $serverId . '_')) . ' characters');
        }
        if (ServerDatabase::getServerDatabaseByServerAndName($serverId, $databaseName)) {
            throw new \InvalidArgumentException('A database with this name already exists');
        }

        $instanceId = self::newInstanceId();
        $username = $engine === 'redis' ? null : 'u' . $serverId . '_' . RemoteDatabaseProvisioner::generateRandomString(10);
        $payload = [
            'id' => $instanceId,
            'server_uuid' => (string) $server['uuid'],
            'name' => mb_substr((string) ($server['name'] ?? '') . ' / ' . $namePart, 0, 120),
            'engine' => FeatherNestHost::toAgentEngine($engine),
            'exposure' => $settings['exposure'],
            'limits' => $settings['default_limits'],
        ];
        if ($engine !== 'redis') {
            $payload['database'] = $databaseName;
            $payload['username'] = $username;
        }

        $client ??= FeatherNestClient::forHost($host);
        $created = $client->createInstance($payload);
        $conn = is_array($created['connection'] ?? null) ? $created['connection'] : [];

        $private = ($created['exposure'] ?? $settings['exposure']) === 'private';
        $row = [
            'server_id' => $serverId,
            'database_host_id' => (int) $host['id'],
            // Redis has no named databases; the name is a label and the URI uses db 0.
            'database' => $databaseName,
            'username' => (string) ($conn['username'] ?? $username ?? 'default'),
            'password' => (string) ($conn['password'] ?? ''),
            'remote' => '%',
            'max_connections' => 0,
            'nest_instance_id' => $instanceId,
            'nest_engine' => $engine,
            'nest_host' => (string) ($private ? ($conn['internal_host'] ?? '') : ($conn['host'] ?? $host['database_host'])),
            'nest_port' => (int) ($private ? ($conn['internal_port'] ?? 0) : ($conn['port'] ?? 0)),
            'nest_exposure' => $private ? 'private' : 'public',
            'nest_limits' => (string) json_encode($created['limits'] ?? $settings['default_limits']),
        ];
        $id = $row['password'] === '' ? false : ServerDatabase::createServerDatabase($row);
        if (!$id) {
            self::safeDelete($client, $instanceId);

            throw new \RuntimeException('Failed to record the new database instance');
        }

        return ServerDatabase::getServerDatabaseWithDetails($id) ?? [];
    }

    /**
     * Remove the instance from its node. The caller deletes the panel row.
     *
     * @param array<string, mixed> $database server database row
     * @param array<string, mixed> $host
     */
    public static function destroy(array $database, array $host): void
    {
        if (!self::isNestRow($database)) {
            return;
        }
        FeatherNestClient::forHost($host, 120)->deleteInstance((string) $database['nest_instance_id']);
    }

    /**
     * Remove every FeatherNest instance of a server that is being deleted, on
     * every node it used. Never throws; failures are logged.
     *
     * @param array<string, mixed> $server
     *
     * @return list<int> ids of server database rows whose instance was removed
     */
    public static function cleanupServer(array $server): array
    {
        $removed = [];
        $hosts = [];
        foreach (ServerDatabase::getServerDatabasesByServerId((int) $server['id']) as $database) {
            if (!self::isNestRow($database)) {
                continue;
            }
            $hostId = (int) $database['database_host_id'];
            $hosts[$hostId] ??= DatabaseInstance::getDatabaseById($hostId);
            if (!$hosts[$hostId]) {
                continue;
            }
            try {
                self::destroy($database, $hosts[$hostId]);
                $removed[] = (int) $database['id'];
            } catch (\Throwable $e) {
                App::getInstance(true)->getLogger()->error('FeatherNest: failed to remove instance ' . $database['nest_instance_id'] . ': ' . $e->getMessage());
            }
        }
        // Sweep anything the agent still holds for this server (e.g. rows lost earlier).
        foreach (array_filter($hosts) as $host) {
            try {
                FeatherNestClient::forHost($host, 300)->deleteServerInstances((string) $server['uuid']);
            } catch (\Throwable $e) {
                App::getInstance(true)->getLogger()->error('FeatherNest: failed to sweep instances of server ' . $server['uuid'] . ': ' . $e->getMessage());
            }
        }

        return $removed;
    }

    /**
     * Rotate the instance password on the node and store the new one.
     *
     * @param array<string, mixed> $database
     * @param array<string, mixed> $host
     */
    public static function rotatePassword(array $database, array $host): string
    {
        $res = FeatherNestClient::forHost($host)->rotatePassword((string) $database['nest_instance_id']);
        $password = (string) ($res['connection']['password'] ?? '');
        if ($password === '') {
            throw new FeatherNestException('FeatherNest did not return the new password');
        }
        if (!ServerDatabase::updateServerDatabase((int) $database['id'], ['password' => $password])) {
            throw new \RuntimeException('The password was changed on the node but could not be saved in the panel');
        }

        return $password;
    }

    /**
     * Panel view of an instance: connection details from the panel, live state from the node.
     *
     * @param array<string, mixed> $database
     * @param array<string, mixed> $host
     * @param array<string, mixed>|null $live response of FeatherNestClient::getInstance, if fetched
     *
     * @return array<string, mixed>
     */
    public static function view(array $database, array $host, bool $showPassword, ?array $live = null): array
    {
        $connectHost = FeatherNestHost::connectionHost($database, $host);
        $limits = json_decode((string) ($database['nest_limits'] ?? ''), true);
        $view = [
            'instance_id' => (string) $database['nest_instance_id'],
            'engine' => (string) $database['nest_engine'],
            'exposure' => (string) ($database['nest_exposure'] ?? 'public'),
            'host' => $connectHost,
            'port' => (int) ($database['nest_port'] ?? 0),
            'uri' => FeatherNestHost::connectionUri($database, $connectHost, $showPassword),
            'limits' => is_array($limits) ? $limits : null,
            'browsable' => in_array($database['nest_engine'], FeatherNestHost::SQL_ENGINES, true)
                && ($database['nest_exposure'] ?? 'public') === 'public',
        ];
        if ($live !== null) {
            $view['state'] = $live['state'] ?? null;
            $view['state_reason'] = $live['state_reason'] ?? null;
            $view['image'] = $live['image'] ?? null;
            $view['stats'] = $live['stats'] ?? null;
            $view['backups'] = (int) ($live['backups'] ?? 0);
            if (isset($live['limits']) && is_array($live['limits'])) {
                $view['limits'] = $live['limits'];
            }
        }

        return $view;
    }

    /**
     * @param array<string, mixed> $database
     */
    public static function isNestRow(array $database): bool
    {
        return !empty($database['nest_instance_id']);
    }

    private static function countOnHost(int $serverId, int $hostId): int
    {
        $n = 0;
        foreach (ServerDatabase::getServerDatabasesByServerId($serverId) as $row) {
            if ((int) $row['database_host_id'] === $hostId && self::isNestRow($row)) {
                ++$n;
            }
        }

        return $n;
    }

    private static function newInstanceId(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0F) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }

    private static function safeDelete(FeatherNestClient $client, string $instanceId): void
    {
        try {
            $client->deleteInstance($instanceId);
        } catch (\Throwable $e) {
            App::getInstance(true)->getLogger()->error('FeatherNest: rollback of instance ' . $instanceId . ' failed: ' . $e->getMessage());
        }
    }
}
