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

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;

/**
 * Client for the IP2Location.io API (https://www.ip2location.io/ip2location-documentation).
 */
class Ip2LocationService
{
    private const API_BASE = 'https://api.ip2location.io/';

    /**
     * Flags of the "proxy" object that count as hiding the real address. Data centers, crawlers
     * and enterprise private networks are left out: they also match company networks.
     */
    private const BLOCKED_FLAGS = [
        'is_tor' => 'tor',
        'is_vpn' => 'vpn',
        'is_consumer_privacy_network' => 'vpn',
        'is_public_proxy' => 'proxy',
        'is_web_proxy' => 'proxy',
        'is_residential_proxy' => 'proxy',
    ];

    private ClientInterface $httpClient;

    public function __construct(?ClientInterface $httpClient = null)
    {
        // Runs while the user waits for the sign-in, so keep the timeouts short.
        $this->httpClient = $httpClient ?? new Client([
            'connect_timeout' => 2,
            'timeout' => 4,
            'http_errors' => false,
        ]);
    }

    /**
     * Look up one public address. The API key is optional but raises the limit.
     *
     * @return array{success: bool, detection: ?string, error: ?string} detection is null for a clean address
     */
    public function check(string $ip, string $apiKey = ''): array
    {
        $options = ['query' => ['ip' => $ip, 'format' => 'json']];
        if ($apiKey !== '') {
            $options['headers'] = ['Authorization' => 'Bearer ' . $apiKey];
        }

        try {
            $response = $this->httpClient->request('GET', self::API_BASE, $options);
        } catch (\Throwable $e) {
            // An invalid header value is quoted in the message, and that would be the API key.
            return self::failure($apiKey !== '' ? str_replace($apiKey, '[key]', $e->getMessage()) : $e->getMessage());
        }

        $status = $response->getStatusCode();
        $payload = json_decode((string) $response->getBody(), true);
        if (!is_array($payload)) {
            return self::failure('Unexpected response (HTTP ' . $status . ')');
        }
        if (isset($payload['error'])) {
            $message = $payload['error']['error_message'] ?? null;

            return self::failure((is_string($message) ? $message : 'Request refused') . ' (HTTP ' . $status . ')');
        }

        // Only the Security plan says what was detected; the other plans just have "is_proxy".
        if (is_array($payload['proxy'] ?? null)) {
            foreach (self::BLOCKED_FLAGS as $flag => $detection) {
                if (($payload['proxy'][$flag] ?? false) === true) {
                    return self::result($detection);
                }
            }

            return self::result(null);
        }

        if (!is_bool($payload['is_proxy'] ?? null)) {
            return self::failure('Response has no result for the address');
        }

        return self::result($payload['is_proxy'] ? 'proxy' : null);
    }

    /**
     * @return array{success: bool, detection: ?string, error: ?string}
     */
    private static function result(?string $detection): array
    {
        return ['success' => true, 'detection' => $detection, 'error' => null];
    }

    /**
     * @return array{success: bool, detection: ?string, error: ?string}
     */
    private static function failure(string $error): array
    {
        return ['success' => false, 'detection' => null, 'error' => $error];
    }
}
