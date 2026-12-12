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
 * pin() with literal IP hosts — no DNS, no HTTP.
 */
class WebhookSenderPinRoutingPureTest extends TestCase
{
    protected function tearDown(): void
    {
        WebhookSender::$allowPrivateOverride = null;
    }

    public function testPinRejectsShapeBeforeResolve(): void
    {
        [$opts, $err] = WebhookSender::pin('ftp://1.1.1.1/x', false);
        $this->assertNull($opts);
        $this->assertSame('WEBHOOK_URL_INVALID', $err);

        [$opts2, $err2] = WebhookSender::pin('https://u:p@1.1.1.1/x', false);
        $this->assertNull($opts2);
        $this->assertSame('WEBHOOK_URL_INVALID', $err2);
    }

    public function testPinPublicIpLiteralNeedsNoCurlResolve(): void
    {
        [$opts, $err] = WebhookSender::pin('https://1.1.1.1/hooks', false);
        $this->assertNull($err);
        $this->assertSame([], $opts);
    }

    public function testPinPrivateIpLiteralBlockedUnlessAllowed(): void
    {
        [$opts, $err] = WebhookSender::pin('http://127.0.0.1:9/hook', false);
        $this->assertNull($opts);
        $this->assertSame('WEBHOOK_URL_PRIVATE_ADDRESS', $err);

        [$optsOk, $errOk] = WebhookSender::pin('http://127.0.0.1:9/hook', true);
        $this->assertNull($errOk);
        $this->assertSame([], $optsOk);
    }

    public function testPinLinkLocalBlockedEvenWhenPrivateAllowed(): void
    {
        [$opts, $err] = WebhookSender::pin('http://169.254.169.254/latest', true);
        $this->assertNull($opts);
        $this->assertSame('WEBHOOK_URL_PRIVATE_ADDRESS', $err);
    }

    public function testPinUsesExplicitAllowPrivateOverOverride(): void
    {
        WebhookSender::$allowPrivateOverride = false;
        [$opts, $err] = WebhookSender::pin('http://10.0.0.1/h', true);
        $this->assertNull($err);
        $this->assertSame([], $opts);

        WebhookSender::$allowPrivateOverride = true;
        [$opts2, $err2] = WebhookSender::pin('http://10.0.0.1/h', false);
        $this->assertNull($opts2);
        $this->assertSame('WEBHOOK_URL_PRIVATE_ADDRESS', $err2);
    }
}
