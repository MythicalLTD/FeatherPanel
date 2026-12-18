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

namespace App\Services\Server\Schedules;

use App\Chat\Server;
use GuzzleHttp\Client;
use App\Chat\SpellVariable;
use App\Chat\ServerVariable;
use App\Services\Wings\Wings;
use App\Services\Webhooks\WebhookSender;

/**
 * {@see ScheduleStepGateway} backed by the server's daemon and a pinned outbound HTTP client.
 */
final class WingsScheduleStepGateway implements ScheduleStepGateway
{
    private ?Wings $wings = null;

    /**
     * @param array<string, mixed> $server server row
     * @param array<string, mixed> $node node row
     */
    public function __construct(private array $server, private array $node)
    {
    }

    public function resources(): array
    {
        $response = $this->wings()->getServer()->getServer((string) $this->server['uuid']);
        if (!$response->isSuccessful()) {
            throw new \RuntimeException('Could not read the server status: ' . $response->getError());
        }
        $data = $response->getData();
        $data = is_array($data) ? $data : [];
        $util = is_array($data['utilization'] ?? null) ? $data['utilization'] : (is_array($data['resources'] ?? null) ? $data['resources'] : []);
        $state = (string) ($data['state'] ?? $util['state'] ?? 'unknown');

        $cpuLimit = (float) ($this->server['cpu'] ?? 0);
        $cpu = isset($util['cpu_absolute']) && is_numeric($util['cpu_absolute']) ? (float) $util['cpu_absolute'] : null;
        $memLimit = isset($util['memory_limit_bytes']) && (float) $util['memory_limit_bytes'] > 0
            ? (float) $util['memory_limit_bytes']
            : (float) ($this->server['memory'] ?? 0) * 1048576;
        $mem = isset($util['memory_bytes']) && is_numeric($util['memory_bytes']) ? (float) $util['memory_bytes'] : null;
        $diskLimit = (float) ($this->server['disk'] ?? 0) * 1048576;
        $disk = isset($util['disk_bytes']) && is_numeric($util['disk_bytes']) ? (float) $util['disk_bytes'] : null;

        return [
            'state' => strtolower($state),
            'cpu_percent' => $cpu === null ? null : ($cpuLimit > 0 ? $cpu / $cpuLimit * 100 : $cpu),
            'memory_percent' => $mem === null || $memLimit <= 0 ? null : $mem / $memLimit * 100,
            'disk_percent' => $disk === null || $diskLimit <= 0 ? null : $disk / $diskLimit * 100,
        ];
    }

    public function consoleLines(): array
    {
        $response = $this->wings()->getServer()->getServerLogs((string) $this->server['uuid'], 100);
        if (!$response->isSuccessful()) {
            throw new \RuntimeException('Could not read the console: ' . $response->getError());
        }
        $data = $response->getData();
        $lines = is_array($data) ? ($data['data'] ?? $data) : explode("\n", (string) $data);
        if (!is_array($lines)) {
            return [];
        }
        $out = [];
        foreach ($lines as $line) {
            if (is_scalar($line)) {
                foreach (explode("\n", (string) $line) as $part) {
                    $out[] = $part;
                }
            }
        }

        return $out;
    }

    public function readFile(string $path): ?string
    {
        $response = $this->wings()->getServer()->getFileContentsRaw((string) $this->server['uuid'], $path);
        if ($response->getStatusCode() === 404) {
            return null;
        }
        if (!$response->isSuccessful()) {
            $error = $response->getError();
            if (stripos($error, 'not found') !== false || stripos($error, 'not exist') !== false) {
                return null;
            }
            throw new \RuntimeException('Could not read ' . $path . ': ' . $error);
        }
        $data = $response->getData();

        return is_string($data) ? $data : (string) json_encode($data);
    }

    public function writeFile(string $path, string $content): void
    {
        $this->check($this->wings()->getServer()->writeFile((string) $this->server['uuid'], $path, $content), 'write ' . $path);
    }

    public function copyFile(string $source, string $destinationDirectory, string $name, bool $overwrite): void
    {
        $this->check($this->wings()->getServer()->copyFiles((string) $this->server['uuid'], $source, $destinationDirectory, $name, $overwrite), 'copy ' . $source);
    }

