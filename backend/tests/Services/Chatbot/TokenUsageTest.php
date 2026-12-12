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

namespace App\Tests\Services\Chatbot;

use PHPUnit\Framework\TestCase;
use App\Services\Chatbot\TokenUsage;
use PHPUnit\Framework\Attributes\DataProvider;

class TokenUsageTest extends TestCase
{
    public function testEstimateTextTokensEmpty(): void
    {
        $this->assertSame(0, TokenUsage::estimateTextTokens(''));
        $this->assertSame(0, TokenUsage::estimateTextTokens('   '));
    }

    public function testEstimateTextTokensCeilDiv4(): void
    {
        $this->assertSame(1, TokenUsage::estimateTextTokens('a'));
        $this->assertSame(1, TokenUsage::estimateTextTokens('abcd'));
        $this->assertSame(2, TokenUsage::estimateTextTokens('abcde'));
        $this->assertSame(3, TokenUsage::estimateTextTokens(str_repeat('x', 9)));
    }

    public function testEstimateCombinesInputAndOutput(): void
    {
        $usage = TokenUsage::estimate('abcd', 'abcdefgh');
        $this->assertSame(1, $usage['input_tokens']);
        $this->assertSame(2, $usage['output_tokens']);
        $this->assertSame(3, $usage['total_tokens']);
        $this->assertSame('estimated', $usage['source']);
    }

    public function testFromOpenAiUsageFallsBackWhenNull(): void
    {
        $usage = TokenUsage::fromOpenAiUsage(null, 'abcd', 'ab');
        $this->assertSame('estimated', $usage['source']);
        $this->assertSame(1, $usage['input_tokens']);
        $this->assertSame(1, $usage['output_tokens']);
    }

    public function testFromOpenAiUsagePromptCompletionKeys(): void
    {
        $usage = TokenUsage::fromOpenAiUsage([
            'prompt_tokens' => 10,
            'completion_tokens' => 20,
            'total_tokens' => 30,
        ]);
        $this->assertSame(10, $usage['input_tokens']);
        $this->assertSame(20, $usage['output_tokens']);
        $this->assertSame(30, $usage['total_tokens']);
        $this->assertSame('provider', $usage['source']);
        $this->assertArrayHasKey('raw', $usage);
    }

    public function testFromOpenAiUsageAlternateKeysAndDerivedTotal(): void
    {
        $usage = TokenUsage::fromOpenAiUsage([
            'input_tokens' => 4,
            'output_tokens' => 6,
        ]);
        $this->assertSame(4, $usage['input_tokens']);
        $this->assertSame(6, $usage['output_tokens']);
        $this->assertSame(10, $usage['total_tokens']);
    }

    public function testFromGeminiUsageFallsBackWhenNull(): void
    {
        $usage = TokenUsage::fromGeminiUsage(null, 'abcd', '');
        $this->assertSame('estimated', $usage['source']);
        $this->assertSame(1, $usage['input_tokens']);
        $this->assertSame(0, $usage['output_tokens']);
    }

    public function testFromGeminiUsageCounts(): void
    {
        $usage = TokenUsage::fromGeminiUsage([
            'promptTokenCount' => 11,
            'candidatesTokenCount' => 22,
            'totalTokenCount' => 33,
        ]);
        $this->assertSame(11, $usage['input_tokens']);
        $this->assertSame(22, $usage['output_tokens']);
        $this->assertSame(33, $usage['total_tokens']);
        $this->assertSame('provider', $usage['source']);
    }

    public function testAggregateSumsAndPrefersProviderSource(): void
    {
        $agg = TokenUsage::aggregate([
            ['input_tokens' => 1, 'output_tokens' => 2, 'total_tokens' => 3, 'source' => 'estimated'],
            ['input_tokens' => 4, 'output_tokens' => 5, 'total_tokens' => 9, 'source' => 'provider', 'raw' => ['a' => 1]],
            'skip-me',
        ]);
        $this->assertSame(5, $agg['input_tokens']);
        $this->assertSame(7, $agg['output_tokens']);
        $this->assertSame(12, $agg['total_tokens']);
        $this->assertSame('provider', $agg['source']);
        $this->assertSame([['a' => 1]], $agg['raw']);
    }

    public function testAggregateEmptyIsUnknown(): void
    {
        $agg = TokenUsage::aggregate([]);
        $this->assertSame(0, $agg['input_tokens']);
        $this->assertSame(0, $agg['output_tokens']);
        $this->assertSame(0, $agg['total_tokens']);
        $this->assertSame('unknown', $agg['source']);
        $this->assertSame([], $agg['raw']);
    }

    public function testAggregateEstimatedOnly(): void
    {
        $agg = TokenUsage::aggregate([
            TokenUsage::estimate('a', 'b'),
        ]);
        $this->assertSame('estimated', $agg['source']);
    }

    public function testCompactRawTruncatesHugeProviderPayload(): void
    {
        $huge = ['blob' => str_repeat('z', 2500)];
        $usage = TokenUsage::fromOpenAiUsage([
            'prompt_tokens' => 1,
            'completion_tokens' => 1,
            'total_tokens' => 2,
            'meta' => $huge,
        ]);
        $this->assertSame(['truncated' => true], $usage['raw']);
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function textLengthCases(): iterable
    {
        yield 'four chars' => ['1234', 1];
        yield 'eight chars' => ['12345678', 2];
        yield 'trimmed spaces' => ['  ab  ', 1];
    }

    #[DataProvider('textLengthCases')]
    public function testEstimateTextTokensDataProvider(string $text, int $expected): void
    {
        $this->assertSame($expected, TokenUsage::estimateTextTokens($text));
    }
}
