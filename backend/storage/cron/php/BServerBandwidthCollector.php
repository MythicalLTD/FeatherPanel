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

namespace App\Cron;

use App\App;
use App\Chat\Node;
use App\Chat\Database;
use App\Services\Wings\Wings;
use GuzzleHttp\Promise\Utils;
use App\Helpers\ServerBandwidth;
use App\Helpers\DaemonCapabilities;
use App\Cli\Utils\MinecraftColorCodeSupport;
use App\Services\Notifications\InboxNotifier;
use App\Chat\ServerBandwidth as BandwidthStore;

/**
 * BServerBandwidthCollector - every 15 minutes, reads the daily network traffic of
 * every game server from each FeatherWings node (one /api/system/bandwidth call per
 * node, in parallel) and stores it per server, UTC day and node. Then it tells
 * owners when a server reaches the warning share or the whole of its transfer
 * quota, once per period. Wings itself throttles or stops servers over quota.
 */
class BServerBandwidthCollector implements TimeTask
{
    private const WINGS_TIMEOUT = 10;

    /** Days asked from a node that has never reported (Wings keeps 100). */
    private const BACKFILL_DAYS = 100;

    public function run()
    {
        $cron = new Cron('server-bandwidth-collector', '15M');
        $force = getenv('FP_CRON_FORCE') === '1';
        try {
            $cron->runIfDue(function () {
                $this->processTask();
            }, $force);
        } catch (\Exception $e) {
            $app = App::getInstance(false, true);
            $app->getLogger()->error('Failed to process ServerBandwidthCollector: ' . $e->getMessage());
        }
    }

    /** How many days to ask a node for: since its newest stored day (to fill gaps), at least two. */
    public static function daysToAsk(?string $latestDay, ?int $now = null): int
    {
        if ($latestDay === null) {
            return self::BACKFILL_DAYS;
        }
        $latest = strtotime($latestDay . ' 00:00:00 UTC');
        if ($latest === false) {
            return self::BACKFILL_DAYS;
        }
        $today = (int) strtotime(gmdate('Y-m-d', $now ?? time()) . ' 00:00:00 UTC');

        return max(2, min(self::BACKFILL_DAYS, (int) round(($today - $latest) / 86400) + 1));
    }

    private function processTask(): void
    {
        // Stored days still age out while collection is turned off.
        $pruned = BandwidthStore::prune();
        $settings = ServerBandwidth::settings();
        if (!$settings['enabled']) {
            return;
        }
        MinecraftColorCodeSupport::sendOutputWithNewLine('&aProcessing ServerBandwidthCollector...');

        $pdo = Database::getPdoConnection();
        $servers = $pdo->query('SELECT id, uuid, uuidShort, name, owner_id, node_id, bandwidth_limit_gb, bandwidth_bonus_gb, bandwidth_bonus_period FROM featherpanel_servers WHERE node_id IS NOT NULL')
            ->fetchAll(\PDO::FETCH_ASSOC);
        if ($servers === []) {
            MinecraftColorCodeSupport::sendOutputWithNewLine('&7No servers to collect bandwidth for');

            return;
        }

        // Keyed by UUID across all nodes: a node may still report a server that moved away.
        $idByUuid = [];
        $nodeIds = [];
        foreach ($servers as $server) {
            $idByUuid[(string) $server['uuid']] = (int) $server['id'];
            $nodeIds[(int) $server['node_id']] = true;
        }
        // Nodes that stored traffic within the catch-up window are asked too: a node that a
        // server moved away from keeps the days it counted after its last poll, and a run that
        // reaches it stores them, even when it was offline for days after the move.
        foreach (BandwidthStore::nodesSince(gmdate('Y-m-d', time() - (self::BACKFILL_DAYS - 1) * 86400)) as $recentNodeId) {
            $nodeIds[$recentNodeId] = true;
        }

        $promises = [];
        foreach (Node::getNodesByIds(array_keys($nodeIds)) as $node) {
            $nodeId = (int) ($node['id'] ?? 0);
            if ($nodeId <= 0 || !DaemonCapabilities::fromNode($node)->supports(DaemonCapabilities::FEATURE_BANDWIDTH)) {
                continue;
            }
            try {
                $promises[$nodeId] = Wings::fromNode($node, self::WINGS_TIMEOUT)
                    ->getConnection()
                    ->getAsync('/api/system/bandwidth?days=' . self::daysToAsk(BandwidthStore::latestDay($nodeId)));
            } catch (\Throwable $e) {
                // Node misconfigured: nothing collected from it this run.
            }
        }

        $stored = 0;
        $reached = 0;
        foreach (Utils::settle($promises)->wait() as $nodeId => $outcome) {
            // Unreachable nodes and Wings versions without bandwidth support (404) are skipped quietly.
            if (($outcome['state'] ?? '') !== 'fulfilled' || !is_array($outcome['value']['servers'] ?? null)) {
                continue;
            }
            ++$reached;
            $rows = [];
            foreach ($outcome['value']['servers'] as $uuid => $days) {
                $serverId = $idByUuid[(string) $uuid] ?? null;
                if ($serverId === null || !is_array($days)) {
                    continue;
                }
                foreach ($days as $day) {
                    if (!is_array($day) || !is_string($day['date'] ?? null)) {
                        continue;
                    }
                    $rows[] = [
                        'server_id' => $serverId,
                        'day' => $day['date'],
                        'rx_bytes' => (int) ($day['rx_bytes'] ?? 0),
                        'tx_bytes' => (int) ($day['tx_bytes'] ?? 0),
                    ];
                }
            }
            $stored += BandwidthStore::record((int) $nodeId, $rows);
        }

        $alerts = $this->checkQuotas($servers, $settings);

        MinecraftColorCodeSupport::sendOutputWithNewLine('&aServerBandwidthCollector completed: ' . $reached . ' node(s), ' . $stored . ' day row(s), pruned ' . $pruned . ', quota alerts ' . $alerts);
    }

