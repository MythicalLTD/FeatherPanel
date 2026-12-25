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

namespace App\Services\NodeAlerts;

use App\App;
use App\Chat\WebNode;
use App\Chat\Database;
use App\Config\ConfigInterface;
use App\Helpers\FeatherQuilldProbe;

/**
 * Website uptime: FeatherQuilld checks its own sites in the background, this reads the results,
 * keeps the current state plus daily counts, and alerts after N failed checks in a row.
 * When a node cannot be reached its sites keep their last state and only the node is alerted.
 */
class WebspaceUptimeService
{
    public const STATE_UP = 'up';
    public const STATE_DOWN = 'down';
    /** Not checked on purpose: stopped by someone, suspended or installing. */
    public const STATE_PAUSED = 'paused';
    public const STATE_UNKNOWN = 'unknown';

    public const STATES = [self::STATE_UP, self::STATE_DOWN, self::STATE_PAUSED, self::STATE_UNKNOWN];

    private const RETENTION_DAYS = 90;

    private const LOCK = 'fp_webspace_uptime';

    private const ERRORS = [
        'container_stopped' => 'the container stopped',
        'timeout' => 'no answer in time',
        'connection_refused' => 'connection refused',
        'connection_failed' => 'connection failed',
    ];

    /** @var (callable(array): array)|null test seam replacing the daemon calls */
    public static $prober;

    private NodeAlertService $alerts;

    public function __construct(?NodeAlertService $alerts = null)
    {
        $this->alerts = $alerts ?? new NodeAlertService();
    }

    /** @param array<string, mixed> $entry one site as reported by FeatherQuilld */
    public static function classify(array $entry): string
    {
        if (
            !empty($entry['suspended'])
            || ($entry['status'] ?? 'installed') !== 'installed'
            || ($entry['expected_state'] ?? 'running') !== 'running'
        ) {
            return self::STATE_PAUSED;
        }

        return match ($entry['ok'] ?? null) {
            true => self::STATE_UP,
            false => self::STATE_DOWN,
            default => self::STATE_UNKNOWN,
        };
    }

    public static function describeError(?string $error, ?int $httpCode): string
    {
        if ($httpCode !== null) {
            return 'HTTP ' . $httpCode;
        }

        return self::ERRORS[$error] ?? 'unknown error';
    }

    /** Uptime in percent, or null without any checks. Never rounds an outage up to 100. */
    public static function percent(int $up, int $down): ?float
    {
        $total = $up + $down;

        return $total === 0 ? null : floor($up / $total * 10000) / 100;
    }

    /** @return array{nodes: int, checked: int, raised: int, resolved: int} */
    public function evaluate(): array
    {
        $stats = ['nodes' => 0, 'checked' => 0, 'raised' => 0, 'resolved' => 0];
        if (App::getInstance(true)->getConfig()->getSetting(ConfigInterface::MODULE_WEB_ENABLED, 'true') === 'false') {
            return $stats;
        }
        $pdo = Database::getPdoConnection();
        $lock = $pdo->prepare('SELECT GET_LOCK(:name, 0)');
        $lock->execute(['name' => self::LOCK]);
        if ((int) $lock->fetchColumn() !== 1) {
            return $stats;
        }
        try {
            $policy = NodeAlertPolicy::get();
            $nodes = WebNode::getAllWebNodes();
            $stats['nodes'] = count($nodes);
            $probes = $nodes === [] ? [] : (self::$prober !== null ? (self::$prober)($nodes) : FeatherQuilldProbe::fetchWebspaceHealth($nodes));
            $open = $this->openFingerprints($pdo);

            foreach ($nodes as $node) {
                $probe = $probes[(int) $node['id']] ?? ['online' => false, 'supported' => true, 'entries' => [], 'error' => 'No probe result'];
                $this->checkNode($pdo, $node, $probe, $policy, $open, $stats);
                if ($probe['online'] && $probe['entries'] !== []) {
                    $this->checkSites($pdo, $node, $probe['entries'], $policy, $open, $stats);
                }
            }
            if ($policy['enabled']) {
                $this->resolveDeleted($pdo, $policy, $stats);
            }
            $pdo->exec('DELETE FROM featherpanel_webspace_uptime_daily WHERE day < (CURRENT_DATE - INTERVAL ' . self::RETENTION_DAYS . ' DAY)');
        } finally {
            $pdo->prepare('DO RELEASE_LOCK(:name)')->execute(['name' => self::LOCK]);
        }

        return $stats;
    }

