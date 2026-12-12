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

namespace App\Tests\Services\FeatherZeroTrust;

use App\App;
use ReflectionClass;
use ReflectionProperty;
use PHPUnit\Framework\TestCase;
use App\Config\ConfigFactory;
use App\Services\FeatherZeroTrust\Configuration;

/**
 * Default policy shape from Configuration::getAll with a stubbed config (no DB/HTTP).
 */
class ConfigurationGetAllDefaultsPureTest extends TestCase
{
    private function configurationWithSettings(array $settings): Configuration
    {
        $configFactory = $this->createStub(ConfigFactory::class);
        $configFactory->method('getSetting')->willReturnCallback(
            static function (string $name, ?string $fallback = null) use ($settings): ?string {
                return array_key_exists($name, $settings) ? $settings[$name] : $fallback;
            }
        );

        $app = $this->createStub(App::class);
        $app->method('getConfig')->willReturn($configFactory);

        $ref = new ReflectionClass(Configuration::class);
        /** @var Configuration $configuration */
        $configuration = $ref->newInstanceWithoutConstructor();
        $prop = new ReflectionProperty(Configuration::class, 'app');
        $prop->setValue($configuration, $app);

        return $configuration;
    }

    public function testGetAllUsesBuiltInDefaultsWhenUnset(): void
    {
        $all = $this->configurationWithSettings([])->getAll();

        $this->assertFalse($all['enabled']);
        $this->assertFalse($all['auto_suspend']);
        $this->assertSame(15, $all['scan_interval']);
        $this->assertSame(10_485_760, $all['max_file_size']);
        $this->assertSame(10, $all['max_depth']);
        $this->assertFalse($all['malwarebazaar_enabled']);
        $this->assertSame('100', $all['malwarebazaar_selector']);
        $this->assertTrue($all['malwarebazaar_confirm_imported']);
        $this->assertFalse($all['malwarebazaar_require_signature']);
        $this->assertSame('malware', $all['malwarebazaar_default_detection_type']);
        $this->assertSame(0, $all['malwarebazaar_max_age_hours']);
        $this->assertSame([], $all['malwarebazaar_allowed_file_types']);
        $this->assertSame([], $all['malwarebazaar_blocked_tags']);
        $this->assertContains('.jar', $all['ignored_extensions']);
        $this->assertContains('latest.log', $all['ignored_files']);
        $this->assertContains('logs', $all['ignored_paths']);
        $this->assertContains('xmrig', $all['miner_indicators']);
        $this->assertSame(0.96, $all['high_cpu_threshold']);
    }

    public function testGetAllParsesStoredOverrides(): void
    {
        $all = $this->configurationWithSettings([
            'featherzerotrust.enabled' => 'true',
            'featherzerotrust.auto_suspend' => 'true',
            'featherzerotrust.scan_interval' => '30',
            'featherzerotrust.max_file_size' => '2048',
            'featherzerotrust.malwarebazaar_selector' => 'time',
            'featherzerotrust.malwarebazaar_confirm_imported' => 'false',
            'featherzerotrust.ignored_extensions' => '[".bin"]',
            'featherzerotrust.suspicious_ports' => '[9050]',
        ])->getAll();

        $this->assertTrue($all['enabled']);
        $this->assertTrue($all['auto_suspend']);
        $this->assertSame(30, $all['scan_interval']);
        $this->assertSame(2048, $all['max_file_size']);
        $this->assertSame('time', $all['malwarebazaar_selector']);
        $this->assertFalse($all['malwarebazaar_confirm_imported']);
        $this->assertSame(['.bin'], $all['ignored_extensions']);
        $this->assertSame([9050], $all['suspicious_ports']);
    }

    public function testGetAllFallsBackWhenJsonInvalid(): void
    {
        $all = $this->configurationWithSettings([
            'featherzerotrust.ignored_files' => '{broken',
        ])->getAll();

        $this->assertContains('latest.log', $all['ignored_files']);
    }
}
