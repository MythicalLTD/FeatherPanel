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
use App\Services\Chatbot\Tools\ToolInterface;
use App\Services\Chatbot\Tools\WebSpaceToolHandler;

/**
 * Pure formatToolResult / execute success-false wrapping for WebSpaceToolHandler.
 */
class WebSpaceToolHandlerFormatTest extends TestCase
{
    public function testFormatFailure(): void
    {
        $text = $this->handler()->formatToolResult('list_files', [
            'success' => false,
            'error' => 'denied',
        ]);
        $this->assertSame('Tool list_files failed: denied', $text);
    }

    public function testFormatStringData(): void
    {
        $this->assertSame('raw', $this->handler()->formatToolResult('x', [
            'success' => true,
            'data' => 'raw',
        ]));
    }

    public function testFormatActionTypeFields(): void
    {
        $text = $this->handler()->formatToolResult('set_waf_mode', [
            'success' => true,
            'data' => [
                'action_type' => 'webspace_set_waf_mode',
                'message' => 'done',
                'uuid_short' => 'abc',
                'mode' => 'block',
                'name' => 'Site',
            ],
        ]);
        $this->assertStringContainsString('Action completed successfully', $text);
        $this->assertStringContainsString('Result: done', $text);
        $this->assertStringContainsString('Uuid Short: abc', $text);
        $this->assertStringContainsString('Mode: block', $text);
    }

    public function testFormatGenericArray(): void
    {
        $text = $this->handler()->formatToolResult('list_backups', [
            'success' => true,
            'data' => ['count' => 2],
        ]);
        $this->assertStringContainsString('"count": 2', $text);
    }

    public function testExecuteWrapsToolLevelFailure(): void
    {
        $stub = new class () implements ToolInterface {
            public function execute(array $params, array $user, array $pageContext = []): mixed
            {
                return ['success' => false, 'error' => 'inner fail'];
            }

            public function getDescription(): string
            {
                return 'd';
            }

            public function getParameters(): array
            {
                return [];
            }
        };

        $handler = $this->handler();
        $prop = (new \ReflectionClass($handler))->getProperty('tools');
        $prop->setValue($handler, ['fail_tool' => $stub]);

        $result = $handler->executeTool('fail_tool', [], []);
        $this->assertFalse($result['success']);
        $this->assertSame('inner fail', $result['error']);
    }

    public function testGetAvailableTools(): void
    {
        $stub = new class () implements ToolInterface {
            public function execute(array $params, array $user, array $pageContext = []): mixed
            {
                return [];
            }

            public function getDescription(): string
            {
                return 'list zones';
            }

            public function getParameters(): array
            {
                return ['uuid_short' => 'id'];
            }
        };

        $handler = $this->handler();
        $prop = (new \ReflectionClass($handler))->getProperty('tools');
        $prop->setValue($handler, ['list_dns_zones' => $stub]);

        $tools = $handler->getAvailableTools();
        $this->assertSame('list_dns_zones', $tools['list_dns_zones']['name']);
        $this->assertSame('list zones', $tools['list_dns_zones']['description']);
    }

    private function handler(): WebSpaceToolHandler
    {
        return (new \ReflectionClass(WebSpaceToolHandler::class))->newInstanceWithoutConstructor();
    }
}
