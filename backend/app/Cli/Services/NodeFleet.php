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

namespace App\Cli\Services;

use App\Chat\Node;
use App\Chat\Server;
use App\Chat\VmNode;
use App\Chat\WebNode;
use App\Chat\Location;
use App\Chat\WebSpace;
use App\Chat\VmInstance;
use App\Services\Wings\Wings;
use App\Cli\Support\CliException;
use App\Services\Proxmox\Proxmox;
use App\Helpers\FeatherTailClient;
use App\Helpers\DaemonCapabilities;
use App\Services\Vm\VmInstanceUtil;
use App\Helpers\FeatherQuilldClient;
use App\Observability\NodeDaemonObservability;

/**
 * Game (Wings), VDS (Proxmox) and web hosting (FeatherQuilld) nodes behind one
 * interface. A node is addressed as "game:4", "vds:1" or "web:2", or by name.
 * Described nodes never include credentials.
 */
class NodeFleet
{
    public const TYPES = ['game', 'vds', 'web'];

    /** States in which a node cannot be relied on. */
    public const DOWN = ['unhealthy', 'unreachable'];

    /** Seconds before a node counts as unreachable. */
    private const TIMEOUT = 8;

    /**
     * @return list<array{type: string, node: array<string, mixed>}> node rows include credentials
     */
    public static function all(?string $type = null, string $search = ''): array
    {
        if ($type !== null && !in_array($type, self::TYPES, true)) {
            throw new CliException('--type must be game, vds or web');
        }
        $found = [];
        foreach ($type === null ? self::TYPES : [$type] as $current) {
            $nodes = match ($current) {
                'game' => Node::getAllNodes(),
                'vds' => VmNode::getAllVmNodes(),
                'web' => WebNode::getAllWebNodes(),
            };
            foreach ($nodes as $node) {
                if ($search === '' || str_contains(mb_strtolower($node['name'] . ' ' . $node['fqdn']), mb_strtolower($search))) {
                    $found[] = ['type' => $current, 'node' => $node];
                }
            }
        }

        return $found;
    }

    /** @return array{type: string, node: array<string, mixed>} node row, credentials included */
    public static function find(string $identifier): array
    {
        $type = null;
        $name = trim($identifier);
        if (preg_match('/^(game|vds|web):(.+)$/', $name, $match) === 1) {
            [, $type, $name] = $match;
        }
        $matches = array_values(array_filter(
            self::all($type),
            static fn (array $entry): bool => (string) $entry['node']['id'] === $name || strcasecmp((string) $entry['node']['name'], $name) === 0
        ));
        if ($matches === []) {
            throw new CliException("No node found for \"$identifier\" (use its name, or an id such as game:1, vds:1 or web:1)");
        }
        if (count($matches) > 1) {
            throw new CliException("\"$identifier\" matches several nodes, use one of: " . implode(', ', array_map(self::ref(...), $matches)));
        }

        return $matches[0];
    }

    /** Id of a node of one type, given with or without the type prefix. */
    public static function findId(string $type, string $identifier): int
    {
        $entry = self::find(str_starts_with($identifier, "$type:") ? $identifier : "$type:$identifier");

        return (int) $entry['node']['id'];
    }

    /** @param array{type: string, node: array<string, mixed>} $entry */
    public static function ref(array $entry): string
    {
        return $entry['type'] . ':' . $entry['node']['id'];
    }

    /**
     * @param array{type: string, node: array<string, mixed>} $entry
     *
     * @return array<string, mixed>
     */
    public static function describe(array $entry): array
    {
        ['type' => $type, 'node' => $node] = $entry;
        $id = (int) $node['id'];

        return [
            'id' => self::ref($entry),
            'name' => $node['name'],
            'type' => $type,
            'location' => Location::getById((int) $node['location_id'])['name'] ?? null,
            'address' => $node['scheme'] . '://' . $node['fqdn'] . ':' . ($type === 'vds' ? $node['port'] : $node['daemonListen']),
            'software' => match ($type) {
                'game' => (string) $node['daemon_type'],
                'vds' => 'proxmox',
                default => 'featherquilld',
            },
            'workloads' => match ($type) {
                'game' => Server::getCount(nodeId: $id),
                'vds' => VmInstance::countAll(null, [$id]),
                default => WebSpace::countAll(null, $id),
            },
            // Proxmox nodes have no maintenance mode.
            'maintenance' => $type === 'vds' ? null : (int) $node['maintenance_mode'] === 1,
        ];
    }

