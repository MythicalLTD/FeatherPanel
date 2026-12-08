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

namespace App\Services\Wings;

use App\App;
use App\Chat\Node;
use App\Chat\Server;
use App\Helpers\DaemonCapabilities;
use App\Services\Wings\Exceptions\WingsConnectionException;

/**
 * Talks to FeatherWings about the firewall rules derived from allocations
 * (system.allocation_firewall, /api/firewall/allocations).
 *
 * Wings derives the rules from the allocations in each server's configuration,
 * so allocation changes only need a server sync; the node toggle is pushed as a
 * config patch, which Wings applies without a restart.
 */
class AllocationFirewallSync
{
    /**
     * Whether the toggle or backend differ between two node rows.
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     */
    public static function settingsChanged(array $before, array $after): bool
    {
        return !empty($before['allocation_firewall_enabled']) !== !empty($after['allocation_firewall_enabled'])
            || Node::allocationFirewallBackend($before) !== Node::allocationFirewallBackend($after);
    }

    /**
     * Push the node's toggle and backend to Wings.
     *
     * @param array<string, mixed> $node
     *
     * @return array{applied: bool, error?: string, code?: string}
     */
    public static function pushSettings(array $node): array
    {
        if (!DaemonCapabilities::fromNode($node)->supports(DaemonCapabilities::FEATURE_ALLOC_FIREWALL)) {
            return ['applied' => false, 'code' => 'ALLOCATION_FIREWALL_DAEMON_UNSUPPORTED', 'error' => 'This daemon does not support the allocation firewall'];
        }

        try {
            $result = Wings::fromNode($node, 15)->getConfig()->patchConfig([
                'system.allocation_firewall.enabled' => !empty($node['allocation_firewall_enabled']),
                'system.allocation_firewall.backend' => Node::allocationFirewallBackend($node),
            ], false);
            // FeatherWings answers applied=false when ignore_panel_config_updates is set.
            if (($result['applied'] ?? true) === false) {
                return ['applied' => false, 'code' => 'ALLOCATION_FIREWALL_CONFIG_IGNORED', 'error' => 'The node ignores panel config updates (ignore_panel_config_updates)'];
            }

            return ['applied' => true];
        } catch (WingsConnectionException $e) {
            App::getInstance(true)->getLogger()->warning(
                'Failed to push allocation firewall settings to node ' . ($node['id'] ?? '?') . ': ' . $e->getMessage()
            );

            return ['applied' => false, 'code' => 'ALLOCATION_FIREWALL_NODE_UNREACHABLE', 'error' => 'Could not reach the node'];
        } catch (\Throwable $e) {
            App::getInstance(true)->getLogger()->warning(
                'Failed to push allocation firewall settings to node ' . ($node['id'] ?? '?') . ': ' . $e->getMessage()
            );

            return ['applied' => false, 'code' => 'ALLOCATION_FIREWALL_PUSH_FAILED', 'error' => 'Wings rejected the allocation firewall settings: ' . $e->getMessage()];
        }
    }

    /**
     * Ask Wings to re-fetch the configuration of these servers so it sees
     * their current allocations.
     *
     * Each call is a single attempt. When a node cannot be reached, the other
     * servers on that node are not tried, so an offline node costs one
     * connection timeout instead of one per server. Failed servers are logged
     * and returned so callers can report them; Wings also re-reads every
     * server configuration when it starts.
     *
     * @param list<int|string|null> $serverIds
     *
     * @return array{synced: int, failed: list<int>}
     */
    public static function syncServers(array $serverIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $serverIds), fn (int $id) => $id > 0)));
        $synced = 0;
        $failed = [];
        $nodes = [];
        $unreachable = [];
        foreach ($ids as $serverId) {
            $server = Server::getServerById($serverId);
            if (!$server || empty($server['uuid'])) {
                continue;
            }
            $nodeId = (int) ($server['node_id'] ?? 0);
            if (!array_key_exists($nodeId, $nodes)) {
                $nodes[$nodeId] = $nodeId > 0 ? Node::getNodeById($nodeId) : null;
            }
            $node = $nodes[$nodeId];
            if (!$node) {
                continue;
            }
            if (isset($unreachable[$nodeId])) {
                $failed[] = $serverId;
                continue;
            }
            try {
                Wings::fromNode($node, 10)->getConnection()->post('/api/servers/' . $server['uuid'] . '/sync', [], [], 0);
                ++$synced;
            } catch (WingsConnectionException $e) {
                $unreachable[$nodeId] = true;
                $failed[] = $serverId;
                App::getInstance(true)->getLogger()->warning(
                    'Failed to sync server allocations to Wings, skipping the rest of node ' . $nodeId . ': ' . $e->getMessage() . ' (server: ' . $server['uuid'] . ')'
                );
            } catch (\Throwable $e) {
                $failed[] = $serverId;
                App::getInstance(true)->getLogger()->warning(
                    'Failed to sync server allocations to Wings: ' . $e->getMessage() . ' (server: ' . $server['uuid'] . ')'
                );
            }
        }

        return ['synced' => $synced, 'failed' => $failed];
    }

    /**
     * Live status from Wings.
     *
     * @param array<string, mixed> $node
     *
     * @return array<string, mixed>
     */
    public static function status(array $node): array
    {
        return Wings::fromNode($node, 20)->getConnection()->get('/api/firewall/allocations', [], 1);
    }

    /**
     * Reconcile now, or only return the planned changes.
     *
     * @param array<string, mixed> $node
     *
     * @return array<string, mixed>
     */
    public static function reconcile(array $node, bool $dryRun): array
    {
        $endpoint = '/api/firewall/allocations/reconcile' . ($dryRun ? '?dry_run=1' : '');

        return Wings::fromNode($node, 30)->getConnection()->post($endpoint, [], [], 1);
    }
}
