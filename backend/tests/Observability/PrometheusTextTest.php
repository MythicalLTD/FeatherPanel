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
use App\Observability\PrometheusText;

/**
 * Gaps beyond ObservabilityTest: static helpers, HELP escaping, empty families, -Inf.
 */
class PrometheusTextTest extends TestCase
{
    public function testContentTypeConstant(): void
    {
        $this->assertSame('text/plain; version=0.0.4; charset=utf-8', PrometheusText::CONTENT_TYPE);
    }

    public function testEmptyRenderIsEmptyString(): void
    {
        $this->assertSame('', (new PrometheusText())->render());
    }

    public function testLabelsEmptyAndEscaped(): void
    {
        $this->assertSame('', PrometheusText::labels([]));
        $this->assertSame('{job="panel"}', PrometheusText::labels(['job' => 'panel']));
        $this->assertSame(
            '{path="a\\\\b\\"c\\nd"}',
            PrometheusText::labels(['path' => "a\\b\"c\nd"])
        );
    }

    public function testEscapeStandalone(): void
    {
        $this->assertSame('plain', PrometheusText::escape('plain'));
        $this->assertSame('\\\\', PrometheusText::escape('\\'));
        $this->assertSame('\\"', PrometheusText::escape('"'));
        $this->assertSame('\\n', PrometheusText::escape("\n"));
    }

    public function testValueNegativeInfinityAndLargeWholeFloat(): void
    {
        $this->assertSame('-Inf', PrometheusText::value(-INF));
        $this->assertSame('1000000', PrometheusText::value(1_000_000.0));
        $this->assertSame('1.5', PrometheusText::value(1.5));
        $this->assertSame('-3', PrometheusText::value(-3));
    }

    public function testHelpEscapesBackslashAndNewlineInRender(): void
    {
        $out = new PrometheusText();
        $out->gauge('fp_help', "line1\nline2\\tail", 1);
        $text = $out->render();

        $this->assertStringContainsString("# HELP fp_help line1\\nline2\\\\tail\n", $text);
        $this->assertStringContainsString("# TYPE fp_help gauge\nfp_help 1\n", $text);
    }

    public function testAddWithSuffixPreservesFamilyType(): void
    {
        $out = new PrometheusText();
        $out->add('fp_custom', 'untyped', 'Custom.', 9, ['k' => 'v'], '_extra');
        $text = $out->render();

        $this->assertStringContainsString('# TYPE fp_custom untyped', $text);
        $this->assertStringContainsString('fp_custom_extra{k="v"} 9', $text);
    }

    public function testHistogramMissingBucketCountsDefaultToZero(): void
    {
        $out = new PrometheusText();
        $out->histogram('fp_h', 'H.', [0.5], [], 0.0);
        $text = $out->render();

        $this->assertStringContainsString('fp_h_bucket{le="0.5"} 0', $text);
        $this->assertStringContainsString('fp_h_bucket{le="+Inf"} 0', $text);
        $this->assertStringContainsString('fp_h_sum 0', $text);
        $this->assertStringContainsString('fp_h_count 0', $text);
    }
}