    /** @param array<string, true> $open */
    private function checkNode(\PDO $pdo, array $node, array $probe, array $policy, array $open, array &$stats): void
    {
        $nodeId = (int) $node['id'];
        $online = (bool) $probe['online'];
        $error = $online ? null : mb_substr((string) ($probe['error'] ?? 'Unreachable'), 0, 500);
        $pdo->prepare(
            'INSERT INTO featherpanel_web_node_health (web_node_id, online, uptime_supported, consecutive_failures, last_checked_at, last_error)
             VALUES (:id, :online, :supported, :fail, NOW(), :err)
             ON DUPLICATE KEY UPDATE online = VALUES(online), last_checked_at = NOW(), last_error = VALUES(last_error)'
            . ($online ? ', uptime_supported = VALUES(uptime_supported), consecutive_failures = 0' : ', consecutive_failures = consecutive_failures + 1')
        )->execute(['id' => $nodeId, 'online' => (int) $online, 'supported' => (int) $probe['supported'], 'fail' => $online ? 0 : 1, 'err' => $error]);
        if (!$policy['enabled']) {
            return;
        }

        $key = NodeAlertService::TYPE_WEB_NODE_DOWN . ':' . $nodeId;
        $label = (string) $node['name'];
        if ($online || !$policy['node_down_enabled'] || (int) ($node['maintenance_mode'] ?? 0) === 1) {
            if (isset($open[$key])) {
                $stats['resolved'] += $this->alerts->resolve($key, $policy, $online ? 'Web node ' . $label . ' is reachable again' : null);
            }

            return;
        }
        $stmt = $pdo->prepare('SELECT consecutive_failures FROM featherpanel_web_node_health WHERE web_node_id = :id');
        $stmt->execute(['id' => $nodeId]);
        $failures = (int) $stmt->fetchColumn();
        if ($failures >= $policy['node_down_after_checks']) {
            $stats['raised'] += $this->alerts->raise(null, NodeAlertService::TYPE_WEB_NODE_DOWN, $key, 'critical', 'Web node ' . $label . ' is not responding', [
                'node' => $label,
                'failures' => $failures,
                'error' => mb_substr((string) $error, 0, 300),
            ], $policy, 1, $nodeId)['new'];
        }
    }

    /** @param array<string, true> $open */
    private function checkSites(\PDO $pdo, array $node, array $entries, array $policy, array $open, array &$stats): void
    {
        // Only sites the panel has on this node: a node must not report on another node's sites.
        $stmt = $pdo->prepare(
            'SELECT w.id, w.uuid, w.name, w.status, u.state, u.consecutive_failures, u.daemon_checked_at
             FROM featherpanel_webspaces w LEFT JOIN featherpanel_webspace_uptime u ON u.webspace_id = w.id
             WHERE w.web_node_id = :node'
        );
        $stmt->execute(['node' => (int) $node['id']]);
        $sites = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $sites[strtolower((string) $row['uuid'])] = $row;
        }
        $save = $pdo->prepare(
            'INSERT INTO featherpanel_webspace_uptime (webspace_id, state, consecutive_failures, http_code, response_time_ms, error, down_since, daemon_checked_at, last_checked_at)
             VALUES (:id, :state, :fail, :code, :ms, :err, IF(:down1 = 1, NOW(), NULL), :checked, NOW())
             ON DUPLICATE KEY UPDATE state = VALUES(state), consecutive_failures = VALUES(consecutive_failures), http_code = VALUES(http_code),
                response_time_ms = VALUES(response_time_ms), error = VALUES(error),
                down_since = IF(:down2 = 1, COALESCE(down_since, NOW()), NULL),
                daemon_checked_at = VALUES(daemon_checked_at), last_checked_at = NOW()'
        );
        $count = $pdo->prepare(
            'INSERT INTO featherpanel_webspace_uptime_daily (webspace_id, day, up_checks, down_checks) VALUES (:id, CURRENT_DATE, :up, :down)
             ON DUPLICATE KEY UPDATE up_checks = up_checks + VALUES(up_checks), down_checks = down_checks + VALUES(down_checks)'
        );

