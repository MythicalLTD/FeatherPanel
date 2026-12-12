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
use App\Services\Dns\Providers\IonosDnsProvider;
use App\Services\Dns\Providers\CloudflareDnsProvider;
use App\Services\Dns\Providers\DigitalOceanDnsProvider;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Pure static id/label/help — no HTTP / transport.
 */
class DnsProviderStaticMetaTest extends TestCase
{
    /**
     * @return array<string, array{class-string, string, string}>
     */
    public static function providers(): array
    {
        return [
            'cloudflare' => [CloudflareDnsProvider::class, 'cloudflare', 'Cloudflare'],
            'hetzner' => [HetznerDnsProvider::class, 'hetzner', 'Hetzner'],
            'ionos' => [IonosDnsProvider::class, 'ionos', 'IONOS'],
            'digitalocean' => [DigitalOceanDnsProvider::class, 'digitalocean', 'DigitalOcean'],
            'desec' => [DesecDnsProvider::class, 'desec', 'deSEC'],
        ];
    }

    #[DataProvider('providers')]
    public function testIdLabelAndHelp(string $class, string $id, string $labelContains): void
    {
        $this->assertSame($id, $class::id());
        $this->assertStringContainsString($labelContains, $class::label());
        $help = $class::help();
        $this->assertGreaterThan(20, strlen($help));
        $this->assertMatchesRegularExpression('/token|API|key/i', $help);
    }
}
