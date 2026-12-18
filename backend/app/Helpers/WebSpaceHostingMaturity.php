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

namespace App\Helpers;

use App\Chat\DnsHost;
use App\Chat\WebNode;
use App\Chat\MailHost;
use App\Chat\WebPlate;
use App\Chat\WebSpace;
use App\Chat\DatabaseInstance;

/**
 * Platform-level view of what FeatherPanel WebSpaces can do today vs what still needs setup.
 */
class WebSpaceHostingMaturity
{
    /**
     * @return array{
     *   score: int,
     *   tier: string,
     *   summary: array{ready: int, setup: int, builtin: int, roadmap: int},
     *   builtin: list<array{id: string, status: string}>,
     *   setup: list<array{id: string, status: string, detail: ?string, action?: array{label: string, href: string}}>,
     *   roadmap: list<array{id: string}>,
     *   sample_node_id: ?int
     * }
     */
    public static function assess(?int $preferredWebNodeId = null, ?array $allowedWebNodeIds = null): array
    {
        $visibleNodeIds = $allowedWebNodeIds === null ? null : array_values(array_unique(array_filter(array_map('intval', $allowedWebNodeIds), static fn (int $id): bool => $id > 0)));
        $webNodeCount = $visibleNodeIds === null
            ? WebNode::count([])
            : array_sum(array_map(static fn (int $nodeId): int => WebNode::count(['id' => $nodeId]), $visibleNodeIds));
        $webPlateCount = WebPlate::countAll();
        $webSpaceCount = $visibleNodeIds === null
            ? WebSpace::countAll()
            : array_sum(array_map(static fn (int $nodeId): int => WebSpace::countAll(null, $nodeId), $visibleNodeIds));
        if ($visibleNodeIds === null) {
            $databaseHostCount = DatabaseInstance::count();
        } else {
            $databaseHosts = [];
            foreach ($visibleNodeIds as $nodeId) {
                foreach (DatabaseInstance::getDatabasesForWebNode($nodeId) as $host) {
                    $databaseHosts[(int) ($host['id'] ?? 0)] = $host;
                }
            }
            $databaseHostCount = count($databaseHosts);
        }
        if ($visibleNodeIds === null) {
            $mailHostCount = count(MailHost::listAll());
            $dnsHostCount = count(DnsHost::listAll());
        } else {
            $mailHosts = [];
            foreach ($visibleNodeIds as $nodeId) {
                foreach (MailHost::listForWebNode($nodeId) as $host) {
                    $mailHosts[(int) ($host['id'] ?? 0)] = $host;
                }
            }
            $mailHostCount = count($mailHosts);
            $allowedLookup = array_fill_keys($visibleNodeIds, true);
            $dnsHostCount = count(array_filter(
                DnsHost::listAll(),
                static fn (array $host): bool => isset($allowedLookup[(int) ($host['web_node_id'] ?? 0)])
            ));
        }

        $sampleNode = self::resolveSampleNode($preferredWebNodeId, $visibleNodeIds);
        $sampleNodeId = $sampleNode ? (int) ($sampleNode['id'] ?? 0) : null;
        $daemonHealthy = false;
        $proxyReady = false;
        $dockerReady = false;
        $mailServerReady = false;
        $proxyProvider = null;

        if ($sampleNode) {
            $health = FeatherQuilldProbe::probeHealth($sampleNode);
            $daemonHealthy = $health['status'] === 'healthy';
            if ($daemonHealthy) {
                $diag = FeatherQuilldClient::getDiagnostics($sampleNode);
                if ($diag['ok'] && is_array($diag['body'])) {
                    $proxyReady = self::daemonCheckOk($diag['body'], 'proxy.binary');
                    $dockerReady = self::daemonCheckOk($diag['body'], 'docker.cli');
                    $mailServerReady = self::daemonCheckOk($diag['body'], 'mail.stack');
                    $proxyProvider = self::extractProxyProvider($diag['body']);
                }
            }
        }

        if ($sampleNodeId !== null && $sampleNodeId > 0) {
            foreach (MailHost::listForWebNode($sampleNodeId) as $host) {
                if (strtolower(trim((string) ($host['provision_mode'] ?? ''))) === 'node') {
                    $mailServerReady = true;
                    break;
                }
            }
        }

        $nodeAcme = $sampleNode ? trim((string) ($sampleNode['acmeEmail'] ?? '')) : '';
        $ftpEnabled = $sampleNode
            && filter_var($sampleNode['ftpEnabled'] ?? false, FILTER_VALIDATE_BOOLEAN);

        $webmailStatus = self::assessWebmailStatus($visibleNodeIds);
        $builtin = [
            self::item('files_sftp', 'ready'),
            self::item('classic_ftp', $ftpEnabled ? 'ready' : 'needs_setup'),
            self::item('backups', 'ready'),
            self::item('schedules', 'ready'),
            self::item('console', 'ready'),
            self::item('subusers', 'ready'),
            self::item('activity', 'ready'),
            self::item('ssl_acme', $proxyReady ? 'ready' : 'needs_proxy'),
            self::item('dns_check', 'ready'),
            self::item('transfer', 'ready'),
            self::item('suspend', 'ready'),
            self::item('php_selector', 'ready'),
            self::item('addon_domains', 'ready'),
            self::item('custom_ssl_upload', 'ready'),
            self::item('dns_hosting', 'ready'),
            self::item('builtin_mail', $mailServerReady ? 'ready' : 'needs_mailserver'),
            self::item('webmail', $webmailStatus),
            self::item('cpu_memory_limits', 'ready'),
            self::item('wordpress_manager', 'ready'),
            self::item('analytics', 'ready'),
            self::item('waf_basic', 'ready'),
        ];

        $setup = [
            self::setupItem(
                'web_nodes',
                $webNodeCount > 0,
                $webNodeCount > 0 ? (string) $webNodeCount . ' node(s)' : 'Add a FeatherQuilld web node',
                $webNodeCount > 0 ? null : ['label' => 'Create web node', 'href' => '/admin/web-nodes/create'],
            ),
            self::setupItem(
                'webplates',
                $webPlateCount > 0,
                $webPlateCount > 0 ? (string) $webPlateCount . ' template(s)' : 'Add WebPlate runtimes (PHP, static, Node…)',
                $webPlateCount > 0 ? null : ['label' => 'Create WebPlate', 'href' => '/admin/webplates/create'],
            ),
            self::setupItem(
                'daemon',
                $daemonHealthy,
                $daemonHealthy
                    ? 'FeatherQuilld reachable' . ($sampleNodeId ? ' (node #' . $sampleNodeId . ')' : '')
                    : 'Daemon not reachable - check token, firewall, Behind Proxy',
                $sampleNodeId ? ['label' => 'Open web node', 'href' => WebNodeAdminUrl::edit($sampleNodeId, 'diagnostics')] : null,
            ),
            self::setupItem(
                'reverse_proxy',
                $proxyReady,
                $proxyReady
                    ? ($proxyProvider ? ucfirst($proxyProvider) . ' detected' : 'Reverse proxy CLI on PATH')
                    : 'Install Caddy, nginx, or Traefik on the web node (match config.yml provider)',
                $sampleNodeId ? ['label' => 'Package manager', 'href' => WebNodeAdminUrl::edit($sampleNodeId, 'packages')] : null,
            ),
            self::setupItem(
                'docker',
                $dockerReady,
                $dockerReady ? 'Docker available for container WebPlates' : 'Install Docker for PHP/app containers',
                $sampleNodeId ? ['label' => 'Package manager', 'href' => WebNodeAdminUrl::edit($sampleNodeId, 'packages')] : null,
            ),
            self::setupItem(
                'acme_email',
                true,
                $nodeAcme !== ''
                    ? 'Site owner emails used for ACME; node fallback configured'
                    : 'Site owner account emails used for ACME (optional node fallback not set)',
                $sampleNodeId ? ['label' => 'Network settings', 'href' => WebNodeAdminUrl::edit($sampleNodeId, 'network')] : null,
            ),
            self::setupItem(
                'database_hosts',
                $databaseHostCount > 0,
                $databaseHostCount > 0
                    ? (string) $databaseHostCount . ' external DB host(s)'
                    : 'Link MySQL/MariaDB/PostgreSQL hosts for customer databases',
                $databaseHostCount > 0 ? null : ['label' => 'Add database host', 'href' => '/admin/databases'],
            ),
            self::setupItem(
                'mail_hosts',
                $mailHostCount > 0,
                $mailHostCount > 0
                    ? (string) $mailHostCount . ' mail host(s) - install Mailserver on web nodes to add more'
                    : 'Install the Mailserver package on a web node (creates a mail host automatically)',
                $mailHostCount > 0
                    ? ['label' => 'View mail', 'href' => '/admin/mail-hosts']
                    : ($sampleNodeId
                        ? ['label' => 'Install Mailserver', 'href' => WebNodeAdminUrl::edit($sampleNodeId, 'packages')]
                        : ['label' => 'Web nodes', 'href' => '/admin/web-nodes']),
            ),
            self::setupItem(
                'dns_hosts',
                $dnsHostCount > 0,
                $dnsHostCount > 0
                    ? (string) $dnsHostCount . ' DNS host(s)'
                    : 'Add a DNS host linked to a web node with PowerDNS installed',
                $dnsHostCount > 0 ? null : ['label' => 'Add DNS host', 'href' => '/admin/dns-hosts'],
            ),
            self::setupItem(
                'first_webspace',
                $webSpaceCount > 0,
                $webSpaceCount > 0 ? (string) $webSpaceCount . ' WebSpace(s) provisioned' : 'Create your first hosted site',
                $webSpaceCount > 0 ? null : ['label' => 'Create WebSpace', 'href' => '/admin/webspaces/create'],
            ),
        ];

        $roadmap = array_values(array_map(
            static fn (array $row): array => ['id' => $row['id'], 'status' => $row['status'] ?? 'planned'],
            array_filter(
                WebSpaceRoadmapFeatures::assess($visibleNodeIds, $webmailStatus),
                static fn (array $row): bool => ($row['status'] ?? 'planned') !== 'ready',
            ),
        ));

        $setupReady = count(array_filter($setup, static fn (array $row): bool => ($row['status'] ?? '') === 'ready'));
        $setupTotal = count($setup);
        $score = $setupTotal > 0 ? (int) round(($setupReady / $setupTotal) * 100) : 0;

        $tier = match (true) {
            $score >= 85 && $webSpaceCount > 0 => 'production',
            $score >= 55 => 'staging',
            default => 'bootstrap',
        };

        return [
            'score' => $score,
            'tier' => $tier,
            'summary' => [
                'ready' => $setupReady,
                'setup' => $setupTotal - $setupReady,
                'builtin' => count($builtin),
                'roadmap' => count($roadmap),
            ],
            'builtin' => $builtin,
            'setup' => $setup,
            'roadmap' => $roadmap,
            'sample_node_id' => $sampleNodeId,
        ];
    }

