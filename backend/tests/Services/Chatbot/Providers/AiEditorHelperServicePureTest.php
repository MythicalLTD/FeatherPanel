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

namespace App\Tests\Services\Chatbot\Providers;

use ReflectionClass;
use ReflectionMethod;
use PHPUnit\Framework\TestCase;
use App\Services\Chatbot\AiEditorHelperService;

/**
 * Pure truncate / JSON parse / unified-diff helpers (no ChatbotService HTTP).
 */
final class AiEditorHelperServicePureTest extends TestCase
{
    private object $helper;

    protected function setUp(): void
    {
        parent::setUp();
        $this->helper = (new ReflectionClass(AiEditorHelperService::class))->newInstanceWithoutConstructor();
    }

    private function invoke(string $method, mixed ...$args): mixed
    {
        $ref = new ReflectionMethod(AiEditorHelperService::class, $method);
        
        return $ref->invoke($this->helper, ...$args);
    }

    public function testTruncateHeadAndTail(): void
    {
        $this->assertSame('short', $this->invoke('truncateHead', 'short', 10));
        $head = $this->invoke('truncateHead', 'abcdefghij', 5);
        $this->assertStringStartsWith('abcde', $head);
        $this->assertStringContainsString('truncated', $head);

        $this->assertSame('short', $this->invoke('truncateTail', 'short', 10));
        $tail = $this->invoke('truncateTail', 'abcdefghij', 5);
        $this->assertStringEndsWith('fghij', $tail);
        $this->assertStringContainsString('truncated', $tail);
    }

    public function testParseJsonResponseHandlesFencesEmbeddedAndFallback(): void
    {
        $ok = $this->invoke('parseJsonResponse', "```json\n{\"explanation\":\"hi\",\"suggested_content\":null}\n```");
        $this->assertSame('hi', $ok['explanation']);
        $this->assertNull($ok['suggested_content']);

        $embedded = $this->invoke('parseJsonResponse', "prefix {\"explanation\":\"x\",\"file_path\":\"a.yml\"} suffix");
        $this->assertSame('x', $embedded['explanation']);
        $this->assertSame('a.yml', $embedded['file_path']);

        $empty = $this->invoke('parseJsonResponse', '   ');
        $this->assertStringContainsString('empty', strtolower($empty['explanation']));

        $plain = $this->invoke('parseJsonResponse', 'not json at all');
        $this->assertSame('not json at all', $plain['explanation']);
        $this->assertNull($plain['suggested_content']);
        $this->assertNull($plain['unified_diff']);
        $this->assertNull($plain['file_path']);
    }

    public function testParseJsonResponseAcceptsBareObject(): void
    {
        $bare = $this->invoke('parseJsonResponse', '{"explanation":"bare","suggested_content":"fixed"}');
        $this->assertSame('bare', $bare['explanation']);
        $this->assertSame('fixed', $bare['suggested_content']);
    }

    public function testBuildUnifiedDiff(): void
    {
        $diff = $this->invoke('buildUnifiedDiff', 'config.yml', "a\nb\n", "a\nc\n");
        $this->assertStringContainsString('--- a/config.yml', $diff);
        $this->assertStringContainsString('+++ b/config.yml', $diff);
        $this->assertStringContainsString(' a', $diff);
        $this->assertStringContainsString('-b', $diff);
        $this->assertStringContainsString('+c', $diff);
    }

    public function testBuildUnifiedDiffHandlesCrLfAndAdditions(): void
    {
        $diff = $this->invoke('buildUnifiedDiff', 'file.txt', "only\r\n", "only\r\nextra\r\n");
        $this->assertStringContainsString(' only', $diff);
        $this->assertStringContainsString('+extra', $diff);
        $this->assertStringNotContainsString('-only', $diff);
    }
}
