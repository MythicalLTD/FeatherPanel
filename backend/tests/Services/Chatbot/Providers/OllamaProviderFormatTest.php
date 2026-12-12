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
use App\Services\Chatbot\Providers\OllamaProvider;

/**
 * Pure prompt/payload format and response parse for Ollama (no HTTP).
 */
final class OllamaProviderFormatTest extends TestCase
{
    private function provider(string $model = 'llama3.2'): OllamaProvider
    {
        $p = (new ReflectionClass(OllamaProvider::class))->newInstanceWithoutConstructor();
        $ref = new ReflectionClass($p);
        foreach (['model' => $model, 'temperature' => 0.8, 'maxTokens' => 512, 'baseUrl' => 'http://127.0.0.1:11434'] as $name => $value) {
            $prop = $ref->getProperty($name);
            $prop->setValue($p, $value);
        }

        return $p;
    }

    public function testBuildPromptFlattensRolesAndEndsWithAssistantCue(): void
    {
        $prompt = $this->provider()->buildPrompt('help', [
            ['role' => 'user', 'content' => 'hi'],
            ['role' => 'assistant', 'content' => 'hello'],
        ]);
        $this->assertSame(
            "User: hi\n\nAssistant: hello\n\nUser: help\n\nAssistant:",
            $prompt
        );
    }

    public function testBuildPayloadAddsSystemAndOptions(): void
    {
        $payload = $this->provider('mistral')->buildPayload('q', [], 'system rules');
        $this->assertSame('mistral', $payload['model']);
        $this->assertFalse($payload['stream']);
        $this->assertSame('system rules', $payload['system']);
        $this->assertSame(0.8, $payload['options']['temperature']);
        $this->assertSame(512, $payload['options']['num_predict']);
        $this->assertStringEndsWith("User: q\n\nAssistant:", $payload['prompt']);

        $noSystem = $this->provider()->buildPayload('q', [], '');
        $this->assertArrayNotHasKey('system', $noSystem);
    }

    public function testParseUsesProviderCountsOrEstimates(): void
    {
        $withCounts = $this->provider()->parseCompletionResponse([
            'response' => 'out',
            'prompt_eval_count' => 11,
            'eval_count' => 7,
        ], 'prompt text');
        $this->assertSame(11, $withCounts['usage']['input_tokens']);
        $this->assertSame(7, $withCounts['usage']['output_tokens']);
        $this->assertSame(18, $withCounts['usage']['total_tokens']);
        $this->assertSame('provider', $withCounts['usage']['source']);
        $this->assertSame('Ollama llama3.2', $withCounts['model']);

        $estimated = $this->provider()->parseCompletionResponse(['response' => 'abcd'], 'abcd');
        $this->assertSame('estimated', $estimated['usage']['source']);
        $this->assertSame(1, $estimated['usage']['input_tokens']);
        $this->assertSame(1, $estimated['usage']['output_tokens']);

        $this->assertNull($this->provider()->parseCompletionResponse(['done' => true], 'p'));
    }

    public function testFormatHttpError404MentionsPull(): void
    {
        $err = $this->provider('codellama')->formatHttpError(404, '{"error":"missing"}');
        $this->assertStringContainsString('ollama pull codellama', $err['response']);
        $this->assertSame('Ollama (Error)', $err['model']);

        $auth = $this->provider()->formatHttpError(401, '{}');
        $this->assertStringContainsString('Unauthorized', $auth['response']);
    }
}
