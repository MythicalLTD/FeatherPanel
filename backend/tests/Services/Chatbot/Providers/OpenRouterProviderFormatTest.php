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
use App\Services\Chatbot\Providers\OpenRouterProvider;

/**
 * Pure message format / response parse for OpenRouter (no HTTP).
 */
final class OpenRouterProviderFormatTest extends TestCase
{
    private function provider(string $model = 'openai/gpt-4o-mini'): OpenRouterProvider
    {
        $p = (new ReflectionClass(OpenRouterProvider::class))->newInstanceWithoutConstructor();
        $ref = new ReflectionClass($p);
        foreach (['model' => $model, 'temperature' => 0.3, 'maxTokens' => 900] as $name => $value) {
            $prop = $ref->getProperty($name);
            $prop->setValue($p, $value);
        }

        return $p;
    }

    public function testBuildMessagesMatchesChatCompletionsShape(): void
    {
        $messages = $this->provider()->buildMessages(
            'current',
            [['role' => 'user', 'content' => 'prior']],
            'system text'
        );
        $this->assertSame([
            ['role' => 'system', 'content' => 'system text'],
            ['role' => 'user', 'content' => 'prior'],
            ['role' => 'user', 'content' => 'current'],
        ], $messages);
    }

    public function testParseUsesResponseModelStringOrIdObject(): void
    {
        $p = $this->provider('fallback/model');

        $fromString = $p->parseCompletionResponse([
            'choices' => [['message' => ['content' => 'a']]],
            'model' => 'vendor/routed',
        ], 'q');
        $this->assertSame('OpenRouter vendor/routed', $fromString['model']);

        $fromId = $p->parseCompletionResponse([
            'choices' => [['message' => ['content' => 'b']]],
            'model' => ['id' => 'vendor/from-id'],
        ], 'q');
        $this->assertSame('OpenRouter vendor/from-id', $fromId['model']);
        $this->assertSame('b', $fromId['response']);

        $fallback = $p->parseCompletionResponse([
            'choices' => [['message' => ['content' => 'c']]],
        ], 'q');
        $this->assertSame('OpenRouter fallback/model', $fallback['model']);
    }

    public function testParseNullAndHttpError(): void
    {
        $this->assertNull($this->provider()->parseCompletionResponse(['choices' => []], 'x'));
        $err = $this->provider()->formatHttpError(402, '{"error":{"message":"credits"}}');
        $this->assertSame('OpenRouter (Error)', $err['model']);
        $this->assertStringContainsString('credits', $err['response']);
    }
}
