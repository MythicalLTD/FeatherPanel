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
use App\Services\Chatbot\Providers\GrokProvider;

/**
 * Pure message format / response parse for Grok (no HTTP).
 */
final class GrokProviderFormatTest extends TestCase
{
    private function provider(string $model = 'grok-2'): GrokProvider
    {
        $p = (new ReflectionClass(GrokProvider::class))->newInstanceWithoutConstructor();
        $ref = new ReflectionClass($p);
        foreach (['model' => $model, 'temperature' => 0.7, 'maxTokens' => 2048] as $name => $value) {
            $prop = $ref->getProperty($name);
            $prop->setValue($p, $value);
        }

        return $p;
    }

    public function testBuildMessagesAndPayloadDisableStream(): void
    {
        $p = $this->provider();
        $messages = $p->buildMessages('ping', [['role' => 'assistant', 'content' => 'pong']], 'rules');
        $this->assertSame('system', $messages[0]['role']);
        $this->assertSame('assistant', $messages[1]['role']);
        $this->assertSame('user', $messages[2]['role']);

        $payload = $p->buildPayload('ping', [], '');
        $this->assertFalse($payload['stream']);
        $this->assertSame('grok-2', $payload['model']);
        $this->assertArrayNotHasKey('system', $payload);
    }

    public function testHistoryWindowKeepsLastTenTurns(): void
    {
        $history = [];
        for ($i = 0; $i < 12; ++$i) {
            $history[] = ['role' => $i % 2 === 0 ? 'user' : 'assistant', 'content' => "t{$i}"];
        }
        $messages = $this->provider()->buildMessages('now', $history, '');
        $this->assertCount(11, $messages);
        $this->assertSame('t2', $messages[0]['content']);
        $this->assertSame('now', $messages[10]['content']);
    }

    public function testParseCompletionAndHttpError(): void
    {
        $ok = $this->provider('grok-beta')->parseCompletionResponse([
            'choices' => [['message' => ['content' => 'ok']]],
            'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2],
        ], 'q');
        $this->assertSame('ok', $ok['response']);
        $this->assertSame('Grok grok-beta', $ok['model']);

        $this->assertNull($this->provider()->parseCompletionResponse(['choices' => [['message' => []]]], 'q'));

        $err = $this->provider()->formatHttpError(500, '{"error":{"message":"boom"}}');
        $this->assertSame('Grok (Error)', $err['model']);
        $this->assertStringContainsString('boom', $err['response']);
    }
}
