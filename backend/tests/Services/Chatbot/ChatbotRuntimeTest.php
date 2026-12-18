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
use App\Services\Chatbot\ChatbotRuntime;

/**
 * Static sanitize / truncate / summarize helpers only (no emit / tool loop side effects).
 */
class ChatbotRuntimeTest extends TestCase
{
    public function testTruncateUnderLimitUnchanged(): void
    {
        $this->assertSame('hello', ChatbotRuntime::truncate('hello', 10));
        $this->assertSame('exact', ChatbotRuntime::truncate('exact', 5));
    }

    public function testTruncateAddsEllipsis(): void
    {
        $this->assertSame('hel...', ChatbotRuntime::truncate('hello world', 6));
        $this->assertSame('ab...', ChatbotRuntime::truncate('abcdef', 5));
    }

    public function testSanitizeValueRedactsSensitiveKeys(): void
    {
        $input = [
            'name' => 'ok',
            'password' => 'secret',
            'api_token' => 'tok',
            'SECRET' => 'x',
            'nested' => [
                'credential' => 'c',
                'safe' => 'y',
            ],
            'myKey' => 'k',
        ];
        $out = ChatbotRuntime::sanitizeValue($input);

        $this->assertSame('ok', $out['name']);
        $this->assertSame('[redacted]', $out['password']);
        $this->assertSame('[redacted]', $out['api_token']);
        $this->assertSame('[redacted]', $out['SECRET']);
        $this->assertSame('[redacted]', $out['nested']['credential']);
        $this->assertSame('y', $out['nested']['safe']);
        $this->assertSame('[redacted]', $out['myKey']);
    }

    public function testSanitizeValueTruncatesLongStrings(): void
    {
        $long = str_repeat('a', 600);
        $out = ChatbotRuntime::sanitizeValue($long);
        $this->assertIsString($out);
        $this->assertSame(500, strlen($out));
        $this->assertStringEndsWith('...', $out);
    }

    public function testSanitizeValuePassesScalarsThrough(): void
    {
        $this->assertSame(42, ChatbotRuntime::sanitizeValue(42));
        $this->assertTrue(ChatbotRuntime::sanitizeValue(true));
        $this->assertNull(ChatbotRuntime::sanitizeValue(null));
    }

    public function testSummarizeResultFailureUsesError(): void
    {
        $this->assertSame(
            'boom',
            ChatbotRuntime::summarizeResult(['success' => false, 'error' => 'boom'])
        );
        $this->assertSame(
            'Tool failed.',
            ChatbotRuntime::summarizeResult(['success' => false])
        );
    }

    public function testSummarizeResultPrefersMessage(): void
    {
        $this->assertSame(
            'Done.',
            ChatbotRuntime::summarizeResult([
                'success' => true,
                'data' => ['message' => 'Done.', 'other' => 1],
            ])
        );
    }

    public function testSummarizeResultTruncatesLongMessage(): void
    {
        $msg = str_repeat('m', 300);
        $summary = ChatbotRuntime::summarizeResult([
            'success' => true,
            'data' => ['message' => $msg],
        ]);
        $this->assertSame(240, strlen($summary));
        $this->assertStringEndsWith('...', $summary);
    }

    public function testSummarizeResultUsesNestedSuccessFlag(): void
    {
        $this->assertSame(
            'Tool completed successfully.',
            ChatbotRuntime::summarizeResult(['success' => true, 'data' => ['success' => true]])
        );
        $this->assertSame(
            'Tool returned an unsuccessful result.',
            ChatbotRuntime::summarizeResult(['success' => true, 'data' => ['success' => false]])
        );
    }

    public function testSummarizeResultJsonEncodesArrayData(): void
    {
        $summary = ChatbotRuntime::summarizeResult([
            'success' => true,
            'data' => ['count' => 2, 'token' => 'secret'],
        ]);
        $this->assertStringContainsString('"count":2', $summary);
        $this->assertStringContainsString('[redacted]', $summary);
        $this->assertStringNotContainsString('secret', $summary);
    }

    public function testSummarizeResultStringData(): void
    {
        $this->assertSame('plain', ChatbotRuntime::summarizeResult([
            'success' => true,
            'data' => 'plain',
        ]));
    }
}
