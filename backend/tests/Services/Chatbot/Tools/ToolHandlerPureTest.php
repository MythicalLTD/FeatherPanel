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

namespace App\Tests\Services\Chatbot\Tools;

use ReflectionClass;
use PHPUnit\Framework\TestCase;
use App\Services\Chatbot\Tools\ToolHandler;
use App\Services\Chatbot\Tools\ToolInterface;

/**
 * Pure ToolHandler routing/parsing/formatting without registering live tools.
 */
final class ToolHandlerPureTest extends TestCase
{
    private function handler(): ToolHandler
    {
        return (new ReflectionClass(ToolHandler::class))->newInstanceWithoutConstructor();
    }

    public function testParseToolCallsExtractsNameAndParams(): void
    {
        $h = $this->handler();
        $calls = $h->parseToolCalls('Sure. TOOL_CALL: get_server_status {"server_uuid":"abc-123"} done.');
        $this->assertCount(1, $calls);
        $this->assertSame('get_server_status', $calls[0]['tool']);
        $this->assertSame(['server_uuid' => 'abc-123'], $calls[0]['params']);
    }

    public function testParseToolCallsNestedJson(): void
    {
        $h = $this->handler();
        $calls = $h->parseToolCalls('TOOL_CALL: create_schedule {"name":"n","tasks":[{"action":"command"}]}');
        $this->assertCount(1, $calls);
        $this->assertSame('create_schedule', $calls[0]['tool']);
        $this->assertSame('command', $calls[0]['params']['tasks'][0]['action']);
    }

    public function testRemoveToolCalls(): void
    {
        $h = $this->handler();
        $out = $h->removeToolCalls("Hello TOOL_CALL: get_files {\"path\":\"/\"} world");
        $this->assertStringNotContainsString('TOOL_CALL:', $out);
        $this->assertStringContainsString('Hello', $out);
        $this->assertStringContainsString('world', $out);
    }

    public function testHasMalformedToolCall(): void
    {
        $h = $this->handler();
        $this->assertFalse($h->hasMalformedToolCall('no tools'));
        $this->assertFalse($h->hasMalformedToolCall('TOOL_CALL: get_server_status {"a":1}'));
        $this->assertTrue($h->hasMalformedToolCall('TOOL_CALL: broken without braces'));
    }

    public function testExecuteUnknownTool(): void
    {
        $h = $this->handler();
        $ref = new ReflectionClass($h);
        $prop = $ref->getProperty('tools');
        $prop->setValue($h, []);

        $result = $h->executeTool('nope', [], ['id' => 1], []);
        $this->assertFalse($result['success']);
        $this->assertStringContainsString('Unknown tool', $result['error']);
    }

    public function testGetAvailableToolsReflectsInjectedMap(): void
    {
        $stub = new class implements ToolInterface {
            public function execute(array $params, array $user, array $pageContext = []): mixed
            {
                return null;
            }

            public function getDescription(): string
            {
                return 'stub tool';
            }

            public function getParameters(): array
            {
                return ['x' => 'X param'];
            }
        };

        $h = $this->handler();
        $ref = new ReflectionClass($h);
        $prop = $ref->getProperty('tools');
        $prop->setValue($h, ['stub_tool' => $stub]);

        $available = $h->getAvailableTools();
        $this->assertArrayHasKey('stub_tool', $available);
        $this->assertSame('stub_tool', $available['stub_tool']['name']);
        $this->assertSame('stub tool', $available['stub_tool']['description']);
        $this->assertSame(['x' => 'X param'], $available['stub_tool']['parameters']);
    }

    public function testFormatToolResultFailureAndSuccess(): void
    {
        $h = $this->handler();
        $fail = $h->formatToolResult('t', ['success' => false, 'error' => 'boom']);
        $this->assertStringContainsString('failed', $fail);
        $this->assertStringContainsString('boom', $fail);

        $ok = $h->formatToolResult('t', [
            'success' => true,
            'data' => [
                'action_type' => 'server_power',
                'message' => 'Started',
                'action_past' => 'started',
                'server_name' => 'demo',
            ],
        ]);
        $this->assertStringContainsString('Started', $ok);
        $this->assertStringContainsString('demo', $ok);
    }

    public function testFormatCreatedDatabaseSpecialCase(): void
    {
        $h = $this->handler();
        $text = $h->formatToolResult('create_database', [
            'success' => true,
            'data' => [
                'success' => true,
                'database_name' => 'db1',
                'username' => 'u1',
                'password' => 'p1',
                'database_host' => '127.0.0.1',
                'database_port' => 3306,
            ],
        ]);
        $this->assertStringContainsString('Database Name: db1', $text);
        $this->assertStringContainsString('Password: p1', $text);
    }
}