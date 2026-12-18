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

namespace App\Tests\Services\NodeAlerts;

use PHPUnit\Framework\TestCase;
use App\Services\NodeAlerts\NodeAlertWebhook;
use PHPUnit\Framework\Attributes\DataProvider;

class NodeAlertWebhookTest extends TestCase
{
    #[DataProvider('shapeErrorProvider')]
    public function testShapeError(string $url, ?string $expected): void
    {
        $this->assertSame($expected, NodeAlertWebhook::shapeError($url));
    }

    public static function shapeErrorProvider(): array
    {
        return [
            'empty allowed' => ['', null],
            'https ok' => ['https://hooks.example.com/node', null],
            'missing host' => ['https:///path', 'NODE_ALERT_WEBHOOK_INVALID'],
            'no scheme' => ['hooks.example.com/x', 'NODE_ALERT_WEBHOOK_INVALID'],
            'userinfo rejected' => ['https://user:pass@hooks.example.com/x', 'NODE_ALERT_WEBHOOK_INVALID'],
            'http rejected' => ['http://hooks.example.com/x', 'NODE_ALERT_WEBHOOK_NOT_HTTPS'],
            'ftp rejected' => ['ftp://hooks.example.com/x', 'NODE_ALERT_WEBHOOK_NOT_HTTPS'],
        ];
    }

    public function testSignIsHmacSha256Prefix(): void
    {
        $body = '{"event":"node_alert.open"}';
        $sig = NodeAlertWebhook::sign('secret', 1700000000, $body);

        $this->assertStringStartsWith('sha256=', $sig);
        $this->assertSame(
            'sha256=' . hash_hmac('sha256', '1700000000.' . $body, 'secret'),
            $sig
        );
    }

    public function testBuildPayloadShapesEventAndAlert(): void
    {
        $payload = NodeAlertWebhook::buildPayload(
            [
                'id' => 9,
                'type' => 'disk',
                'severity' => 'warning',
                'state' => 'open',
                'message' => 'Disk high',
                'node_id' => 3,
                'details' => ['node' => 'edge-1'],
            ],
            'FeatherPanel',
            'https://panel.example',
            '2026-01-01T00:00:00+00:00'
        );

        $this->assertSame('node_alert.open', $payload['event']);
        $this->assertSame(9, $payload['alert']['id']);
        $this->assertSame('disk', $payload['alert']['type']);
        $this->assertSame(['node' => 'edge-1'], $payload['alert']['details']);
        $this->assertSame(['name' => 'FeatherPanel', 'url' => 'https://panel.example'], $payload['panel']);
        $this->assertSame('2026-01-01T00:00:00+00:00', $payload['sent_at']);
    }

    public function testBuildPayloadDefaultsMissingDetailsAndState(): void
    {
        $payload = NodeAlertWebhook::buildPayload([], 'App', 'https://x');

        $this->assertSame('node_alert.open', $payload['event']);
        $this->assertSame([], $payload['alert']['details']);
        $this->assertSame('open', $payload['alert']['state']);
        $this->assertNotSame('', $payload['sent_at']);
    }
}
