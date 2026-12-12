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

namespace App\Tests\Services\Notifications;

use PHPUnit\Framework\TestCase;
use App\Chat\UserNotification;
use App\Services\Notifications\ExternalNotifier;
use PHPUnit\Framework\Attributes\DataProvider;

class ExternalNotifierTest extends TestCase
{
    public function testNormalizeFillsDefaultsAndEventKeys(): void
    {
        $prefs = ExternalNotifier::normalize([]);

        $this->assertTrue($prefs['email_enabled']);
        $this->assertTrue($prefs['discord_enabled']);
        $this->assertFalse($prefs['push_enabled']);
        $this->assertSame('', $prefs['discord_webhook_url']);
        $this->assertSame(array_keys(ExternalNotifier::EVENTS), array_keys($prefs['events']));
        foreach ($prefs['events'] as $enabled) {
            $this->assertTrue($enabled);
        }
    }

    public function testNormalizeRespectsOptOutsAndWebhookTrim(): void
    {
        $prefs = ExternalNotifier::normalize([
            'email_enabled' => false,
            'discord_enabled' => false,
            'push_enabled' => true,
            'discord_webhook_url' => "  https://discord.com/api/webhooks/1/abc  ",
            'events' => [
                'server_crashed' => false,
                'backup_completed' => true,
            ],
        ]);

        $this->assertFalse($prefs['email_enabled']);
        $this->assertFalse($prefs['discord_enabled']);
        $this->assertTrue($prefs['push_enabled']);
        $this->assertSame('https://discord.com/api/webhooks/1/abc', $prefs['discord_webhook_url']);
        $this->assertFalse($prefs['events']['server_crashed']);
        $this->assertTrue($prefs['events']['backup_completed']);
        $this->assertTrue($prefs['events']['file_transfer']);
    }

    #[DataProvider('webhookProvider')]
    public function testIsValidWebhook(string $url, bool $expected): void
    {
        $this->assertSame($expected, ExternalNotifier::isValidWebhook($url));
    }

    public static function webhookProvider(): array
    {
        return [
            'empty allowed' => ['', true],
            'discord.com' => ['https://discord.com/api/webhooks/123/token-abc', true],
            'discordapp.com' => ['https://discordapp.com/api/webhooks/9/xy_z-1', true],
            'ptb' => ['https://ptb.discord.com/api/webhooks/1/tok', true],
            'canary' => ['https://canary.discord.com/api/webhooks/1/tok', true],
            'http rejected' => ['http://discord.com/api/webhooks/1/tok', false],
            'other host' => ['https://evil.example/api/webhooks/1/tok', false],
            'missing token' => ['https://discord.com/api/webhooks/1', false],
        ];
    }

    public function testDescribeBuildsServerAndMetricLines(): void
    {
        $lines = ExternalNotifier::describe(UserNotification::KIND_RESOURCE_LIMIT, [
            'server_name' => 'Lobby',
            'metric' => 'cpu',
            'percent' => 92,
        ]);

        $this->assertContains('Server: Lobby', $lines);
        $this->assertContains('CPU: 92% of the limit', $lines);
    }

    public function testDescribeBandwidthAndStorageLines(): void
    {
        $bw = ExternalNotifier::describe(UserNotification::KIND_SERVER_BANDWIDTH, [
            'percent' => 100,
            'used_gb' => 50,
            'limit_gb' => 50,
            'period' => 'day',
            'action' => 'stop',
        ]);
        $this->assertContains('Traffic this day: 50 GB of 50 GB (100%)', $bw);
        $this->assertContains('The quota policy for this server is to stop it until the next period starts.', $bw);

        $storage = ExternalNotifier::describe(UserNotification::KIND_STORAGE_DISCONNECTED, [
            'storage_name' => 'S3-main',
            'count' => 3,
        ]);
        $this->assertContains('Storage: S3-main', $storage);
        $this->assertStringContainsString('3 backups', $storage[1]);
    }

    public function testDescribeWebspaceAndVdsLines(): void
    {
        $limit = ExternalNotifier::describe(UserNotification::KIND_WEBSPACE_LIMIT, [
            'webspace_name' => 'blog',
            'resource' => 'disk',
            'percent' => 88,
        ]);
        $this->assertContains('Web hosting: blog', $limit);
        $this->assertContains('Disk: 88% of the limit', $limit);

        $malware = ExternalNotifier::describe(UserNotification::KIND_WEBSPACE_MALWARE, ['count' => 4]);
        $this->assertContains('Infected files: 4', $malware);

        $vds = ExternalNotifier::describe(UserNotification::KIND_VDS_HIGH_CPU, [
            'vds_name' => 'vm-1',
            'percent' => 97,
            'minutes' => 10,
        ]);
        $this->assertContains('VDS: vm-1', $vds);
        $this->assertContains('CPU: 97% for at least 10 minutes', $vds);
    }

    public function testEventForMapsKnownKindsViaReflection(): void
    {
        $method = new \ReflectionMethod(ExternalNotifier::class, 'eventFor');

        $this->assertSame('server_crashed', $method->invoke(null, UserNotification::KIND_SERVER_CRASHED));
        $this->assertSame('file_transfer', $method->invoke(null, UserNotification::KIND_FILE_TRANSFER_FAILED));
        $this->assertNull($method->invoke(null, 'unknown_kind'));
    }
}
