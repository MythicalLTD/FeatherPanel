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

require_once __DIR__ . '/Support/CapturingDnsTransport.php';

use PHPUnit\Framework\TestCase;
use App\Services\Dns\Providers\DesecDnsProvider;
use App\Services\Dns\Providers\HetznerDnsProvider;
use App\Services\Dns\Providers\IonosDnsProvider;
use App\Services\Dns\Providers\DnsProviderRegistry;
use App\Services\Dns\Providers\CloudflareDnsProvider;
use App\Services\Dns\Providers\AbstractApiDnsProvider;
use App\Services\Dns\Providers\DigitalOceanDnsProvider;
use App\Tests\Services\Dns\Support\CapturingDnsTransport;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Registry edges not covered by the happy-path registry suite (no HTTP).
 */
class DnsProviderRegistryGapsTest extends TestCase
{
    /**
     * @return array<string, array{string, class-string<AbstractApiDnsProvider>}>
     */
    public static function registeredProviders(): array
    {
        return [
            'cloudflare' => ['cloudflare', CloudflareDnsProvider::class],
            'hetzner' => ['hetzner', HetznerDnsProvider::class],
            'ionos' => ['ionos', IonosDnsProvider::class],
            'digitalocean' => ['digitalocean', DigitalOceanDnsProvider::class],
            'desec' => ['desec', DesecDnsProvider::class],
        ];
    }

    #[DataProvider('registeredProviders')]
    public function testCreateReturnsExactClassForEveryId(string $id, string $class): void
    {
        $provider = DnsProviderRegistry::create($id, 'tok', new CapturingDnsTransport());
        $this->assertInstanceOf($class, $provider);
        $this->assertInstanceOf(AbstractApiDnsProvider::class, $provider);
        $this->assertTrue(DnsProviderRegistry::has($id));
    }

    public function testHasIsCaseSensitiveAndRejectsWhitespace(): void
    {
        $this->assertTrue(DnsProviderRegistry::has('cloudflare'));
        $this->assertFalse(DnsProviderRegistry::has('Cloudflare'));
        $this->assertFalse(DnsProviderRegistry::has('CLOUDFLARE'));
        $this->assertFalse(DnsProviderRegistry::has(' cloudflare'));
        $this->assertFalse(DnsProviderRegistry::has('cloudflare '));
    }

    public function testDescribeOrderMatchesClassesIteration(): void
    {
        $idsFromClasses = array_keys(DnsProviderRegistry::classes());
        $idsFromDescribe = array_column(DnsProviderRegistry::describe(), 'id');
        $this->assertSame($idsFromClasses, $idsFromDescribe);
        $this->assertSame(
            ['cloudflare', 'hetzner', 'ionos', 'digitalocean', 'desec'],
            $idsFromClasses
        );
    }

    public function testCreateWithoutTransportStillInstantiates(): void
    {
        // Construction must not open a network socket; only a later API call would.
        $provider = DnsProviderRegistry::create('hetzner', 'tok');
        $this->assertInstanceOf(HetznerDnsProvider::class, $provider);
    }

    public function testCreateUnknownListsNoPartialMatch(): void
    {
        foreach (['cloud', 'flare', 'hetz', 'digital', 'sec'] as $partial) {
            $this->assertFalse(DnsProviderRegistry::has($partial));
        }
        $this->expectException(\InvalidArgumentException::class);
        DnsProviderRegistry::create('digital', 'tok', new CapturingDnsTransport());
    }

    public function testClassesMapIsKeyedOnlyByProviderId(): void
    {
        $classes = DnsProviderRegistry::classes();
        $this->assertCount(5, $classes);
        foreach ($classes as $id => $class) {
            $this->assertIsString($id);
            $this->assertTrue(class_exists($class));
            $this->assertTrue(is_subclass_of($class, AbstractApiDnsProvider::class));
            $this->assertArrayNotHasKey(0, $classes);
        }
    }
}
