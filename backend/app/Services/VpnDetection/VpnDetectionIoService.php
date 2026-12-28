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
 * Client for the VPNDetection API (https://docs.vpndetection.io/api?utm_source=github&utm_medium=referral&utm_campaign=integration-featherpanel).
 */
class VpnDetectionIoService
{
    private const API_BASE = 'https://api.vpndetection.io/';

    /**
     * Fields that count as hiding the real address. Residential and mobile proxies are left out:
     * they are the connections of home users with an infected device.
     */
    private const BLOCKED_FIELDS = [
        'is_vpn' => 'vpn',
        'is_tor' => 'tor',
        'is_dcproxy' => 'proxy',
        'is_ispproxy' => 'proxy',
        'is_pubproxy' => 'proxy',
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
     * Look up one public address.
     *
     * @return array{success: bool, detection: ?string, error: ?string, incomplete?: bool} detection is null for a clean address
     */
    public function check(string $ip, string $apiKey = ''): array
    {
        $headers = ['User-Agent' => 'FeatherPanel-VpnGuard/1.0'];
        if ($apiKey !== '') {
            $headers['X-Api-Key'] = $apiKey;
        }

        try {
            $response = $this->httpClient->request('GET', self::API_BASE . $ip, ['headers' => $headers]);
        } catch (\Throwable $e) {
            return self::failure($e->getMessage());
        }

        $payload = json_decode((string) $response->getBody(), true);
        if (!is_array($payload)) {
            return self::failure('Unexpected response (HTTP ' . $response->getStatusCode() . ')');
        }
        if ($response->getStatusCode() !== 200) {
            $message = is_string($payload['error'] ?? null) ? $payload['error'] : 'Request refused';

            return self::failure($message . ' (HTTP ' . $response->getStatusCode() . ')');
        }

        // Addresses of a privacy relay such as iCloud Private Relay are often listed as proxies too.
        if (($payload['is_relay'] ?? false) === true) {
            return ['success' => true, 'detection' => null, 'error' => null];
        }

        foreach (self::BLOCKED_FIELDS as $field => $detection) {
            if (($payload[$field] ?? false) === true) {
                return ['success' => true, 'detection' => $detection, 'error' => null];
            }
        }

        // The VPN field needs an API key. Without it the address is unknown, not clean.
        if (!is_bool($payload['is_vpn'] ?? null)) {
            return self::failure('Response has no VPN result for the address, set an API key') + ['incomplete' => true];
        }

        return ['success' => true, 'detection' => null, 'error' => null];
    }

    /**
     * @return array{success: bool, detection: ?string, error: ?string}
     */
    private static function failure(string $error): array
    {
        return ['success' => false, 'detection' => null, 'error' => $error];
    }
}
