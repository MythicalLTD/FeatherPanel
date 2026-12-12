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

namespace App\Tests\Services\Dns;

use PHPUnit\Framework\TestCase;
use App\Services\Dns\Providers\DesecDnsProvider;
use App\Services\Dns\Providers\HetznerDnsProvider;
use App\Services\Dns\Providers\DnsProviderRegistry;
use App\Services\Dns\Providers\CloudflareDnsProvider;
use App\Services\Dns\Providers\AbstractApiDnsProvider;
use App\Services\Dns\Providers\DigitalOceanDnsProvider;
use App\Services\Dns\Providers\IonosDnsProvider;

class DnsProviderRegistryTest extends TestCase
{
    public function testClassesKeyedByProviderId(): void
    {
        $classes = DnsProviderRegistry::classes();
        $this->assertSame([
            'cloudflare' => CloudflareDnsProvider::class,
            'hetzner' => HetznerDnsProvider::class,
            'ionos' => IonosDnsProvider::class,
            'digitalocean' => DigitalOceanDnsProvider::class,
            'desec' => DesecDnsProvider::class,
        ], $classes);
        foreach ($classes as $id => $class) {
            $this->assertSame($id, $class::id());
        }
    }

    public function testDescribeMatchesClasses(): void
    {
        $described = DnsProviderRegistry::describe();
        $this->assertCount(5, $described);
        foreach ($described as $row) {
            $this->assertTrue(DnsProviderRegistry::has($row['id']));
            $class = DnsProviderRegistry::classes()[$row['id']];
            $this->assertSame($class::label(), $row['label']);
            $this->assertSame($class::help(), $row['help']);
            $this->assertNotSame('', $row['label']);
            $this->assertNotSame('', $row['help']);
        }
        $this->assertFalse(DnsProviderRegistry::has('route53'));
        $this->assertFalse(DnsProviderRegistry::has(''));
    }

    public function testCreateUnknownThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown DNS provider');
        DnsProviderRegistry::create('nope', 'tok');
    }

    public function testCreateWithTransportDoesNotHitNetwork(): void
    {
        $calls = 0;
        $transport = static function () use (&$calls): array {
            ++$calls;

            return ['status' => 200, 'body' => ['result' => [], 'result_info' => ['total_pages' => 1]]];
        };
        $provider = DnsProviderRegistry::create('cloudflare', 'tok', $transport);
        $this->assertInstanceOf(AbstractApiDnsProvider::class, $provider);
        $this->assertInstanceOf(CloudflareDnsProvider::class, $provider);
        $this->assertSame([], $provider->listZones());
        $this->assertSame(1, $calls);
    }
}