    /**
     * Ordered wizard steps for admin first-node onboarding UI.
     *
     * @return array{
     *   tier: string,
     *   score: int,
     *   doc_path: string,
     *   sample_node_id: ?int,
     *   steps: list<array{
     *     step: int,
     *     id: string,
     *     status: string,
     *     detail: ?string,
     *     action_href: ?string,
     *     action_label: ?string,
     *     doc_anchor: ?string
     *   }>
     * }
     */
    public static function wizardSteps(?int $preferredWebNodeId = null, ?array $allowedWebNodeIds = null): array
    {
        $assess = self::assess($preferredWebNodeId, $allowedWebNodeIds);
        $docAnchors = [
            'web_nodes' => '1-create-a-web-node',
            'webplates' => '2-add-webplate-templates',
            'daemon' => '1-create-a-web-node',
            'reverse_proxy' => '3-install-reverse-proxy-required-for-ssl-and-php-sites',
            'docker' => '4-install-docker-for-php-and-app-containers',
            'acme_email' => '5-acme-email-for-ssl',
            'database_hosts' => '6-link-database-hosts',
            'mail_hosts' => '7-mail-optional-but-recommended',
            'dns_hosts' => '8-dns-hosting-optional',
            'first_webspace' => '9-create-your-first-webspace',
        ];

        $steps = [];
        $stepNum = 0;
        foreach ($assess['setup'] as $item) {
            ++$stepNum;
            $action = is_array($item['action'] ?? null) ? $item['action'] : null;
            $steps[] = [
                'step' => $stepNum,
                'id' => (string) ($item['id'] ?? ''),
                'status' => (string) ($item['status'] ?? 'missing'),
                'detail' => isset($item['detail']) ? (string) $item['detail'] : null,
                'action_href' => $action ? (string) ($action['href'] ?? '') : null,
                'action_label' => $action ? (string) ($action['label'] ?? '') : null,
                'doc_anchor' => $docAnchors[(string) ($item['id'] ?? '')] ?? null,
            ];
        }

        return [
            'tier' => (string) ($assess['tier'] ?? 'bootstrap'),
            'score' => (int) ($assess['score'] ?? 0),
            'doc_path' => 'featherpanel/docs/web-hosting-first-node.md',
            'sample_node_id' => $assess['sample_node_id'] ?? null,
            'steps' => $steps,
        ];
    }

