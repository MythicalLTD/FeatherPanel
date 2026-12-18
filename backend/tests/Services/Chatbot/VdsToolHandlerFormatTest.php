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
use App\Services\Chatbot\Tools\VdsToolHandler;

/**
 * Pure formatToolResult / getAvailableTools coverage for VdsToolHandler.
 */
class VdsToolHandlerFormatTest extends TestCase
{
    public function testFormatFailure(): void
    {
        $text = $this->handler()->formatToolResult('get_vds_status', [
            'success' => false,
            'error' => 'boom',
        ]);
        $this->assertStringContainsString('failed', $text);
        $this->assertStringContainsString('boom', $text);
    }

    public function testFormatStringData(): void
    {
        $this->assertSame('plain', $this->handler()->formatToolResult('x', [
            'success' => true,
            'data' => 'plain',
        ]));
    }

    public function testFormatVdsPowerAction(): void
    {
        $text = $this->handler()->formatToolResult('vds_power_action', [
            'success' => true,
            'data' => [
                'action_type' => 'vds_power',
                'message' => 'ok',
                'action_past' => 'started',
                'hostname' => 'vm1',
                'instance_id' => 9,
                'task_id' => 'T1',
            ],
        ]);
        $this->assertStringContainsString('started', $text);
        $this->assertStringContainsString('vm1', $text);
        $this->assertStringContainsString('async runner', $text);
    }

    public function testFormatVdsCreateBackup(): void
    {
        $text = $this->handler()->formatToolResult('create_vds_backup', [
            'success' => true,
            'data' => [
                'action_type' => 'vds_create_backup',
                'hostname' => 'box',
                'instance_id' => 2,
                'backup_id' => 'B9',
                'storage' => 'local',
            ],
        ]);
        $this->assertStringContainsString('Backup has been started', $text);
        $this->assertStringContainsString('local', $text);
    }

    public function testFormatVdsDeleteAndRestoreBackup(): void
    {
        $h = $this->handler();
        $delete = $h->formatToolResult('delete_vds_backup', [
            'success' => true,
            'data' => [
                'action_type' => 'vds_delete_backup',
                'hostname' => 'h',
                'volid' => 'v',
                'storage' => 's',
                'message' => 'note',
            ],
        ]);
        $this->assertStringContainsString('frontend', $delete);

        $restore = $h->formatToolResult('restore_vds_backup', [
            'success' => true,
            'data' => [
                'action_type' => 'vds_restore_backup',
                'hostname' => 'h',
                'volid' => 'v',
                'storage' => 's',
            ],
        ]);
        $this->assertStringContainsString('restore will be executed', $restore);
    }

    public function testFormatGenericArrayAndUnknownActionType(): void
    {
        $h = $this->handler();
        $generic = $h->formatToolResult('get_vds_details', [
            'success' => true,
            'data' => ['a' => 1],
        ]);
        $this->assertStringContainsString('"a": 1', $generic);

        $unknown = $h->formatToolResult('x', [
            'success' => true,
            'data' => ['action_type' => 'other', 'x' => 1],
        ]);
        $this->assertStringContainsString('"x": 1', $unknown);
    }

    public function testGetAvailableToolsFromInjectedRegistry(): void
    {
        $stub = new class () implements ToolInterface {
            public function execute(array $params, array $user, array $pageContext = []): mixed
            {
                return 'ok';
            }

            public function getDescription(): string
            {
                return 'stub tool';
            }

            public function getParameters(): array
            {
                return ['instance_id' => 'id'];
            }
        };

        $handler = $this->handler();
        $prop = (new \ReflectionClass($handler))->getProperty('tools');
        $prop->setValue($handler, ['stub_tool' => $stub]);

        $tools = $handler->getAvailableTools();
        $this->assertArrayHasKey('stub_tool', $tools);
        $this->assertSame('stub tool', $tools['stub_tool']['description']);
        $this->assertSame(['instance_id' => 'id'], $tools['stub_tool']['parameters']);

        $exec = $handler->executeTool('stub_tool', [], []);
        $this->assertTrue($exec['success']);
        $this->assertSame('ok', $exec['data']);
    }

    private function handler(): VdsToolHandler
    {
        return (new \ReflectionClass(VdsToolHandler::class))->newInstanceWithoutConstructor();
    }
}
