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

namespace App\Tests\Services\Webhooks;

use PHPUnit\Framework\TestCase;
use App\Services\Webhooks\WebhookSender;

/**
 * send() early guards (pin failure) — never opens a socket.
 */
class WebhookSenderSendGuardPureTest extends TestCase
{
    protected function tearDown(): void
    {
        WebhookSender::$allowPrivateOverride = null;
    }

    public function testSendFailsFastOnInvalidUrl(): void
    {
        $result = WebhookSender::send(
            ['url' => 'not-a-url', 'format' => 'json', 'secret_plain' => 'sekrit'],
            ['event' => 'server.created', 'data' => []],
            'delivery-1'
        );

        $this->assertFalse($result['ok']);
        $this->assertNull($result['status_code']);
        $this->assertNull($result['response']);
        $this->assertStringContainsString('http(s)', (string) $result['error']);
        $this->assertGreaterThanOrEqual(0, $result['duration_ms']);
    }

    public function testSendFailsFastOnPrivateTarget(): void
    {
        WebhookSender::$allowPrivateOverride = false;
        $result = WebhookSender::send(
            ['url' => 'http://127.0.0.1/hook', 'format' => WebhookSender::FORMAT_DISCORD, 'secret_plain' => ''],
            ['event' => 'user.created', 'data' => []],
            'delivery-2'
        );

        $this->assertFalse($result['ok']);
        $this->assertNull($result['status_code']);
        $this->assertStringContainsString('private', (string) $result['error']);
    }

    public function testBodyUnknownFormatFallsThroughAsJson(): void
    {
        $payload = ['event' => 'server.updated', 'data' => ['x' => 1]];
        $encoded = WebhookSender::body($payload, 'not-a-format');
        $this->assertSame($payload, json_decode($encoded, true));
    }
}
