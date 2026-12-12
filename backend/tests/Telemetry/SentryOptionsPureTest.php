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

use ReflectionMethod;
use PHPUnit\Framework\TestCase;
use App\Telemetry\SentryTelemetry;

final class SentryOptionsPureTest extends TestCase
{
    public function testOptionsAlwaysDisableDsnAndClampSampleRate(): void
    {
        $opts = SentryTelemetry::options([
            'SENTRY_DSN' => 'https://public@example.invalid/1',
            'SENTRY_ENVIRONMENT' => 'staging',
            'SENTRY_TRACES_SAMPLE_RATE' => '0.5',
            'SENTRY_RELEASE' => 'featherpanel@test',
        ]);

        self::assertNull($opts['dsn']);
        self::assertSame('staging', $opts['environment']);
        self::assertSame(0.5, $opts['traces_sample_rate']);
        self::assertSame('featherpanel@test', $opts['release']);
        self::assertFalse($opts['send_default_pii']);
        self::assertSame('none', $opts['max_request_body_size']);
        self::assertSame([SentryTelemetry::class, 'sanitizeEvent'], $opts['before_send']);
    }

    public function testOptionsFallBackEnvironmentAndInvalidRates(): void
    {
        $fromAppEnv = SentryTelemetry::options(['APP_ENV' => 'testing']);
        self::assertSame('testing', $fromAppEnv['environment']);
        self::assertSame(0.01, $fromAppEnv['traces_sample_rate']);

        self::assertSame(0.0, SentryTelemetry::options(['SENTRY_TRACES_SAMPLE_RATE' => '0'])['traces_sample_rate']);
        self::assertSame(1.0, SentryTelemetry::options(['SENTRY_TRACES_SAMPLE_RATE' => '1'])['traces_sample_rate']);
        self::assertSame(0.01, SentryTelemetry::options(['SENTRY_TRACES_SAMPLE_RATE' => '2'])['traces_sample_rate']);
        self::assertSame(0.01, SentryTelemetry::options(['SENTRY_TRACES_SAMPLE_RATE' => 'nope'])['traces_sample_rate']);
    }

    public function testRedactFiltersSecretsTokensAndQueryStrings(): void
    {
        $m = new ReflectionMethod(SentryTelemetry::class, 'redact');
        self::assertSame(
            'Authorization Bearer [Filtered]',
            $m->invoke(null, 'Authorization Bearer abc.def.ghi')
        );
        self::assertSame(
            'password=[Filtered] token=[Filtered]',
            $m->invoke(null, 'password=supersecret token=xyz')
        );
        self::assertSame(
            'https://panel.example/api?[Filtered]',
            $m->invoke(null, 'https://panel.example/api?session=abc&x=1')
        );
    }

    public function testSanitizeDataFiltersSensitiveKeysRecursively(): void
    {
        $m = new ReflectionMethod(SentryTelemetry::class, 'sanitizeData');
        $out = $m->invoke(null, [
            'ok' => 'plain',
            'api_key' => 'leak',
            'nested' => [
                'Authorization' => 'Bearer x',
                'note' => 'password=hidden',
            ],
        ]);

        self::assertSame('plain', $out['ok']);
        self::assertSame('[Filtered]', $out['api_key']);
        self::assertSame('[Filtered]', $out['nested']['Authorization']);
        self::assertSame('password=[Filtered]', $out['nested']['note']);
    }
}
