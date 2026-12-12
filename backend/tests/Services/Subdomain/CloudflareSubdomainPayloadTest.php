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

namespace App\Tests\Services\Subdomain;

use PHPUnit\Framework\TestCase;
use App\Services\Subdomain\CloudflareSubdomainService;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Pure DNS record payload builders for Cloudflare subdomain records.
 */
class CloudflareSubdomainPayloadTest extends TestCase
{
    public function testCnamePayloadDefaults(): void
    {
        $this->assertSame(
            [
                'type' => 'CNAME',
                'name' => 'play.example.com',
                'content' => 'node.example.net',
                'ttl' => 120,
                'proxied' => false,
            ],
            CloudflareSubdomainService::cnamePayload('play.example.com', 'node.example.net')
        );
    }

    public function testCnamePayloadCustomTtl(): void
    {
        $payload = CloudflareSubdomainService::cnamePayload('a.b.c', 'target.tld', 300);
        $this->assertSame(300, $payload['ttl']);
        $this->assertFalse($payload['proxied']);
    }

    public function testSrvPayloadShapeAndName(): void
    {
        $payload = CloudflareSubdomainService::srvPayload(
            '_minecraft',
            'tcp',
            'lobby',
            'example.com',
            'target.example.com',
            25565,
            10,
            20,
            60
        );

        $this->assertSame('SRV', $payload['type']);
        $this->assertSame('_minecraft._tcp.lobby.example.com', $payload['name']);
        $this->assertSame(60, $payload['ttl']);
        $this->assertSame(
            [
                'service' => '_minecraft',
                'proto' => '_tcp',
                'name' => 'lobby.example.com',
                'priority' => 10,
                'weight' => 20,
                'port' => 25565,
                'target' => 'target.example.com',
            ],
            $payload['data']
        );
    }

    public function testSrvPayloadDefaultPriorityWeightTtl(): void
    {
        $payload = CloudflareSubdomainService::srvPayload(
            '_minecraft',
            'udp',
            'gs',
            'panel.test',
            'wings.test',
            19132
        );
        $this->assertSame(1, $payload['data']['priority']);
        $this->assertSame(1, $payload['data']['weight']);
        $this->assertSame(120, $payload['ttl']);
        $this->assertSame('_udp', $payload['data']['proto']);
    }

    /**
     * @return iterable<string, array{string, string, string, bool}>
     */
    public static function addressSuccessCases(): iterable
    {
        yield 'A ipv4' => ['host.example.com', '203.0.113.10', 'A', true];
        yield 'AAAA ipv6' => ['host.example.com', '2001:db8::1', 'AAAA', true];
        yield 'a lowercase' => ['host.example.com', '198.51.100.1', 'a', true];
        yield 'aaaa lowercase' => ['host.example.com', '2001:db8::2', 'aaaa', true];
    }

    #[DataProvider('addressSuccessCases')]
    public function testAddressPayloadValid(string $fqdn, string $ip, string $type, bool $expectArray): void
    {
        $payload = CloudflareSubdomainService::addressPayload($fqdn, $ip, $type);
        $this->assertNotNull($payload);
        $this->assertSame(strtoupper($type), $payload['type']);
        $this->assertSame($fqdn, $payload['name']);
        $this->assertSame($ip, $payload['content']);
        $this->assertSame(120, $payload['ttl']);
        $this->assertFalse($payload['proxied']);
        $this->assertTrue($expectArray);
    }

    public function testAddressPayloadCustomTtl(): void
    {
        $payload = CloudflareSubdomainService::addressPayload('x.y', '127.0.0.1', 'A', 600);
        $this->assertNotNull($payload);
        $this->assertSame(600, $payload['ttl']);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function addressRejectCases(): iterable
    {
        yield 'bad type' => ['h.example.com', '203.0.113.1', 'CNAME'];
        yield 'txt type' => ['h.example.com', '203.0.113.1', 'TXT'];
        yield 'A with ipv6' => ['h.example.com', '2001:db8::1', 'A'];
        yield 'AAAA with ipv4' => ['h.example.com', '203.0.113.1', 'AAAA'];
        yield 'A with hostname' => ['h.example.com', 'not-an-ip', 'A'];
        yield 'empty ip' => ['h.example.com', '', 'A'];
    }

    #[DataProvider('addressRejectCases')]
    public function testAddressPayloadRejectsInvalid(string $fqdn, string $ip, string $type): void
    {
        $this->assertNull(CloudflareSubdomainService::addressPayload($fqdn, $ip, $type));
    }
}
