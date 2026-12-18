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
 * HMAC signing + verify freshness window — no HTTP.
 */
class WebhookSenderSigningVerifyPureTest extends TestCase
{
    public function testSignPrefixAndDeterminism(): void
    {
        $a = WebhookSender::sign('whsec_x', 42, '{"a":1}');
        $b = WebhookSender::sign('whsec_x', 42, '{"a":1}');
        $this->assertSame($a, $b);
        $this->assertStringStartsWith('sha256=', $a);
        $this->assertSame(71, strlen($a)); // sha256= + 64 hex
        $this->assertNotSame($a, WebhookSender::sign('whsec_x', 43, '{"a":1}'));
        $this->assertNotSame($a, WebhookSender::sign('whsec_y', 42, '{"a":1}'));
        $this->assertNotSame($a, WebhookSender::sign('whsec_x', 42, '{"a":2}'));
    }

    public function testVerifyAcceptsWithinToleranceInclusive(): void
    {
        $secret = 'whsec_tol';
        $ts = 1_700_000_000;
        $body = '{"ok":true}';
        $sig = WebhookSender::sign($secret, $ts, $body);

        $this->assertTrue(WebhookSender::verify($secret, (string) $ts, $body, $sig, 300, $ts));
        $this->assertTrue(WebhookSender::verify($secret, (string) $ts, $body, $sig, 300, $ts + 300));
        $this->assertTrue(WebhookSender::verify($secret, (string) $ts, $body, $sig, 300, $ts - 300));
        $this->assertFalse(WebhookSender::verify($secret, (string) $ts, $body, $sig, 300, $ts + 301));
        $this->assertFalse(WebhookSender::verify($secret, (string) $ts, $body, $sig, 300, $ts - 301));
    }

    public function testVerifyRejectsEmptyAndNonNumericTimestamp(): void
    {
        $secret = 's';
        $ts = 1_700_000_000;
        $body = '{}';
        $sig = WebhookSender::sign($secret, $ts, $body);

        $this->assertFalse(WebhookSender::verify($secret, '', $body, $sig, 300, $ts));
        $this->assertFalse(WebhookSender::verify($secret, '1.5', $body, $sig, 300, $ts));
        $this->assertFalse(WebhookSender::verify($secret, '1700000000x', $body, $sig, 300, $ts));
        $this->assertFalse(WebhookSender::verify($secret, '-1700000000', $body, $sig, 300, $ts));
    }

    public function testVerifyIsConstantTimeEqualsOnFullHeader(): void
    {
        $secret = 's';
        $ts = 99;
        $body = 'x';
        $good = WebhookSender::sign($secret, $ts, $body);
        $this->assertFalse(WebhookSender::verify($secret, (string) $ts, $body, substr($good, 7), 0, $ts));
        $this->assertFalse(WebhookSender::verify($secret, (string) $ts, $body, strtoupper($good), 0, $ts));
        $this->assertTrue(WebhookSender::verify($secret, (string) $ts, $body, $good, 0, $ts));
    }
}
