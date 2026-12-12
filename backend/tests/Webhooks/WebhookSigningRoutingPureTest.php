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

use PHPUnit\Framework\TestCase;
use App\Services\Webhooks\WebhookStore;
use App\Services\Webhooks\WebhookEvents;
use App\Services\Webhooks\WebhookSender;
use App\Services\Webhooks\WebhookDispatcher;
use App\Services\Webhooks\WebhookDeliveryProcessor;

/**
 * Cross-cutting pure paths that sit beside WebhooksTest (signing → envelope → match → backoff).
 */
class WebhookSigningRoutingPureTest extends TestCase
{
    protected function tearDown(): void
    {
        WebhookSender::$allowPrivateOverride = null;
    }

    public function testSignedJsonBodyRoundTripOverDispatcherEnvelope(): void
    {
        $payload = WebhookDispatcher::envelope('server.created', [
            'server' => ['uuid' => 'srv', 'name' => 'Box'],
        ]);
        $body = WebhookSender::body($payload, WebhookSender::FORMAT_JSON);
        $ts = 1_710_000_000;
        $secret = 'whsec_cross';
        $sig = WebhookSender::sign($secret, $ts, $body);

        $this->assertTrue(WebhookSender::verify($secret, (string) $ts, $body, $sig, 60, $ts));
        $this->assertTrue(WebhookEvents::isKnown($payload['event']));
        $this->assertTrue(WebhookEvents::matches(WebhookStore::eventsOf(['events' => '["*"]']), $payload['event']));
    }

    public function testDiscordBodyStillVerifiesWithSameSecretScheme(): void
    {
        $payload = WebhookDispatcher::envelope('backup.failed', [
            'backup' => ['name' => 'nightly', 'bytes' => 1048576],
            'server' => ['name' => 'Game'],
        ]);
        $body = WebhookSender::body($payload, WebhookSender::FORMAT_DISCORD);
        $decoded = json_decode($body, true);
        $this->assertArrayHasKey('embeds', $decoded);

        $ts = 50;
        $sig = WebhookSender::sign('s', $ts, $body);
        $this->assertTrue(WebhookSender::verify('s', '50', $body, $sig, 0, 50));
    }

    public function testBackoffAlignsWithRetryBranchThresholds(): void
    {
        // attempt() retries while attempts < max; backoffFor(attempts) picks the delay.
        $this->assertSame(WebhookDeliveryProcessor::BACKOFF[0], WebhookDeliveryProcessor::backoffFor(1));
        $this->assertSame(WebhookDeliveryProcessor::BACKOFF[1], WebhookDeliveryProcessor::backoffFor(2));
        $this->assertSame(WebhookDeliveryProcessor::BACKOFF[2], WebhookDeliveryProcessor::backoffFor(3));
        $this->assertSame(WebhookDeliveryProcessor::BACKOFF[3], WebhookDeliveryProcessor::backoffFor(4));
        $this->assertSame(WebhookDeliveryProcessor::BACKOFF[4], WebhookDeliveryProcessor::backoffFor(5));
    }
}