    /**
     * Ask the node how it is doing, without any cache.
     *
     * @param array{type: string, node: array<string, mixed>} $entry
     *
     * @return array{id: string, name: string, type: string, status: string, version: string|null, latency_ms: int|null, error: string|null, checks: list<array{name: string, status: string, message: string|null}>}
     */
    public static function health(array $entry): array
    {
        return [
            'id' => self::ref($entry),
            'name' => (string) $entry['node']['name'],
            'type' => $entry['type'],
        ] + ($entry['type'] === 'vds' ? self::proxmoxHealth($entry['node']) : self::daemonHealth($entry['type'], $entry['node']));
    }

    /** @param array{type: string, node: array<string, mixed>} $entry */
    public static function setMaintenance(array $entry, bool $on): void
    {
        $id = (int) $entry['node']['id'];
        $saved = match ($entry['type']) {
            'game' => Node::updateNodeById($id, ['maintenance_mode' => $on]),
            'web' => WebNode::updateWebNodeById($id, ['maintenance_mode' => $on]),
            default => throw new CliException('VDS nodes have no maintenance mode in the panel'),
        };
        if (!$saved) {
            throw new CliException('Failed to update the node, see the panel log');
        }
    }

    /**
     * Log files of the node (cluster members for a VDS node). Empty when the
     * daemon only offers one combined log.
     *
     * @param array{type: string, node: array<string, mixed>} $entry
     *
     * @return list<string>
     */
    public static function logFiles(array $entry): array
    {
        ['type' => $type, 'node' => $node] = $entry;
        if ($type === 'vds') {
            $result = self::proxmox($node)->getNodes();
            if (!$result['ok']) {
                throw new CliException('Proxmox did not answer: ' . $result['error']);
            }

            return array_values(array_column($result['nodes'], 'node'));
        }
        if ($type === 'web') {
            $body = self::quilld(FeatherQuilldClient::getSystemLogs($node, self::TIMEOUT));

            return self::fileNames($body);
        }
        if (!DaemonCapabilities::fromNode($node)->supports(DaemonCapabilities::FEATURE_SYSTEM_LOGS)) {
            return [];
        }

        return self::fileNames(self::wings($node, static fn (Wings $wings): mixed => $wings->getSystem()->listSystemLogs()));
    }

    /**
     * @param array{type: string, node: array<string, mixed>} $entry
     * @param string|null $file one of logFiles(), or null for the combined log
     *
     * @return list<string>
     */
    public static function logs(array $entry, ?string $file, int $lines): array
    {
        ['type' => $type, 'node' => $node] = $entry;
        if ($type === 'vds') {
            $result = self::proxmox($node)->apiGet('/api2/json/nodes/' . rawurlencode((string) $file) . '/journal', ['lastentries' => $lines]);
            if (!$result['ok']) {
                throw new CliException('Proxmox did not return its log (the API token needs Sys.Syslog): ' . $result['error']);
            }

            // The first and last entries are journal cursors, not log lines.
            return array_values(array_filter(
                array_map(strval(...), (array) $result['data']),
                static fn (string $line): bool => preg_match('/^s=[0-9a-f]+;/', $line) !== 1
            ));
        }
        if ($type === 'web') {
            $body = self::quilld(FeatherQuilldClient::getSystemLogFile($node, (string) $file, $lines, self::TIMEOUT));
            $content = is_array($body) ? ($body['content'] ?? $body['lines'] ?? $body['data'] ?? '') : $body;
        } elseif ($file !== null) {
            $content = self::wings($node, static fn (Wings $wings): mixed => $wings->getSystem()->getSystemLogFile($file, $lines));
        } elseif (DaemonCapabilities::fromNode($node)->supports(DaemonCapabilities::FEATURE_DIAGNOSTICS)) {
            $content = self::wings($node, static fn (Wings $wings): mixed => $wings->getSystem()->getDiagnostics(false, true, min(500, $lines), 'text'));
        } else {
            throw new CliException('This daemon does not share its log');
        }

        return array_slice(is_array($content) ? array_values(array_map(strval(...), $content)) : explode("\n", rtrim((string) $content)), -$lines);
    }

