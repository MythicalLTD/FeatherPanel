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

use GuzzleHttp\Client;
use GuzzleHttp\RequestOptions;
use Psr\Http\Message\StreamInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;

/**
 * Thin HTTP client for the FeatherNest agent API.
 *
 * @see https://github.com/MythicalLTD/FeatherNest
 */
class FeatherNestClient
{
    private Client $http;

    /**
     * @param string $baseUrl e.g. https://nest1.example.com:8090
     * @param int $timeout seconds for ordinary calls; create, backup and restore pass their own
     */
    public function __construct(string $baseUrl, string $tokenId, string $token, private readonly int $timeout = 30)
    {
        $this->http = new Client([
            'base_uri' => rtrim($baseUrl, '/') . '/',
            RequestOptions::HEADERS => [
                'Authorization' => 'Bearer ' . $tokenId . '.' . $token,
                'Accept' => 'application/json',
                'User-Agent' => 'FeatherPanel',
            ],
            RequestOptions::CONNECT_TIMEOUT => 5,
            RequestOptions::TIMEOUT => $timeout,
            RequestOptions::HTTP_ERRORS => true,
        ]);
    }

    /**
     * Build a client for a database host row of type feathernest.
     *
     * @param array<string, mixed> $host row from DatabaseInstance (password decrypted)
     */
    public static function forHost(array $host, int $timeout = 30): self
    {
        return new self(
            FeatherNestHost::apiUrl($host),
            (string) ($host['database_username'] ?? ''),
            (string) ($host['database_password'] ?? ''),
            $timeout
        );
    }

    /** @return array<string, mixed> */
    public function system(): array
    {
        return $this->request('GET', 'api/system');
    }

    /**
     * @param array<string, mixed> $payload see the agent's CreateRequest
     *
     * @return array<string, mixed>
     */
    public function createInstance(array $payload): array
    {
        // Image pulls and first start can take a while.
        return $this->request('POST', 'api/instances?wait=true', ['json' => $payload, 'timeout' => 300]);
    }

    /** @return list<array<string, mixed>> */
    public function listInstances(): array
    {
        $res = $this->request('GET', 'api/instances');

        return array_values($res['data'] ?? $res);
    }

    /** @return array<string, mixed> */
    public function getInstance(string $id): array
    {
        return $this->request('GET', 'api/instances/' . rawurlencode($id));
    }

    /**
     * @param array<string, mixed> $payload name, image and/or limits
     *
     * @return array<string, mixed>
     */
    public function updateInstance(string $id, array $payload): array
    {
        return $this->request('PATCH', 'api/instances/' . rawurlencode($id), ['json' => $payload, 'timeout' => 300]);
    }

    public function deleteInstance(string $id, bool $keepBackups = false): void
    {
        try {
            $this->request('DELETE', 'api/instances/' . rawurlencode($id) . ($keepBackups ? '?keep_backups=true' : ''), ['timeout' => 120]);
        } catch (FeatherNestException $e) {
            // Already gone on the agent: nothing left to clean up.
            if ($e->getStatus() !== 404) {
                throw $e;
            }
        }
    }

    /**
     * Remove every instance the agent holds for a panel server.
     *
     * @return list<string> removed instance ids
     */
    public function deleteServerInstances(string $serverUuid): array
    {
        $res = $this->request('DELETE', 'api/servers/' . rawurlencode($serverUuid) . '/instances', ['timeout' => 300]);
        if (isset($res['error']) && is_string($res['error'])) {
            throw new FeatherNestException($res['error'], 207);
        }

        return array_values(array_map('strval', $res['deleted'] ?? []));
    }

    /** @return array<string, mixed> */
    public function power(string $id, string $action): array
    {
        return $this->request('POST', 'api/instances/' . rawurlencode($id) . '/power', ['json' => ['action' => $action], 'timeout' => 240]);
    }

    /** @return array<string, mixed> */
    public function rotatePassword(string $id): array
    {
        return $this->request('POST', 'api/instances/' . rawurlencode($id) . '/rotate-password', ['json' => (object) []]);
    }

    public function logs(string $id, int $tail = 200): string
    {
        $tail = max(1, min(5000, $tail));

        return (string) $this->raw('GET', 'api/instances/' . rawurlencode($id) . '/logs?tail=' . $tail)->getBody();
    }

    /** @return list<array<string, mixed>> */
    public function backups(string $id): array
    {
        $res = $this->request('GET', 'api/instances/' . rawurlencode($id) . '/backups');

        return array_values($res['data'] ?? $res);
    }

    /** @return array<string, mixed> */
    public function createBackup(string $id): array
    {
        return $this->request('POST', 'api/instances/' . rawurlencode($id) . '/backups?wait=true', ['timeout' => 1800]);
    }

    public function deleteBackup(string $id, string $backupId): void
    {
        $this->request('DELETE', 'api/instances/' . rawurlencode($id) . '/backups/' . rawurlencode($backupId));
    }

    /** @return array<string, mixed> */
    public function restore(string $id, string $backupId): array
    {
        return $this->request('POST', 'api/instances/' . rawurlencode($id) . '/restore', ['json' => ['backup_id' => $backupId], 'timeout' => 1800]);
    }

    /**
     * Open a backup archive for streaming to the browser.
     */
    public function downloadBackup(string $id, string $backupId): StreamInterface
    {
        return $this->raw('GET', 'api/instances/' . rawurlencode($id) . '/backups/' . rawurlencode($backupId) . '/download', [
            'stream' => true,
            'timeout' => 0,
            'read_timeout' => 120,
        ])->getBody();
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    private function request(string $method, string $uri, array $options = []): array
    {
        $body = (string) $this->raw($method, $uri, $options)->getBody();
        if ($body === '') {
            return [];
        }
        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            throw new FeatherNestException('FeatherNest returned an invalid response');
        }

        return $decoded;
    }

    /**
     * @param array<string, mixed> $options
     */
    private function raw(string $method, string $uri, array $options = []): \Psr\Http\Message\ResponseInterface
    {
        try {
            return $this->http->request($method, $uri, $options);
        } catch (RequestException $e) {
            $response = $e->getResponse();
            if ($response === null) {
                throw new FeatherNestException('FeatherNest node is unreachable: ' . self::shortReason($e), 0, $e);
            }
            $status = $response->getStatusCode();
            $decoded = json_decode((string) $response->getBody(), true);
            $message = is_array($decoded) && isset($decoded['error']) && is_string($decoded['error'])
                ? $decoded['error']
                : 'FeatherNest request failed with HTTP ' . $status;
            if ($status === 401 || $status === 403) {
                $message = 'FeatherNest rejected the node token';
            }

            throw new FeatherNestException($message, $status, $e);
        } catch (GuzzleException $e) {
            throw new FeatherNestException('FeatherNest node is unreachable: ' . self::shortReason($e), 0, $e);
        }
    }

    private static function shortReason(\Throwable $e): string
    {
        // cURL messages carry the full URL; keep only the reason.
        $msg = $e->getMessage();
        if (preg_match('/cURL error \d+: ([^(]+)/', $msg, $m)) {
            return trim($m[1]);
        }

        return mb_substr($msg, 0, 200);
    }
}
