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
use App\Services\Chatbot\Providers\PerplexityProvider;

/**
 * Pure message format / response parse for Perplexity (no HTTP).
 */
final class PerplexityProviderFormatTest extends TestCase
{
    private function provider(string $model = 'sonar-pro'): PerplexityProvider
    {
        $p = (new ReflectionClass(PerplexityProvider::class))->newInstanceWithoutConstructor();
        $ref = new ReflectionClass($p);
        foreach (['model' => $model, 'temperature' => 0.4, 'maxTokens' => 1500] as $name => $value) {
            $prop = $ref->getProperty($name);
            $prop->setValue($p, $value);
        }

        return $p;
    }

    public function testBuildPayloadOrdersSystemHistoryUser(): void
    {
        $payload = $this->provider()->buildPayload(
            'ask',
            [
                ['role' => 'user', 'content' => 'u1'],
                ['role' => 'assistant', 'content' => 'a1'],
            ],
            'cite sources'
        );
        $this->assertSame('sonar-pro', $payload['model']);
        $this->assertSame(0.4, $payload['temperature']);
        $this->assertSame(1500, $payload['max_tokens']);
        $this->assertSame('system', $payload['messages'][0]['role']);
        $this->assertSame('cite sources', $payload['messages'][0]['content']);
        $this->assertSame('ask', $payload['messages'][3]['content']);
    }

    public function testParseCompletionAndEstimatedUsageFallback(): void
    {
        $parsed = $this->provider('sonar')->parseCompletionResponse([
            'choices' => [['message' => ['content' => 'answer']]],
        ], 'abcd');
        $this->assertSame('answer', $parsed['response']);
        $this->assertSame('Perplexity sonar', $parsed['model']);
        $this->assertSame('estimated', $parsed['usage']['source']);
        $this->assertSame(1, $parsed['usage']['input_tokens']);

        $this->assertNull($this->provider()->parseCompletionResponse(['foo' => 1], 'x'));
    }

    public function testFormatHttpErrorWithoutNestedMessage(): void
    {
        $err = $this->provider()->formatHttpError(400, '{"error":{}}');
        $this->assertSame('Perplexity (Error)', $err['model']);
        $this->assertSame('Error from Perplexity API (HTTP 400)', $err['response']);
    }
}