    /**
     * @return array{id: string, status: string}
     */
    /**
     * ready: panel Roundcube installed, or any mail host has webmail_url + SSO secret.
     * partial: node webmail_url set but SSO secret missing.
     * needs_setup: neither path available.
     */
    public static function assessWebmailStatus(?array $allowedWebNodeIds = null): string
    {
        if (Roundcube::isInstalled()) {
            return 'ready';
        }

        $hasUrlWithoutSecret = false;
        $hosts = $allowedWebNodeIds === null
            ? MailHost::listAll()
            : array_reduce(
                $allowedWebNodeIds,
                static function (array $all, int $nodeId): array {
                    foreach (MailHost::listForWebNode($nodeId) as $host) {
                        $all[(int) ($host['id'] ?? 0)] = $host;
                    }

                    return $all;
                },
                []
            );
        foreach ($hosts as $host) {
            $url = trim((string) ($host['webmail_url'] ?? ''));
            if ($url === '') {
                continue;
            }
            $secret = trim((string) ($host['webmail_sso_secret'] ?? ''));
            if ($secret !== '') {
                return 'ready';
            }
            $hasUrlWithoutSecret = true;
        }

        return $hasUrlWithoutSecret ? 'partial' : 'needs_setup';
    }

    /**
     * @return ?array<string, mixed>
     */
    private static function resolveSampleNode(?int $preferredWebNodeId, ?array $allowedWebNodeIds = null): ?array
    {
        $allowedLookup = $allowedWebNodeIds === null ? null : array_fill_keys($allowedWebNodeIds, true);
        if ($preferredWebNodeId !== null && $preferredWebNodeId > 0) {
            if ($allowedLookup !== null && !isset($allowedLookup[$preferredWebNodeId])) {
                return null;
            }
            $node = WebNode::getWebNodeById($preferredWebNodeId);

            return $node ?: null;
        }

        $nodes = WebNode::getAllWebNodes();
        if ($allowedLookup !== null) {
            $nodes = array_values(array_filter($nodes, static fn (array $node): bool => isset($allowedLookup[(int) ($node['id'] ?? 0)])));
        }
        if ($nodes === []) {
            return null;
        }

        foreach ($nodes as $node) {
            $probe = FeatherQuilldProbe::probeHealth($node);
            if ($probe['status'] === 'healthy') {
                return $node;
            }
        }

        return $nodes[0];
    }

