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

class CloudflareSubdomainServicePureTest extends TestCase
{
    public function testUnavailableWithoutCredentials(): void
    {
        $svc = new CloudflareSubdomainService('', '', '');
        $this->assertFalse($svc->isAvailable());

        $svc2 = new CloudflareSubdomainService('a@b.c', 'key', null);
        $this->assertFalse($svc2->isAvailable());
    }

    public function testCnamePayload(): void
    {
        $this->assertSame([
            'type' => 'CNAME',
            'name' => 'play.example.com',
            'content' => 'node.example.net',
            'ttl' => 120,
            'proxied' => false,
        ], CloudflareSubdomainService::cnamePayload('play.example.com', 'node.example.net'));
    }

    public function testAddressPayloadValidatesIpAndType(): void
    {
        $a = CloudflareSubdomainService::addressPayload('host.example', '1.2.3.4', 'a', 300);
        $this->assertSame('A', $a['type']);
        $this->assertSame('1.2.3.4', $a['content']);
        $this->assertSame(300, $a['ttl']);

        $this->assertNull(CloudflareSubdomainService::addressPayload('host.example', 'not-an-ip', 'A'));
        $this->assertNull(CloudflareSubdomainService::addressPayload('host.example', '1.2.3.4', 'CNAME'));
        $this->assertNull(CloudflareSubdomainService::addressPayload('host.example', '1.2.3.4', 'AAAA'));

        $aaaa = CloudflareSubdomainService::addressPayload('host.example', '2001:db8::1', 'AAAA');
        $this->assertSame('AAAA', $aaaa['type']);
    }

    public function testSrvPayload(): void
    {
        $payload = CloudflareSubdomainService::srvPayload(
            '_minecraft',
            'tcp',
            'play',
            'example.com',
            'node.example.net',
            25565,
            5,
            10,
            60
        );

        $this->assertSame('SRV', $payload['type']);
        $this->assertSame('_minecraft._tcp.play.example.com', $payload['name']);
        $this->assertSame(60, $payload['ttl']);
        $this->assertSame('_tcp', $payload['data']['proto']);
        $this->assertSame('play.example.com', $payload['data']['name']);
        $this->assertSame(25565, $payload['data']['port']);
        $this->assertSame(5, $payload['data']['priority']);
        $this->assertSame(10, $payload['data']['weight']);
    }
}
