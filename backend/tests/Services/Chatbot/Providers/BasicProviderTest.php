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

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Services\Chatbot\Providers\BasicProvider;

/**
 * Keyword message-format paths (no HTTP).
 */
final class BasicProviderTest extends TestCase
{
    private BasicProvider $provider;

    protected function setUp(): void
    {
        $this->provider = new BasicProvider();
    }

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function keywordCases(): iterable
    {
        yield 'hello' => ['hello there', 'assistant'];
        yield 'hi' => ['Hi!', 'assistant'];
        yield 'help' => ['need help please', 'Server management'];
        yield 'server' => ['my server is down', 'server-related'];
        yield 'thanks' => ['thank you', 'welcome'];
        yield 'demo' => ['please explain demo wipe schedule?', 'demo'];
        yield 'fallback' => ['xyzzy unrelated', 'basic assistant'];
    }

    #[DataProvider('keywordCases')]
    public function testProcessMessageKeywords(string $message, string $needle): void
    {
        $result = $this->provider->processMessage($message, [], '');
        $this->assertArrayHasKey('response', $result);
        $this->assertArrayHasKey('model', $result);
        $this->assertArrayHasKey('usage', $result);
        $this->assertSame('FeatherPanel AI', $result['model']);
        $this->assertStringContainsStringIgnoringCase($needle, $result['response']);
        $this->assertArrayHasKey('total_tokens', $result['usage']);
    }

    public function testHistoryAndSystemPromptIgnoredButAccepted(): void
    {
        $result = $this->provider->processMessage(
            'hello',
            [['role' => 'user', 'content' => 'prior']],
            'You are a test system prompt'
        );
        $this->assertStringContainsStringIgnoringCase('hello', strtolower($result['response']) !== 'hello' ? $result['response'] : 'Hello');
        $this->assertStringContainsString('Hello', $result['response']);
    }
}