    /**
     * @param array<string, mixed> $diagnostics
     */
    private static function daemonCheckOk(array $diagnostics, string $checkId): bool
    {
        $rows = $diagnostics['checks'] ?? $diagnostics['Checks'] ?? [];
        if (!is_array($rows)) {
            return false;
        }

        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = (string) ($row['id'] ?? $row['Id'] ?? '');
            if ($id !== $checkId) {
                continue;
            }

            return strtolower((string) ($row['status'] ?? $row['Status'] ?? '')) === 'ok';
        }

        return false;
    }

    /**
     * @param array<string, mixed> $diagnostics
     */
    private static function extractProxyProvider(array $diagnostics): ?string
    {
        $rows = $diagnostics['checks'] ?? $diagnostics['Checks'] ?? [];
        if (!is_array($rows)) {
            return null;
        }

        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = (string) ($row['id'] ?? $row['Id'] ?? '');
            if ($id !== 'proxy') {
                continue;
            }
            $detail = (string) ($row['detail'] ?? $row['Detail'] ?? '');
            if (preg_match('/provider=(\w+)/', $detail, $m)) {
                return $m[1];
            }
            $message = (string) ($row['message'] ?? $row['Message'] ?? '');
            if (preg_match('/\((\w+)\)/', $message, $m)) {
                return $m[1];
            }
        }

        return null;
    }

    private static function item(string $id, string $status): array
    {
        return ['id' => $id, 'status' => $status];
    }

    /**
     * @return array{id: string, status: string, detail: ?string, action?: array{label: string, href: string}}
     */
    private static function setupItem(
        string $id,
        bool $ready,
        ?string $detail = null,
        ?array $action = null,
    ): array {
        $row = [
            'id' => $id,
            'status' => $ready ? 'ready' : 'missing',
            'detail' => $detail,
        ];
        if ($action !== null) {
            $row['action'] = $action;
        }

        return $row;
    }
}