    /**
     * Notify owners once per period when a server reaches the warning share or all of its quota.
     *
     * @param array<int, array<string, mixed>> $servers
     * @param array<string, mixed> $settings
     */
    private function checkQuotas(array $servers, array $settings): int
    {
        $withQuota = [];
        foreach ($servers as $server) {
            $quotaGb = ServerBandwidth::effectiveQuotaGb($server, $settings);
            if ($quotaGb > 0) {
                $withQuota[(int) $server['id']] = ['server' => $server, 'quota_gb' => $quotaGb];
            }
        }
        if ($withQuota === []) {
            return 0;
        }

        $period = (string) $settings['period'];
        $periodKey = ServerBandwidth::periodKey($period);
        $usage = BandwidthStore::totals(array_keys($withQuota), ServerBandwidth::periodStart($period));
        $warnAt = (int) $settings['warn_percent'];
        $sent = 0;
        foreach ($withQuota as $serverId => $entry) {
            $u = $usage[$serverId] ?? null;
            if ($u === null) {
                continue;
            }
            $counted = ServerBandwidth::counted((string) $settings['count'], $u['rx_bytes'], $u['tx_bytes']);
            $limit = $entry['quota_gb'] * ServerBandwidth::GB;
            $percent = (int) floor($counted * 100 / $limit);
            $level = $percent >= 100 ? 'exceeded' : ($warnAt > 0 && $percent >= $warnAt ? 'warn' : null);
            if ($level === null) {
                continue;
            }
            // Each recipient gets each level once per period. A recipient whose delivery
            // failed, or could not be recorded, is tried again on the next run.
            $alreadySent = BandwidthStore::alertRecipients($serverId, $periodKey, $level);
            if ($alreadySent === null) {
                continue;
            }
            $delivered = InboxNotifier::serverBandwidth(
                $entry['server'],
                $percent,
                number_format($counted / ServerBandwidth::GB, 1, '.', ''),
                (string) $entry['quota_gb'],
                $period,
                (string) $settings['action'],
                $periodKey,
                $alreadySent,
            );
            foreach ($delivered as $userId) {
                BandwidthStore::recordAlert($serverId, $periodKey, $level, $userId);
            }
            if ($delivered !== []) {
                ++$sent;
            }
        }

        return $sent;
    }
}