    public function deleteFiles(string $root, array $files, bool $useTrash): void
    {
        $this->check($this->wings()->getServer()->deleteFiles((string) $this->server['uuid'], $root, $files, ['use_trash' => $useTrash]), 'delete files in ' . $root);
    }

    public function compressFiles(string $root, array $files, string $name, string $extension): ?string
    {
        $response = $this->wings()->getServer()->compressFiles((string) $this->server['uuid'], $root, $files, $name, $extension, null, true);
        $this->check($response, 'compress files in ' . $root);
        $data = $response->getData();

        return is_array($data) && isset($data['name']) && is_string($data['name']) ? $data['name'] : null;
    }

    public function pullFile(string $url, string $directory, string $fileName): void
    {
        [$pin, $error] = WebhookSender::pin($url);
        if ($pin === null) {
            throw new \RuntimeException('The download URL is not allowed: ' . WebhookSender::errorMessage($error));
        }
        $this->check($this->wings()->getServer()->pullFile((string) $this->server['uuid'], $url, $directory, $fileName !== '' ? $fileName : null), 'download ' . $url);
    }

    public function httpRequest(string $method, string $url, array $headers, ?string $body, int $timeout): array
    {
        [$pin, $error] = WebhookSender::pin($url);
        if ($pin === null) {
            throw new \RuntimeException(str_replace('webhook', 'request', WebhookSender::errorMessage($error)));
        }
        $headerMap = ['User-Agent' => 'FeatherPanel-Schedules/1.0'];
        foreach ($headers as $header) {
            $headerMap[$header['name']] = $header['value'];
        }
        $options = $pin + ['headers' => $headerMap];
        if ($body !== null) {
            $options['body'] = $body;
        }

        try {
            $response = (new Client([
                'timeout' => $timeout,
                'connect_timeout' => min(5, $timeout),
                'allow_redirects' => false,
                'http_errors' => false,
                'stream' => true,
            ]))->request($method, $url, $options);
        } catch (\Throwable $e) {
            throw new \RuntimeException('HTTP request failed: ' . $e->getMessage());
        }
        $snippet = '';
        $stream = $response->getBody();
        while (!$stream->eof() && strlen($snippet) < 8192) {
            $chunk = $stream->read(8192 - strlen($snippet));
            if ($chunk === '') {
                break;
            }
            $snippet .= $chunk;
        }
        $stream->close();

        return ['status' => $response->getStatusCode(), 'body' => mb_convert_encoding($snippet, 'UTF-8', 'UTF-8')];
    }

    public function updateStartupVariable(string $envVariable, string $value): void
    {
        $serverId = (int) $this->server['id'];
        $fresh = Server::getServerById($serverId) ?? $this->server;
        $target = null;
        foreach (SpellVariable::getVariablesBySpellId((int) ($fresh['spell_id'] ?? 0)) as $variable) {
            if (strcasecmp((string) $variable['env_variable'], $envVariable) === 0) {
                $target = $variable;
                break;
            }
        }
        if ($target === null) {
            throw new \RuntimeException('Startup variable not found: ' . $envVariable);
        }
        if ((int) $target['user_editable'] !== 1 || (int) $target['user_viewable'] !== 1) {
            throw new \RuntimeException('Startup variable is not editable: ' . $envVariable);
        }
        if (!ServerVariable::updateSpecificServerVariables($serverId, [['variable_id' => (int) $target['id'], 'variable_value' => $value]])) {
            throw new \RuntimeException('Could not save startup variable ' . $envVariable);
        }
        $this->check($this->wings()->getServer()->syncServer((string) $fresh['uuid']), 'sync the server');
    }

    public function sleep(int $seconds): void
    {
        if ($seconds > 0) {
            sleep($seconds);
        }
    }

    public function now(): int
    {
        return time();
    }

    private function wings(): Wings
    {
        return $this->wings ??= Wings::fromNode($this->node, 30);
    }

    private function check(\App\Services\Wings\WingsResponse $response, string $what): void
    {
        if (!$response->isSuccessful()) {
            throw new \RuntimeException('Could not ' . $what . ': ' . $response->getError());
        }
    }
}
