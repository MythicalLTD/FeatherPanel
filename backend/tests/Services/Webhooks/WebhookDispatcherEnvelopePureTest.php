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
use App\Services\Webhooks\WebhookEvents;
use App\Services\Webhooks\WebhookDispatcher;

/**
 * Envelope/encode routing edges — no store / plugin writes.
 */
class WebhookDispatcherEnvelopePureTest extends TestCase
{
    public function testEnvelopeKeysAndEmptyData(): void
    {
        $env = WebhookDispatcher::envelope('user.deleted', []);
        $this->assertSame(['id', 'event', 'timestamp', 'data'], array_keys($env));
        $this->assertSame([], $env['data']);
        $this->assertTrue(WebhookEvents::isKnown($env['event']));
    }

    public function testEncodeRoundTripNestedPayload(): void
    {
        $payload = WebhookDispatcher::envelope('backup.completed', [
            'backup' => ['name' => 'daily', 'bytes' => 10],
            'server' => ['uuid' => 's', 'path' => '/var/lib'],
            'note' => 'résumé',
        ]);
        $json = WebhookDispatcher::encode($payload);
        $this->assertStringNotContainsString('\\/', $json);
        $decoded = json_decode($json, true);
        $this->assertSame($payload['event'], $decoded['event']);
        $this->assertSame($payload['data'], $decoded['data']);
        $this->assertSame($payload['id'], $decoded['id']);
    }

    public function testDispatchSkipsUnknownAndTestEventWithoutInvokingData(): void
    {
        $calls = 0;
        $data = static function () use (&$calls): array {
            ++$calls;

            return [];
        };

        $this->assertSame(0, WebhookDispatcher::dispatch('totally.unknown', $data));
        $this->assertSame(0, WebhookDispatcher::dispatch(WebhookEvents::TEST, $data));
        $this->assertSame(0, $calls);
    }

    public function testUuidFormatStableLength(): void
    {
        for ($i = 0; $i < 5; ++$i) {
            $id = WebhookDispatcher::uuid();
            $this->assertSame(36, strlen($id));
            $this->assertMatchesRegularExpression(
                '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
                $id
            );
        }
    }
}
