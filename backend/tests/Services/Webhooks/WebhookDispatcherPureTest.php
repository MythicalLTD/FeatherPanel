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
use App\Services\Webhooks\WebhookDispatcher;

/**
 * Envelope / encode / uuid / unknown-event short-circuit — no store writes.
 */
class WebhookDispatcherPureTest extends TestCase
{
    public function testEnvelopeShape(): void
    {
        $data = ['server' => ['uuid' => 'abc']];
        $env = WebhookDispatcher::envelope('server.created', $data);
        $this->assertSame('server.created', $env['event']);
        $this->assertSame($data, $env['data']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $env['timestamp']);
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i',
            $env['id']
        );
    }

    public function testEncodePreservesUnicodeAndSlashes(): void
    {
        $payload = ['path' => '/a/b', 'note' => 'café'];
        $json = WebhookDispatcher::encode($payload);
        $this->assertStringContainsString('/a/b', $json);
        $this->assertStringContainsString('café', $json);
        $this->assertSame($payload, json_decode($json, true));
    }

    public function testUuidIsVersion4Unique(): void
    {
        $a = WebhookDispatcher::uuid();
        $b = WebhookDispatcher::uuid();
        $this->assertNotSame($a, $b);
        $this->assertSame(4, (int) $a[14]);
        $this->assertContains($a[19], ['8', '9', 'a', 'b', 'A', 'B']);
    }

    public function testDispatchUnknownEventReturnsZeroWithoutCallingData(): void
    {
        $called = false;
        $queued = WebhookDispatcher::dispatch('not.a.real.event', static function () use (&$called): array {
            $called = true;

            return ['x' => 1];
        });
        $this->assertSame(0, $queued);
        $this->assertFalse($called);
    }
}