        foreach ($entries as $entry) {
            $site = is_array($entry) ? ($sites[strtolower((string) ($entry['uuid'] ?? ''))] ?? null) : null;
            $checkedAt = is_array($entry) ? mb_substr((string) ($entry['checked_at'] ?? ''), 0, 40) : '';
            // The same result read twice must not count as two checks.
            if ($site === null || $checkedAt === '' || $checkedAt === $site['daemon_checked_at']) {
                continue;
            }
            $state = $site['status'] === 'suspended' ? self::STATE_PAUSED : self::classify($entry);
            $down = $state === self::STATE_DOWN;
            $failures = $down ? (int) $site['consecutive_failures'] + 1 : 0;
            $code = isset($entry['http_code']) ? max(0, min(999, (int) $entry['http_code'])) : null;
            $error = $down ? mb_substr((string) ($entry['error'] ?? ''), 0, 64) : null;
            $save->execute([
                'id' => (int) $site['id'],
                'state' => $state,
                'fail' => $failures,
                'code' => $code,
                'ms' => isset($entry['response_time_ms']) ? max(0, (int) $entry['response_time_ms']) : null,
                'err' => $error,
                'down1' => (int) $down,
                'down2' => (int) $down,
                'checked' => $checkedAt,
            ]);
            if ($down || $state === self::STATE_UP) {
                $count->execute(['id' => (int) $site['id'], 'up' => (int) !$down, 'down' => (int) $down]);
                ++$stats['checked'];
            }
            if ($policy['enabled']) {
                $this->alertSite($node, $site, $state, $failures, $code, $error, $policy, $open, $stats);
            }
        }
    }

    /** @param array<string, true> $open */
    private function alertSite(array $node, array $site, string $state, int $failures, ?int $code, ?string $error, array $policy, array $open, array &$stats): void
    {
        $key = NodeAlertService::TYPE_WEBSPACE_DOWN . ':' . $site['id'];
        $label = (string) $site['name'];
        $maintenance = (int) ($node['maintenance_mode'] ?? 0) === 1;
        if ($state !== self::STATE_DOWN || !$policy['webspace_down_enabled'] || $maintenance) {
            if (isset($open[$key])) {
                $notice = match ($state) {
                    self::STATE_UP => 'Website ' . $label . ' is back up',
                    self::STATE_DOWN => null,
                    default => 'Website ' . $label . ' is no longer being checked',
                };
                $stats['resolved'] += $this->alerts->resolve($key, $policy, $notice);
            }

            return;
        }
        if ($failures >= $policy['webspace_down_after_checks']) {
            $reason = self::describeError($error, $code);
            $stats['raised'] += $this->alerts->raise(null, NodeAlertService::TYPE_WEBSPACE_DOWN, $key, 'critical', 'Website ' . $label . ' is down (' . $reason . ')', [
                'node' => (string) $node['name'],
                'webspace' => $label,
                'webspace_uuid' => (string) $site['uuid'],
                'failures' => $failures,
                'error' => $reason,
            ], $policy, 1, (int) $node['id'])['new'];
        }
    }

    /** @return array<string, true> */
    private function openFingerprints(\PDO $pdo): array
    {
        $rows = $pdo->query("SELECT fingerprint FROM featherpanel_node_alerts WHERE status = 'open' AND web_node_id IS NOT NULL")->fetchAll(\PDO::FETCH_COLUMN);

        return array_fill_keys($rows, true);
    }

    /** Alerts about a site or web node that was deleted in the meantime would stay open forever. */
    private function resolveDeleted(\PDO $pdo, array $policy, array &$stats): void
    {
        $rows = $pdo->query(
            "SELECT DISTINCT a.fingerprint FROM featherpanel_node_alerts a
             LEFT JOIN featherpanel_web_nodes n ON n.id = a.web_node_id
             LEFT JOIN featherpanel_webspaces w ON a.type = 'webspace_down' AND a.fingerprint = CONCAT('webspace_down:', w.id)
             WHERE a.status = 'open' AND a.web_node_id IS NOT NULL
               AND (n.id IS NULL OR (a.type = 'webspace_down' AND (w.id IS NULL OR w.web_node_id <> a.web_node_id)))"
        )->fetchAll(\PDO::FETCH_COLUMN);
        foreach ($rows as $fingerprint) {
            $stats['resolved'] += $this->alerts->resolve((string) $fingerprint, $policy, null);
        }
    }
}
