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
 * Client for the proxycheck.io v3 API (https://proxycheck.io/api/).
 */
class ProxyCheckService
{
    private const API_BASE = 'https://proxycheck.io/v3/';

    /** Pinned so a new API release cannot change the response format. */
    private const API_VERSION = '24-June-2026';

    /**
     * Detections that count as hiding the real address. "hosting", "scraper" and "compromised"
     * are left out: they also match company networks and home users with an infected device.
     */
    private const BLOCKED_DETECTIONS = ['vpn', 'proxy', 'tor'];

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
     * Look up one public address. The API key is optional but raises the daily limit.
     *
     * @return array{success: bool, detection: ?string, error: ?string} detection is null for a clean address
     */
    public function check(string $ip, string $apiKey = ''): array
    {
        $query = ['ver' => self::API_VERSION];
        if ($apiKey !== '') {
            $query['key'] = $apiKey;
        }

        try {
            $response = $this->httpClient->request('GET', self::API_BASE . $ip, ['query' => $query]);
        } catch (\Throwable $e) {
            // Guzzle puts the full URL, and with it the API key, in its messages.
            $message = $apiKey !== '' ? str_replace([$apiKey, rawurlencode($apiKey)], '[key]', $e->getMessage()) : $e->getMessage();

            return self::failure($message);
        }

        $payload = json_decode((string) $response->getBody(), true);
        if (!is_array($payload)) {
            return self::failure('Unexpected response (HTTP ' . $response->getStatusCode() . ')');
        }

        // "warning" (for example close to the daily limit) still carries a result.
        if (!in_array($payload['status'] ?? null, ['ok', 'warning'], true)) {
            $message = is_string($payload['message'] ?? null) ? $payload['message'] : 'Request refused';

            return self::failure($message . ' (HTTP ' . $response->getStatusCode() . ')');
        }

        // The result is keyed by address, which the API may write differently for IPv6.
        foreach ($payload as $entry) {
            if (!is_array($entry) || !is_array($entry['detections'] ?? null)) {
                continue;
            }
            foreach (self::BLOCKED_DETECTIONS as $detection) {
                if (($entry['detections'][$detection] ?? false) === true) {
                    return ['success' => true, 'detection' => $detection, 'error' => null];
                }
            }

            return ['success' => true, 'detection' => null, 'error' => null];
        }

        return self::failure('Response has no result for the address');
    }

    /**
     * @return array{success: bool, detection: ?string, error: ?string}
     */
    private static function failure(string $error): array
    {
        return ['success' => false, 'detection' => null, 'error' => $error];
    }
}
