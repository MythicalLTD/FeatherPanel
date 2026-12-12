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
use App\Services\Chatbot\Tools\VdsToolHandler;

/**
 * Pure parse / strip / malformed helpers on VdsToolHandler (no App constructor).
 */
class VdsToolHandlerParseTest extends TestCase
{
    private function handler(): VdsToolHandler
    {
        return (new \ReflectionClass(VdsToolHandler::class))->newInstanceWithoutConstructor();
    }

    public function testParseSingleToolCall(): void
    {
        $calls = $this->handler()->parseToolCalls('Sure. TOOL_CALL: get_vds_status {"instance_id": 42}');
        $this->assertCount(1, $calls);
        $this->assertSame('get_vds_status', $calls[0]['tool']);
        $this->assertSame(['instance_id' => 42], $calls[0]['params']);
    }

    public function testParseNestedJsonObject(): void
    {
        $calls = $this->handler()->parseToolCalls(
            'TOOL_CALL: create_vds_backup {"instance_id": 1, "meta": {"a": true}}'
        );
        $this->assertCount(1, $calls);
        $this->assertTrue($calls[0]['params']['meta']['a']);
    }

    public function testParseMultipleToolCalls(): void
    {
        $text = "TOOL_CALL: get_vds_details {\"instance_id\": 1}\nTOOL_CALL: get_vds_status {\"instance_id\": 1}";
        $calls = $this->handler()->parseToolCalls($text);
        $this->assertCount(2, $calls);
        $this->assertSame('get_vds_details', $calls[0]['tool']);
        $this->assertSame('get_vds_status', $calls[1]['tool']);
    }

    public function testParseEmptyResponse(): void
    {
        $this->assertSame([], $this->handler()->parseToolCalls('No tools here.'));
    }

    public function testRemoveToolCallsLeavesProse(): void
    {
        $out = $this->handler()->removeToolCalls("Hello\nTOOL_CALL: get_vds_status {\"instance_id\":1}\nWorld");
        $this->assertStringContainsString('Hello', $out);
        $this->assertStringContainsString('World', $out);
        $this->assertStringNotContainsString('TOOL_CALL', $out);
    }

    public function testHasMalformedToolCall(): void
    {
        $h = $this->handler();
        $this->assertFalse($h->hasMalformedToolCall('normal answer'));
        $this->assertFalse($h->hasMalformedToolCall('TOOL_CALL: get_vds_status {"instance_id":1}'));
        $this->assertTrue($h->hasMalformedToolCall('TOOL_CALL: navigate somewhere'));
    }

    public function testExecuteUnknownTool(): void
    {
        $result = $this->handler()->executeTool('not_a_real_tool', [], ['uuid' => 'u']);
        $this->assertFalse($result['success']);
        $this->assertNull($result['data']);
        $this->assertStringContainsString('Unknown VDS tool', $result['error']);
    }
}
