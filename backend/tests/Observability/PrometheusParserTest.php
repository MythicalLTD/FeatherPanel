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
use App\Observability\PrometheusParser;

/**
 * Gaps beyond NodeDaemonObservabilityTest::testParserReadsLabelsEscapesAndSpecialValues.
 */
class PrometheusParserTest extends TestCase
{
    public function testParseValueRecognizesCaseInsensitiveSpecials(): void
    {
        $this->assertSame(INF, PrometheusParser::parseValue('+Inf'));
        $this->assertSame(INF, PrometheusParser::parseValue('inf'));
        $this->assertSame(INF, PrometheusParser::parseValue('INF'));
        $this->assertSame(-INF, PrometheusParser::parseValue('-Inf'));
        $this->assertTrue(is_nan(PrometheusParser::parseValue('NaN')));
        $this->assertTrue(is_nan(PrometheusParser::parseValue('nan')));
        $this->assertSame(42.0, PrometheusParser::parseValue('42'));
        $this->assertSame(1.5e2, PrometheusParser::parseValue('1.5e2'));
        $this->assertNull(PrometheusParser::parseValue(''));
        $this->assertNull(PrometheusParser::parseValue('not-a-number'));
    }

    public function testParseLineEmptyLabelsAndUnknownEscape(): void
    {
        $this->assertSame(['m', [], 1.0], PrometheusParser::parseLine('m{} 1'));
        $this->assertSame(['m', [], 2.0], PrometheusParser::parseLine('m 2'));

        $parsed = PrometheusParser::parseLine('m{a="a\\x"} 3');
        $this->assertNotNull($parsed);
        $this->assertSame('a\\x', $parsed[1]['a'], 'unknown escapes keep the backslash and next char');

        $this->assertNull(PrometheusParser::parseLine(''));
        $this->assertNull(PrometheusParser::parseLine('9bad 1'));
        $this->assertNull(PrometheusParser::parseLine('m{=1} 1'));
        $this->assertNull(PrometheusParser::parseLine('m{a="unterminated'));
        $this->assertNull(PrometheusParser::parseLine('m{a="ok"}'));
        $this->assertNull(PrometheusParser::parseLine('m{a="ok"} nope'));
    }

    public function testParseSkipsCommentsBlankAndCapsAtMaxSamples(): void
    {
        $lines = ["# TYPE x gauge", '', 'x 1', 'y 2'];
        $p = PrometheusParser::parse(implode("\n", $lines));
        $this->assertSame(2, $p->count());
        $this->assertTrue($p->has('x'));
        $this->assertTrue($p->has('y'));

        $bulk = [];
        for ($i = 0; $i < PrometheusParser::MAX_SAMPLES + 25; ++$i) {
            $bulk[] = 'm_' . $i . ' 1';
        }
        $capped = PrometheusParser::parse(implode("\n", $bulk));
        $this->assertSame(PrometheusParser::MAX_SAMPLES, $capped->count());
        $this->assertFalse($capped->has('m_' . PrometheusParser::MAX_SAMPLES));
    }

    public function testSamplesMatchSumByAndHasPrefix(): void
    {
        $p = PrometheusParser::parse(implode("\n", [
            'hits{env="prod",region="eu"} 2',
            'hits{env="prod",region="us"} 5',
            'hits{env="dev",region="eu"} 1',
            'other_metric 9',
            'hits{env="prod",region="eu"} +Inf',
        ]));

        $this->assertCount(2, $p->samples('hits', ['env' => 'prod', 'region' => 'eu']));
        $this->assertSame([], $p->samples('hits', ['env' => 'staging']));
        $this->assertSame(7.0, $p->sum('hits', ['env' => 'prod']), 'non-finite sample ignored in sum');
        $this->assertSame(['eu' => 2.0, 'us' => 5.0], $p->sumBy('hits', 'region', ['env' => 'prod']));
        $this->assertSame(['' => 9.0], $p->sumBy('other_metric', 'missing'));
        $this->assertTrue($p->hasPrefix('hit'));
        $this->assertFalse($p->hasPrefix('missing_'));
        $this->assertNull($p->sum('absent'));
        $this->assertSame(2.0, $p->value('hits', ['env' => 'prod', 'region' => 'eu']));

        $infFirst = PrometheusParser::parse('solo +Inf');
        $this->assertNull($infFirst->value('solo'), 'non-finite first sample → null');
    }

    public function testCrLfLineEndings(): void
    {
        $p = PrometheusParser::parse("a 1\r\nb 2\r\n");
        $this->assertSame(2, $p->count());
        $this->assertSame(1.0, $p->value('a'));
        $this->assertSame(2.0, $p->value('b'));
    }
}
