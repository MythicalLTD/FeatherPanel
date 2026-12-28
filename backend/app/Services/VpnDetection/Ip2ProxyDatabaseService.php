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

namespace App\Services\VpnDetection;

use IP2Proxy\Database;

/**
 * Offline lookups in an IP2Proxy BIN database (https://lite.ip2location.com/ip2proxy-lite) that the
 * operator puts in storage/data/ip2proxy. No address leaves the panel.
 */
class Ip2ProxyDatabaseService
{
    /**
     * Proxy types that count as hiding the real address. DCH, SES, AIC (data centers and crawlers)
     * and EPN (enterprise private networks) are left out: they also match company networks.
     */
    private const BLOCKED_TYPES = [
        'TOR' => 'tor',
        'VPN' => 'vpn',
        'CPN' => 'vpn',
        'PUB' => 'proxy',
        'WEB' => 'proxy',
        'RES' => 'proxy',
    ];

    private string $directory;

    public function __construct(?string $directory = null)
    {
        $this->directory = $directory ?? self::defaultDirectory();
    }

    public static function defaultDirectory(): string
    {
        return dirname(__DIR__, 3) . '/storage/data/ip2proxy';
    }

    /**
     * Look up one public address.
     *
     * @return array{success: bool, detection: ?string, error: ?string} detection is null for a clean address
     */
    public function check(string $ip): array
    {
        return $this->checkFile($this->findDatabase(), $ip);
    }

    /**
     * Reason the database cannot be used, or null when it works. Checks the current one by default.
     */
    public function problem(?string $file = null): ?string
    {
        return $this->checkFile($file ?? $this->findDatabase(), '8.8.8.8')['error'];
    }

    protected function readProxyType(string $file, string $ip): mixed
    {
        return (new Database($file, Database::FILE_IO))->lookup($ip, Database::PROXY_TYPE);
    }

    /**
     * @return array{success: bool, detection: ?string, error: ?string}
     */
    private function checkFile(?string $file, string $ip): array
    {
        if ($file === null) {
            return self::failure('No readable IP2Proxy .BIN file in storage/data/ip2proxy');
        }

        try {
            $type = $this->readProxyType($file, $ip);
        } catch (\Throwable $e) {
            return self::failure('IP2Proxy database ' . basename($file) . ' could not be read: ' . $e->getMessage());
        }

        // Real types are short codes; the library reports problems as a sentence in the same field.
        if (!is_string($type) || preg_match('/^(-|[A-Z]{3})$/', $type) !== 1) {
            return self::failure($type === Database::FIELD_NOT_SUPPORTED
                ? 'The IP2Proxy database has no proxy types, use PX2 or higher'
                : 'The IP2Proxy database has no result for the address');
        }

        return ['success' => true, 'detection' => self::BLOCKED_TYPES[$type] ?? null, 'error' => null];
    }

    /**
     * Newest database in the directory, so an update can be dropped in next to the old one.
     */
    private function findDatabase(): ?string
    {
        $files = array_filter(
            glob($this->directory . '/*.[bB][iI][nN]') ?: [],
            static fn (string $file): bool => is_file($file) && is_readable($file)
        );
        usort($files, static fn (string $a, string $b): int => (int) filemtime($b) <=> (int) filemtime($a));

        return $files[0] ?? null;
    }

    /**
     * @return array{success: bool, detection: ?string, error: ?string}
     */
    private static function failure(string $error): array
    {
        return ['success' => false, 'detection' => null, 'error' => $error];
    }
}
