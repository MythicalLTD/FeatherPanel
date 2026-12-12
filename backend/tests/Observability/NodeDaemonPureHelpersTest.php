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

namespace App\Tests\Observability;

use PHPUnit\Framework\TestCase;
use App\Observability\PrometheusParser;
use App\Observability\NodeDaemonObservability;

/**
 * Pure status/credential/URL helpers not covered as table-driven cases in NodeDaemonObservabilityTest.
 */
class NodeDaemonPureHelpersTest extends TestCase
{
    public function testMapStatusAliases(): void
    {
        $this->assertSame(NodeDaemonObservability::STATUS_HEALTHY, NodeDaemonObservability::mapStatus('ok', 200));
        $this->assertSame(NodeDaemonObservability::STATUS_HEALTHY, NodeDaemonObservability::mapStatus('healthy', 200));
        $this->assertSame(NodeDaemonObservability::STATUS_HEALTHY, NodeDaemonObservability::mapStatus('pass', 200));
        $this->assertSame(NodeDaemonObservability::STATUS_DEGRADED, NodeDaemonObservability::mapStatus('degraded', 200));
        $this->assertSame(NodeDaemonObservability::STATUS_DEGRADED, NodeDaemonObservability::mapStatus('warn', 200));
        $this->assertSame(NodeDaemonObservability::STATUS_UNHEALTHY, NodeDaemonObservability::mapStatus('unavailable', 503));
        $this->assertSame(NodeDaemonObservability::STATUS_UNHEALTHY, NodeDaemonObservability::mapStatus('unhealthy', 500));
        $this->assertSame(NodeDaemonObservability::STATUS_UNHEALTHY, NodeDaemonObservability::mapStatus('fail', 200));
        $this->assertSame(NodeDaemonObservability::STATUS_UNHEALTHY, NodeDaemonObservability::mapStatus('down', 200));
        $this->assertSame(NodeDaemonObservability::STATUS_UNHEALTHY, NodeDaemonObservability::mapStatus('mystery', 500));
        $this->assertSame(NodeDaemonObservability::STATUS_DEGRADED, NodeDaemonObservability::mapStatus('mystery', 200));
    }

    public function testMapCheckStatusAliases(): void
    {
        $this->assertSame('ok', NodeDaemonObservability::mapCheckStatus('OK'));
        $this->assertSame('ok', NodeDaemonObservability::mapCheckStatus('healthy'));
        $this->assertSame('ok', NodeDaemonObservability::mapCheckStatus('pass'));
        $this->assertSame('degraded', NodeDaemonObservability::mapCheckStatus('Warn'));
        $this->assertSame('degraded', NodeDaemonObservability::mapCheckStatus('degraded'));
        $this->assertSame('fail', NodeDaemonObservability::mapCheckStatus('fail'));
        $this->assertSame('fail', NodeDaemonObservability::mapCheckStatus(''));
        $this->assertSame('fail', NodeDaemonObservability::mapCheckStatus('unknown'));
    }

    public function testBaseUrlStripsTrailingSlashAndHonoursProxy(): void
    {
        $direct = NodeDaemonObservability::baseUrl([
            'scheme' => 'https',
            'fqdn' => 'node.example.com',
            'daemonListen' => 8443,
            'behind_proxy' => false,
        ]);
        $this->assertSame('https://node.example.com:8443', $direct);

        $proxied = NodeDaemonObservability::baseUrl([
            'scheme' => 'https',
            'fqdn' => 'node.example.com/',
            'daemonListen' => 8443,
            'behind_proxy' => true,
        ]);
        $this->assertSame('https://node.example.com', $proxied);
    }

    public function testNodeBearerEmptyToken(): void
    {
        $this->assertNull(NodeDaemonObservability::nodeBearer('wings', []));
        $this->assertNull(NodeDaemonObservability::nodeBearer('wings', ['daemon_token' => '   ']));
        $this->assertNull(NodeDaemonObservability::nodeBearer('web', [
            'daemon_token' => 'secret',
            'daemon_token_id' => '   ',
        ]));
    }

    public function testEmptyWingsAndQuilldSummariesStayShaped(): void
    {
        $wings = NodeDaemonObservability::summarizeWings(PrometheusParser::parse("# empty\n"));
        $this->assertSame(0, $wings['servers']['total']);
        $this->assertSame(['running' => 0, 'starting' => 0, 'stopping' => 0, 'offline' => 0], $wings['servers']['by_state']);
        $this->assertSame([], $wings['top_servers']);
        $this->assertNull($wings['sftp']['listening']);
        $this->assertNull($wings['docker_up']);

        $quilld = NodeDaemonObservability::summarizeQuilld(PrometheusParser::parse('featherquilld_webspaces 0'));
        $this->assertSame(0, $quilld['webspaces']['total']);
        $this->assertSame([], $quilld['proxies']);
        $this->assertNull($quilld['host']);
        $this->assertNull($quilld['version']);
    }

    public function testMetricsBearerPrefersScrapeTokenForWeb(): void
    {
        $node = [
            'fqdn' => 'web.example.com',
            'scheme' => 'https',
            'daemon_token_id' => 'id',
            'daemon_token' => 'secret',
        ];
        $got = NodeDaemonObservability::metricsBearer('web', $node, [
            'metrics_url' => 'https://elsewhere.example.com/metrics',
            'metrics_token' => 'scrape-me',
        ]);
        $this->assertSame(['token' => 'scrape-me', 'source' => 'metrics_token'], $got);
    }
}
