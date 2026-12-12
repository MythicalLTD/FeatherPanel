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
use PHPUnit\Framework\TestCase;
use App\Services\Chatbot\Providers\GoogleGeminiProvider;

/**
 * Pure contents/payload format and response parse for Gemini (no HTTP).
 */
final class GoogleGeminiProviderFormatTest extends TestCase
{
    private function provider(string $model = 'gemini-2.5-flash'): GoogleGeminiProvider
    {
        $p = (new ReflectionClass(GoogleGeminiProvider::class))->newInstanceWithoutConstructor();
        $ref = new ReflectionClass($p);
        foreach (['model' => $model, 'temperature' => 0.6, 'maxTokens' => 2048] as $name => $value) {
            $prop = $ref->getProperty($name);
            $prop->setValue($p, $value);
        }

        return $p;
    }

    public function testBuildContentsMapsAssistantToModelAndAppendsUser(): void
    {
        $contents = $this->provider()->buildContents('now', [
            ['role' => 'user', 'content' => 'u'],
            ['role' => 'assistant', 'content' => 'a'],
        ]);
        $this->assertSame('user', $contents[0]['role']);
        $this->assertSame([['text' => 'u']], $contents[0]['parts']);
        $this->assertSame('model', $contents[1]['role']);
        $this->assertSame([['text' => 'a']], $contents[1]['parts']);
        $this->assertSame('user', $contents[2]['role']);
        $this->assertSame([['text' => 'now']], $contents[2]['parts']);
    }

    public function testBuildPayloadAddsSystemInstructionAndGenerationConfig(): void
    {
        $with = $this->provider('gemini-pro')->buildPayload('hi', [], 'be helpful');
        $this->assertArrayHasKey('systemInstruction', $with);
        $this->assertSame([['text' => 'be helpful']], $with['systemInstruction']['parts']);
        $this->assertSame(0.6, $with['generationConfig']['temperature']);
        $this->assertSame(40, $with['generationConfig']['topK']);
        $this->assertSame(0.95, $with['generationConfig']['topP']);
        $this->assertSame(2048, $with['generationConfig']['maxOutputTokens']);

        $without = $this->provider()->buildPayload('hi', [], '');
        $this->assertArrayNotHasKey('systemInstruction', $without);
    }

    public function testHistoryWindowLastTenPlusCurrent(): void
    {
        $history = [];
        for ($i = 0; $i < 14; ++$i) {
            $history[] = ['role' => 'user', 'content' => "h{$i}"];
        }
        $contents = $this->provider()->buildContents('cur', $history);
        $this->assertCount(11, $contents);
        $this->assertSame('h4', $contents[0]['parts'][0]['text']);
        $this->assertSame('cur', $contents[10]['parts'][0]['text']);
    }

    public function testParseCompletionResponse(): void
    {
        $parsed = $this->provider('gemini-2.5-pro')->parseCompletionResponse([
            'candidates' => [['content' => ['parts' => [['text' => 'gemini says hi']]]]],
            'usageMetadata' => [
                'promptTokenCount' => 4,
                'candidatesTokenCount' => 6,
                'totalTokenCount' => 10,
            ],
        ], 'q');
        $this->assertSame('gemini says hi', $parsed['response']);
        $this->assertSame('Google Gemini gemini-2.5-pro', $parsed['model']);
        $this->assertSame(10, $parsed['usage']['total_tokens']);
        $this->assertNull($this->provider()->parseCompletionResponse(['candidates' => []], 'q'));
    }

    public function testFormatHttpErrorSpecialCases(): void
    {
        $p = $this->provider('missing-model');
        $notFound = $p->formatHttpError(404, '{"error":{"message":"nope"}}');
        $this->assertStringContainsString('missing-model', $notFound['response']);
        $this->assertStringContainsString('Details:', $notFound['response']);

        $auth = $p->formatHttpError(403, '{}');
        $this->assertStringContainsString('Invalid or unauthorized', $auth['response']);
        $this->assertSame('Google Gemini (Error)', $auth['model']);
    }
}
