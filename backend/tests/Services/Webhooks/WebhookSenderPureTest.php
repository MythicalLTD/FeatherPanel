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
 * Signing, URL shape, address policy, Discord/JSON body — no HTTP.
 */
class WebhookSenderPureTest extends TestCase
{
    protected function tearDown(): void
    {
        WebhookSender::$allowPrivateOverride = null;
    }

    public function testFormatsAndSnippetConstant(): void
    {
        $this->assertSame(['json', 'discord'], WebhookSender::FORMATS);
        $this->assertSame(1024, WebhookSender::SNIPPET_BYTES);
    }

    public function testSignIsHmacOverTimestampDotBody(): void
    {
        $sig = WebhookSender::sign('sekrit', 100, 'body');
        $this->assertSame('sha256=' . hash_hmac('sha256', '100.body', 'sekrit'), $sig);
    }

    public function testVerifyRejectsNonDigitTimestampAndWrongSig(): void
    {
        $secret = 's';
        $ts = 1_700_000_000;
        $body = '{}';
        $sig = WebhookSender::sign($secret, $ts, $body);
        $this->assertFalse(WebhookSender::verify($secret, 'not-a-ts', $body, $sig, 300, $ts));
        $this->assertFalse(WebhookSender::verify($secret, (string) $ts, $body, 'sha256=dead', 300, $ts));
        $this->assertTrue(WebhookSender::verify($secret, (string) $ts, $body, $sig, 0, $ts));
    }

    #[DataProvider('shapeErrorCases')]
    public function testShapeError(string $url, ?string $expected): void
    {
        $this->assertSame($expected, WebhookSender::shapeError($url));
    }

    public static function shapeErrorCases(): array
    {
        return [
            'ok https' => ['https://hooks.example/x', null],
            'ok http' => ['http://hooks.example/x', null],
            'empty' => ['', 'WEBHOOK_URL_INVALID'],
            'too long' => [str_repeat('a', 2049), 'WEBHOOK_URL_INVALID'],
            'no host' => ['https://', 'WEBHOOK_URL_INVALID'],
            'ftp' => ['ftp://hooks.example/x', 'WEBHOOK_URL_INVALID'],
            'userinfo' => ['https://u:p@hooks.example/x', 'WEBHOOK_URL_INVALID'],
            'missing scheme' => ['//hooks.example/x', 'WEBHOOK_URL_INVALID'],
        ];
    }

    #[DataProvider('addressCases')]
    public function testAddressAllowed(string $ip, bool $allowPrivate, bool $expected): void
    {
        $this->assertSame($expected, WebhookSender::addressAllowed($ip, $allowPrivate));
    }

    public static function addressCases(): array
    {
        return [
            'public' => ['1.1.1.1', false, true],
            'loopback blocked' => ['127.0.0.1', false, false],
            'loopback allowed' => ['127.0.0.1', true, true],
            'link-local always blocked' => ['169.254.169.254', true, false],
            'unspecified v4' => ['0.0.0.0', true, false],
            'unspecified v6' => ['::', true, false],
            'fe80 blocked' => ['fe80::1', true, false],
            'bracketed public' => ['[8.8.8.8]', false, true],
            'garbage' => ['not-an-ip', true, false],
            'aws metadata v6' => ['fd00:ec2::254', true, false],
        ];
    }

    public function testErrorMessageKnownCodes(): void
    {
        $this->assertStringContainsString('does not resolve', WebhookSender::errorMessage('WEBHOOK_URL_UNRESOLVABLE'));
        $this->assertStringContainsString('private', WebhookSender::errorMessage('WEBHOOK_URL_PRIVATE_ADDRESS'));
        $this->assertStringContainsString('http(s)', WebhookSender::errorMessage('WEBHOOK_URL_INVALID'));
        $this->assertStringContainsString('http(s)', WebhookSender::errorMessage(null));
    }

    public function testAllowPrivateOverrideBypassesEnvAndConfig(): void
    {
        WebhookSender::$allowPrivateOverride = true;
        $this->assertTrue(WebhookSender::allowPrivate());
        WebhookSender::$allowPrivateOverride = false;
        $this->assertFalse(WebhookSender::allowPrivate());
    }

    public function testBodyJsonPassthroughAndDiscordEmbedColors(): void
    {
        $created = [
            'event' => 'server.created',
            'timestamp' => '2026-01-01T00:00:00Z',
            'data' => [
                'server' => ['uuid' => 's1', 'name' => 'Box', 'status' => 'installing'],
                'actor' => ['username' => 'admin'],
            ],
        ];
        $json = json_decode(WebhookSender::body($created, WebhookSender::FORMAT_JSON), true);
        $this->assertSame('server.created', $json['event']);

        $discord = json_decode(WebhookSender::body($created, WebhookSender::FORMAT_DISCORD), true);
        $this->assertSame(0x22C55E, $discord['embeds'][0]['color']);
        $this->assertStringContainsString('server.created', $discord['embeds'][0]['title']);
        $this->assertSame([], $discord['allowed_mentions']['parse']);

        $failed = WebhookSender::discord(['event' => 'backup.failed', 'data' => ['backup' => ['name' => 'nightly', 'bytes' => 2_097_152]]]);
        $this->assertSame(0xEF4444, $failed['embeds'][0]['color']);
        $this->assertStringContainsString('nightly', $failed['embeds'][0]['title']);
        $this->assertContains(['name' => 'Size', 'value' => '2 MiB', 'inline' => true], $failed['embeds'][0]['fields']);

        $suspended = WebhookSender::discord(['event' => 'vds.suspended', 'data' => []]);
        $this->assertSame(0xF59E0B, $suspended['embeds'][0]['color']);

        $other = WebhookSender::discord(['event' => 'server.updated', 'data' => []]);
        $this->assertSame(0x3B82F6, $other['embeds'][0]['color']);
    }

    public function testDiscordUsesUserHostnameAndSkipsArrayFields(): void
    {
        $out = WebhookSender::discord([
            'event' => 'user.created',
            'data' => [
                'user' => [
                    'username' => 'alice',
                    'email' => 'a@x.test',
                    'uuid' => 'u-1',
                    'nested' => ['ignored' => true],
                ],
                'reason' => '',
            ],
        ]);
        $names = array_column($out['embeds'][0]['fields'], 'name');
        $this->assertContains('UUID', $names);
        $this->assertContains('Email', $names);
        $this->assertNotContains('Reason', $names);
    }
}
