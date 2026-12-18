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

namespace App\FastChat;

use App\App;
use Predis\Client;

class Redis
{
    private $redis;

    public function __construct()
    {
        $app = App::getInstance(true);
        $app->loadEnv();
        $options = self::connectionOptions(
            (string) App::env('REDIS_HOST', '127.0.0.1'),
            App::env('REDIS_PORT', '6379'),
            (string) App::env('REDIS_PASSWORD', ''),
        );
        $client = new Client($options);
        $this->redis = $client;
    }

    /**
     * Pure Predis connection options from host/port/password (no I/O).
     *
     * @return array{scheme: string, host: string, port: int, password?: string}
     */
    public static function connectionOptions(string $host, int | string $port, string $password = ''): array
    {
        $options = [
            'scheme' => 'tcp',
            'host' => $host !== '' ? $host : '127.0.0.1',
            'port' => (int) $port,
        ];
        if ($password !== '') {
            $options['password'] = $password;
        }

        return $options;
    }

    public function getRedis(): Client
    {
        return $this->redis;
    }

    public function testConnection(): bool
    {
        try {
            $redis = $this->getRedis();
            $redis->connect();

            return $redis->isConnected();
        } catch (\Exception $e) {
            App::getInstance(true)->getLogger()->error('Failed to connect to Redis: ' . $e->getMessage());

            return false;
        }
    }
}
