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

namespace Tests\Telemetry;

use App\Config\ConfigFactory;
use App\Config\ConfigInterface;
use PHPUnit\Framework\TestCase;
use App\Telemetry\UmamiTelemetry;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Fixed collector destination constants and configuration() gating.
 *
 * Runs isolated: other suites define TELEMETRY=false, and constants persist for the whole process.
 */
#[RunTestsInSeparateProcesses]
final class UmamiTelemetryEndpointConstantsPureTest extends TestCase
{
    public function testSharedCollectorEndpointAndWebsiteId(): void
    {
        $ref = new \ReflectionClass(UmamiTelemetry::class);
        $endpoint = $ref->getConstant('ENDPOINT');
        $websiteId = $ref->getConstant('WEBSITE_ID');

        self::assertSame('https://dynhost.mythical.systems', $endpoint);
        self::assertTrue(UmamiTelemetry::validEndpoint($endpoint));
        self::assertTrue(UmamiTelemetry::validWebsiteId($websiteId));
    }

    public function testConfigurationReflectsSettingAndEnvGates(): void
    {
        $previous = getenv('UMAMI_ENABLED');
        $hadEnv = array_key_exists('UMAMI_ENABLED', $_ENV);
        $prevArray = $hadEnv ? $_ENV['UMAMI_ENABLED'] : null;

        $config = $this->createStub(ConfigFactory::class);
        $config->method('getSetting')->willReturnCallback(
            static function (string $name, ?string $fallback): ?string {
                if ($name === ConfigInterface::TELEMETRY) {
                    return 'true';
                }

                return $fallback;
            }
        );

        putenv('UMAMI_ENABLED=true');
        $_ENV['UMAMI_ENABLED'] = 'true';
        try {
            $opts = UmamiTelemetry::configuration($config);
            self::assertTrue($opts['enabled']);
            self::assertFalse($opts['environment_disabled']);
            self::assertTrue($opts['configured']);
            self::assertSame('https://dynhost.mythical.systems', $opts['endpoint']);

            putenv('UMAMI_ENABLED=false');
            $_ENV['UMAMI_ENABLED'] = 'false';
            $disabled = UmamiTelemetry::configuration($config);
            self::assertFalse($disabled['enabled']);
            self::assertTrue($disabled['environment_disabled']);
        } finally {
            if ($previous === false) {
                putenv('UMAMI_ENABLED');
            } else {
                putenv('UMAMI_ENABLED=' . $previous);
            }
            if ($hadEnv) {
                $_ENV['UMAMI_ENABLED'] = $prevArray;
            } else {
                unset($_ENV['UMAMI_ENABLED']);
            }
        }
    }

    public function testConfigurationHonorsPanelTelemetrySettingOff(): void
    {
        $config = $this->createStub(ConfigFactory::class);
        $config->method('getSetting')->willReturn('false');

        $previous = getenv('UMAMI_ENABLED');
        $hadEnv = array_key_exists('UMAMI_ENABLED', $_ENV);
        $prevArray = $hadEnv ? $_ENV['UMAMI_ENABLED'] : null;
        putenv('UMAMI_ENABLED=true');
        $_ENV['UMAMI_ENABLED'] = 'true';
        try {
            $opts = UmamiTelemetry::configuration($config);
            self::assertFalse($opts['enabled']);
            self::assertFalse($opts['environment_disabled']);
        } finally {
            if ($previous === false) {
                putenv('UMAMI_ENABLED');
            } else {
                putenv('UMAMI_ENABLED=' . $previous);
            }
            if ($hadEnv) {
                $_ENV['UMAMI_ENABLED'] = $prevArray;
            } else {
                unset($_ENV['UMAMI_ENABLED']);
            }
        }
    }
}
