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
use App\Services\Chatbot\Providers\OpenAIProvider;

/**
 * Pure message format / response parse for OpenAI (no HTTP, no App boot).
 */
final class OpenAIProviderFormatTest extends TestCase
{
    private function provider(string $model = 'gpt-4o-mini', float $temperature = 0.5, int $maxTokens = 1024): OpenAIProvider
    {
        $p = (new ReflectionClass(OpenAIProvider::class))->newInstanceWithoutConstructor();
        $ref = new ReflectionClass($p);
        foreach (['model' => $model, 'temperature' => $temperature, 'maxTokens' => $maxTokens] as $name => $value) {
            $prop = $ref->getProperty($name);
            $prop->setValue($p, $value);
        }

        return $p;
    }

    public function testBuildMessagesIncludesSystemHistoryAndUser(): void
    {
        $history = [
            ['role' => 'user', 'content' => 'old1'],
            ['role' => 'assistant', 'content' => 'a1'],
            ['role' => 'user', 'content' => 'old2'],
        ];
        $messages = $this->provider()->buildMessages('now', $history, 'sys');
        $this->assertSame('system', $messages[0]['role']);
        $this->assertSame('sys', $messages[0]['content']);
        $this->assertCount(5, $messages);
        $this->assertSame(['role' => 'user', 'content' => 'now'], $messages[4]);
    }

    public function testBuildMessagesOmitsEmptySystemAndCapsHistoryAtTen(): void
    {
        $history = [];
        for ($i = 0; $i < 15; ++$i) {
            $history[] = ['role' => 'user', 'content' => "m{$i}"];
        }
        $messages = $this->provider()->buildMessages('latest', $history, '');
        $this->assertSame('user', $messages[0]['role']);
        $this->assertSame('m5', $messages[0]['content']);
        $this->assertCount(11, $messages);
        $this->assertSame('latest', $messages[10]['content']);
    }

    public function testBuildPayloadWiresModelTemperatureAndMaxTokens(): void
    {
        $payload = $this->provider('gpt-test', 0.2, 512)->buildPayload('hi', [], 'be brief');
        $this->assertSame('gpt-test', $payload['model']);
        $this->assertSame(0.2, $payload['temperature']);
        $this->assertSame(512, $payload['max_tokens']);
        $this->assertSame('be brief', $payload['messages'][0]['content']);
    }

    public function testParseCompletionResponseSuccessAndUsage(): void
    {
        $parsed = $this->provider('gpt-4o')->parseCompletionResponse([
            'choices' => [['message' => ['content' => 'Hello world']]],
            'usage' => ['prompt_tokens' => 3, 'completion_tokens' => 2, 'total_tokens' => 5],
        ], 'hi');
        $this->assertNotNull($parsed);
        $this->assertSame('Hello world', $parsed['response']);
        $this->assertSame('OpenAI gpt-4o', $parsed['model']);
        $this->assertSame(5, $parsed['usage']['total_tokens']);
        $this->assertSame('provider', $parsed['usage']['source']);
    }

    public function testParseCompletionResponseRejectsMissingContent(): void
    {
        $this->assertNull($this->provider()->parseCompletionResponse(['choices' => []], 'x'));
        $this->assertNull($this->provider()->parseCompletionResponse([], 'x'));
    }

    public function testFormatHttpErrorExtractsApiMessage(): void
    {
        $err = $this->provider()->formatHttpError(429, '{"error":{"message":"rate limited"}}');
        $this->assertSame('OpenAI (Error)', $err['model']);
        $this->assertStringContainsString('HTTP 429', $err['response']);
        $this->assertStringContainsString('rate limited', $err['response']);
    }
}
