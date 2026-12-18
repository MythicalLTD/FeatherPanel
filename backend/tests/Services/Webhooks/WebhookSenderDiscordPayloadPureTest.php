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
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Discord embed subject/title/color routing — no App config required (fallback name).
 */
class WebhookSenderDiscordPayloadPureTest extends TestCase
{
    #[DataProvider('colorCases')]
    public function testDiscordColorByEventSuffix(string $event, int $color): void
    {
        $out = WebhookSender::discord(['event' => $event, 'data' => []]);
        $this->assertSame($color, $out['embeds'][0]['color']);
    }

    public static function colorCases(): array
    {
        return [
            'deleted' => ['server.deleted', 0xEF4444],
            'failed' => ['backup.failed', 0xEF4444],
            'suspended' => ['webspace.suspended', 0xF59E0B],
            'unsuspended' => ['server.unsuspended', 0x22C55E],
            'completed' => ['backup.completed', 0x22C55E],
            'created' => ['vds.created', 0x22C55E],
            'updated default' => ['user.updated', 0x3B82F6],
            'reinstalled default' => ['server.reinstalled', 0x3B82F6],
        ];
    }

    public function testDiscordPrefersServerThenUserThenVdsThenWebspace(): void
    {
        $out = WebhookSender::discord([
            'event' => 'server.updated',
            'data' => [
                'server' => ['name' => 'Srv', 'uuid' => 's'],
                'user' => ['username' => 'should-not-win'],
            ],
        ]);
        $this->assertStringContainsString('Srv', $out['embeds'][0]['title']);

        $vds = WebhookSender::discord([
            'event' => 'vds.created',
            'data' => ['vds' => ['hostname' => 'node-a', 'ip_address' => '203.0.113.9', 'status' => 'running']],
        ]);
        $this->assertStringContainsString('node-a', $vds['embeds'][0]['title']);
        $names = array_column($vds['embeds'][0]['fields'], 'name');
        $this->assertContains('IP', $names);
        $this->assertContains('Status', $names);

        $ws = WebhookSender::discord([
            'event' => 'webspace.created',
            'data' => ['webspace' => ['name' => 'Site', 'uuid' => 'w-1']],
        ]);
        $this->assertStringContainsString('Site', $ws['embeds'][0]['title']);
    }

    public function testDiscordIncludesOwnerActorReasonAndCapsFields(): void
    {
        $extra = [];
        for ($i = 0; $i < 20; ++$i) {
            $extra['k' . $i] = 'v' . $i;
        }
        $out = WebhookSender::discord([
            'event' => 'server.suspended',
            'timestamp' => '2026-06-01T12:00:00Z',
            'data' => [
                'server' => [
                    'name' => 'Box',
                    'uuid' => 's-1',
                    'external_id' => 'ext',
                    'status' => 'suspended',
                    'email' => 'ignored-on-server',
                    'owner' => ['username' => 'own'],
                ],
                'actor' => ['username' => 'admin'],
                'reason' => 'abuse',
                'noise' => $extra,
            ],
        ]);

        $fields = $out['embeds'][0]['fields'];
        $this->assertLessThanOrEqual(10, count($fields));
        $names = array_column($fields, 'name');
        $this->assertContains('Owner', $names);
        $this->assertContains('By', $names);
        $this->assertContains('Reason', $names);
        $this->assertSame('2026-06-01T12:00:00Z', $out['embeds'][0]['timestamp']);
        $this->assertSame('FeatherPanel', $out['username']);
        $this->assertStringContainsString('webhooks', $out['embeds'][0]['footer']['text']);
    }

    public function testDiscordMissingEventDefaultsAndEmptyData(): void
    {
        $out = WebhookSender::discord([]);
        $this->assertStringStartsWith('event', $out['embeds'][0]['title']);
        $this->assertSame([], $out['embeds'][0]['fields']);
    }
}
