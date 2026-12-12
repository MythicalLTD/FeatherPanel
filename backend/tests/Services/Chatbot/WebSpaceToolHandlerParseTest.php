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
use App\Services\Chatbot\Tools\WebSpaceToolHandler;

/**
 * Pure parse / strip / malformed helpers on WebSpaceToolHandler (no App constructor).
 */
class WebSpaceToolHandlerParseTest extends TestCase
{
    private function handler(): WebSpaceToolHandler
    {
        return (new \ReflectionClass(WebSpaceToolHandler::class))->newInstanceWithoutConstructor();
    }

    public function testParseSingleToolCall(): void
    {
        $calls = $this->handler()->parseToolCalls('TOOL_CALL: get_webspace_status {"uuid_short": "abc123"}');
        $this->assertCount(1, $calls);
        $this->assertSame('get_webspace_status', $calls[0]['tool']);
        $this->assertSame(['uuid_short' => 'abc123'], $calls[0]['params']);
    }

    public function testParseMultipleToolCalls(): void
    {
        $text = "TOOL_CALL: list_dns_zones {\"uuid_short\":\"a\"}\nTOOL_CALL: list_backups {\"uuid_short\":\"a\"}";
        $calls = $this->handler()->parseToolCalls($text);
        $this->assertCount(2, $calls);
        $this->assertSame('list_dns_zones', $calls[0]['tool']);
        $this->assertSame('list_backups', $calls[1]['tool']);
    }

    public function testParseEmpty(): void
    {
        $this->assertSame([], $this->handler()->parseToolCalls('Just text.'));
    }

    public function testRemoveToolCalls(): void
    {
        $out = $this->handler()->removeToolCalls("Hi TOOL_CALL: renew_ssl {\"uuid_short\":\"x\"} Bye");
        $this->assertStringContainsString('Hi', $out);
        $this->assertStringContainsString('Bye', $out);
        $this->assertStringNotContainsString('TOOL_CALL', $out);
    }

    public function testHasMalformedToolCall(): void
    {
        $h = $this->handler();
        $this->assertFalse($h->hasMalformedToolCall('ok'));
        $this->assertTrue($h->hasMalformedToolCall('TOOL_CALL: broken without braces'));
        $this->assertFalse($h->hasMalformedToolCall('TOOL_CALL: set_waf_mode {"mode":"off"}'));
    }

    public function testExecuteUnknownTool(): void
    {
        $result = $this->handler()->executeTool('missing_tool', [], []);
        $this->assertFalse($result['success']);
        $this->assertStringContainsString('Unknown WebSpace tool', $result['error']);
    }
}
