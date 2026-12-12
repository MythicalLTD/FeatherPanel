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

namespace App\Tests\Observability;

use PHPUnit\Framework\TestCase;
use App\Observability\ObservabilityConfig;

/**
 * Gaps beyond ObservabilityTest config/label cases: bool/env/level/target edges and label caps.
 */
class ObservabilityConfigTest extends TestCase
{
    protected function tearDown(): void
    {
        unset($_ENV['FEATHERPANEL_LOG_FORMAT'], $_SERVER['FEATHERPANEL_LOG_FORMAT']);
        unset($_ENV['FEATHERPANEL_LOG_JSON_TARGET'], $_SERVER['FEATHERPANEL_LOG_JSON_TARGET']);
        putenv('FEATHERPANEL_LOG_FORMAT');
        putenv('FEATHERPANEL_LOG_JSON_TARGET');
        ObservabilityConfig::reset();
        parent::tearDown();
    }

    public function testKeysListMatchesPublicConstants(): void
    {
        $this->assertContains(ObservabilityConfig::METRICS_ENABLED, ObservabilityConfig::KEYS);
        $this->assertContains(ObservabilityConfig::LOKI_LABELS, ObservabilityConfig::KEYS);
        $this->assertCount(17, ObservabilityConfig::KEYS);
        $this->assertSame(['token', 'ip'], ObservabilityConfig::AUTH_MODES);
        $this->assertSame(['file', 'stderr', 'both'], ObservabilityConfig::JSON_TARGETS);
        $this->assertArrayHasKey('critical', ObservabilityConfig::LEVELS);
    }

    public function testNormalizeBoolTruthyAndFalsyVariants(): void
    {
        foreach (['1', 'true', 'TRUE', 'yes', 'on'] as $truthy) {
            $cfg = ObservabilityConfig::normalize([
                ObservabilityConfig::METRICS_ENABLED => $truthy,
                ObservabilityConfig::LOG_JSON_ENABLED => $truthy,
                ObservabilityConfig::LOG_ACCESS_ENABLED => $truthy,
                ObservabilityConfig::METRICS_NODE_PROBES => $truthy,
            ], true);
            $this->assertTrue($cfg['metrics_enabled'], $truthy);
            $this->assertTrue($cfg['log_json_enabled'], $truthy);
            $this->assertTrue($cfg['log_access_enabled'], $truthy);
            $this->assertTrue($cfg['metrics_node_probes'], $truthy);
        }

        foreach (['0', 'false', 'no', 'off', 'maybe'] as $falsy) {
            $cfg = ObservabilityConfig::normalize([
                ObservabilityConfig::METRICS_ENABLED => $falsy,
                ObservabilityConfig::METRICS_NODE_PROBES => $falsy,
            ], false);
            $this->assertFalse($cfg['metrics_enabled'], $falsy);
            $this->assertFalse($cfg['metrics_node_probes'], $falsy);
        }

        $empty = ObservabilityConfig::normalize([
            ObservabilityConfig::METRICS_NODE_PROBES => '',
        ], false);
        $this->assertTrue($empty['metrics_node_probes'], 'empty falls back to default true');
    }

    public function testNormalizeAuthModeTargetLevelAndLokiPasswordWhitespace(): void
    {
        $cfg = ObservabilityConfig::normalize([
            ObservabilityConfig::METRICS_AUTH_MODE => 'ip',
            ObservabilityConfig::LOG_JSON_TARGET => 'stderr',
            ObservabilityConfig::LOG_MIN_LEVEL => 'CRITICAL',
            ObservabilityConfig::LOKI_ENABLED => 'true',
            ObservabilityConfig::LOKI_URL => '  https://loki.example/  ',
            ObservabilityConfig::LOKI_PASSWORD => '  secret  ',
            ObservabilityConfig::METRICS_TOKEN_HASH => '  abc  ',
        ], true);

        $this->assertSame('ip', $cfg['metrics_auth_mode']);
        $this->assertSame('stderr', $cfg['log_json_target']);
        $this->assertSame('critical', $cfg['log_min_level']);
        $this->assertTrue($cfg['loki_enabled']);
        $this->assertSame('https://loki.example/', $cfg['loki_url']);
        $this->assertSame('  secret  ', $cfg['loki_password'], 'password is not trimmed');
        $this->assertSame('abc', $cfg['metrics_token_hash']);
        $this->assertTrue($cfg['loaded_from_database']);

        $bad = ObservabilityConfig::normalize([
            ObservabilityConfig::LOG_JSON_TARGET => 'syslog',
            ObservabilityConfig::LOG_MIN_LEVEL => 'trace',
        ], false);
        $this->assertSame('file', $bad['log_json_target']);
        $this->assertSame('info', $bad['log_min_level']);
        $this->assertFalse($bad['loaded_from_database']);
    }

    public function testEnvironmentOverridesJsonLogging(): void
    {
        $_ENV['FEATHERPANEL_LOG_FORMAT'] = 'json';
        $_ENV['FEATHERPANEL_LOG_JSON_TARGET'] = 'both';

        $cfg = ObservabilityConfig::normalize([], false);
        $this->assertTrue($cfg['log_json_enabled']);
        $this->assertSame('both', $cfg['log_json_target']);

        $_ENV['FEATHERPANEL_LOG_JSON_TARGET'] = 'not-a-target';
        $cfg = ObservabilityConfig::normalize([
            ObservabilityConfig::LOG_JSON_TARGET => 'stderr',
        ], false);
        $this->assertSame('stderr', $cfg['log_json_target'], 'invalid env target ignored');
    }

    public function testParseLabelsSkipsInvalidReservedAndCapsAtTen(): void
    {
        $pairs = [];
        for ($i = 0; $i < 12; ++$i) {
            $pairs[] = 'k' . $i . '=v' . $i;
        }
        $parsed = ObservabilityConfig::parseLabels(implode(',', $pairs) . ",app=panel,level=info,novalue,bad-name=x,empty=,toolong=" . str_repeat('x', 129));
        $this->assertCount(10, $parsed);
        $this->assertSame('v0', $parsed['k0']);
        $this->assertArrayNotHasKey('k10', $parsed);
        $this->assertArrayNotHasKey('app', $parsed);
        $this->assertSame([], ObservabilityConfig::parseLabels(''));
        $this->assertSame(['env' => 'prod'], ObservabilityConfig::parseLabels("env='prod'"));
    }

    public function testValidateLabelsMessages(): void
    {
        $this->assertNull(ObservabilityConfig::validateLabels(""));
        $this->assertNull(ObservabilityConfig::validateLabels("env=prod,region=eu"));
        $this->assertStringContainsString('Invalid label', (string) ObservabilityConfig::validateLabels('=novalue'));
        $this->assertStringContainsString('Invalid label', (string) ObservabilityConfig::validateLabels('name='));
        $this->assertStringContainsString('cannot be overridden', (string) ObservabilityConfig::validateLabels('job=panel'));
        $this->assertStringContainsString('cannot be overridden', (string) ObservabilityConfig::validateLabels('stream=stdout'));
    }

    public function testResetClearsSnapshot(): void
    {
        ObservabilityConfig::reset();
        // Without a booted App, get() falls through to normalize([], false) or catches.
        $first = ObservabilityConfig::get();
        $this->assertIsArray($first);
        $this->assertArrayHasKey('metrics_enabled', $first);
        ObservabilityConfig::reset();
        $second = ObservabilityConfig::get();
        $this->assertSame($first['metrics_auth_mode'], $second['metrics_auth_mode']);
    }
}