    /** @param array<string, mixed> $node */
    private static function proxmox(array $node): Proxmox
    {
        try {
            return VmInstanceUtil::buildProxmoxClientForNode(['timeout' => min(self::TIMEOUT, (int) ($node['timeout'] ?? 60))] + $node);
        } catch (\Throwable $e) {
            throw new CliException('Cannot connect to Proxmox: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * @param array<string, mixed> $node
     *
     * @return array{status: string, version: string|null, latency_ms: int|null, error: string|null, checks: list<array{name: string, status: string, message: string|null}>}
     */
    private static function proxmoxHealth(array $node): array
    {
        try {
            $client = self::proxmox($node);
        } catch (CliException $e) {
            return ['status' => 'unreachable', 'version' => null, 'latency_ms' => null, 'error' => $e->getMessage(), 'checks' => []];
        }
        $result = $client->testConnection();
        if (!$result['ok']) {
            return ['status' => 'unreachable', 'version' => null, 'latency_ms' => null, 'error' => $result['error'], 'checks' => []];
        }

        $checks = [];
        foreach ($result['nodes'] as $member) {
            $online = ($member['status'] ?? '') === 'online';
            $checks[] = [
                'name' => 'proxmox ' . ($member['node'] ?? '?'),
                'status' => $online ? 'ok' : 'down',
                'message' => $online && !empty($member['maxmem'])
                    ? sprintf('cpu %d%%, memory %d%%', 100 * (float) ($member['cpu'] ?? 0), 100 * (float) ($member['mem'] ?? 0) / (float) $member['maxmem'])
                    : null,
            ];
        }
        if ($checks === []) {
            $checks[] = ['name' => 'proxmox', 'status' => 'down', 'message' => 'The API token sees no cluster members, check its permissions'];
        }
        if (filter_var($node['feathertail_enabled'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $tail = FeatherTailClient::health($node, self::TIMEOUT);
            $checks[] = ['name' => 'feathertail', 'status' => $tail['error'] === null ? 'ok' : 'down', 'message' => $tail['error']];
        }
        $states = array_column($checks, 'status');

        return [
            'status' => !in_array('down', $states, true) ? 'healthy' : (in_array('ok', $states, true) ? 'degraded' : 'unhealthy'),
            'version' => $client->getVersion()['data']['version'] ?? null,
            'latency_ms' => $result['latency_ms'] ?? null,
            'error' => null,
            'checks' => $checks,
        ];
    }

    /**
     * @param array<string, mixed> $node
     *
     * @return array{status: string, version: string|null, latency_ms: int|null, error: string|null, checks: list<array{name: string, status: string, message: string|null}>}
     */
    private static function daemonHealth(string $type, array $node): array
    {
        $kind = $type === 'web' ? NodeDaemonObservability::KIND_WEB : NodeDaemonObservability::KIND_WINGS;
        $report = NodeDaemonObservability::fetch($kind, $node, false);
        $health = $report['health'];
        // "Unsupported" is a daemon that is online but has no health endpoint.
        $basic = $report['status'] === NodeDaemonObservability::STATUS_UNSUPPORTED;

        return [
            'status' => $basic ? 'online' : (string) $report['status'],
            'version' => $health['version'],
            'latency_ms' => $health['latency_ms'],
            'error' => $basic ? 'No detailed checks, the daemon has no health endpoint' : ($health['error'] ?? $report['legacy']['error'] ?? null),
            'checks' => array_map(static fn (array $check): array => [
                'name' => $check['name'],
                'status' => $check['status'],
                'message' => $check['error'] ?? $check['message'],
            ], array_values($health['checks'])),
        ];
    }

    /**
     * @param array<string, mixed> $node
     * @param \Closure(Wings): mixed $call
     */
    private static function wings(array $node, \Closure $call): mixed
    {
        try {
            return $call(Wings::fromNode($node, 15));
        } catch (\Exception $e) {
            throw new CliException('The node did not accept the request: ' . $e->getMessage(), 0, $e);
        }
    }

    /** @param array{ok: bool, status: int, body: mixed, error: ?string} $result */
    private static function quilld(array $result): mixed
    {
        if (!$result['ok']) {
            throw new CliException('The node did not accept the request: ' . $result['error']);
        }

        return $result['body'];
    }

    /** @return list<string> */
    private static function fileNames(mixed $body): array
    {
        $files = is_array($body) ? ($body['log_files'] ?? $body['files'] ?? $body['logs'] ?? $body) : [];
        $names = array_map(
            static fn (mixed $file): string => is_array($file) ? (string) ($file['name'] ?? $file['file'] ?? '') : (string) $file,
            is_array($files) ? array_values($files) : []
        );

        return array_values(array_filter($names, static fn (string $name): bool => $name !== ''));
    }
}
