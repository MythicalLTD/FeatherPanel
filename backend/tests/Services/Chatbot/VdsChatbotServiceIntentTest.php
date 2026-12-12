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

use ReflectionMethod;
use ReflectionClass;
use PHPUnit\Framework\TestCase;
use App\Services\Chatbot\VdsChatbotService;
use App\Services\Chatbot\Tools\ToolInterface;
use App\Services\Chatbot\Tools\VdsToolHandler;

/**
 * Pure private intent / single-execution helpers on VdsChatbotService.
 */
class VdsChatbotServiceIntentTest extends TestCase
{
    private VdsChatbotService $svc;

    protected function setUp(): void
    {
        $this->svc = (new ReflectionClass(VdsChatbotService::class))->newInstanceWithoutConstructor();
    }

    private function invoke(string $method, mixed ...$args): mixed
    {
        $m = new ReflectionMethod(VdsChatbotService::class, $method);

        return $m->invoke($this->svc, ...$args);
    }

    public function testIsSingleExecutionTool(): void
    {
        $this->assertTrue($this->invoke('isSingleExecutionTool', 'vds_power_action'));
        $this->assertTrue($this->invoke('isSingleExecutionTool', 'create_vds_backup'));
        $this->assertTrue($this->invoke('isSingleExecutionTool', 'delete_vds_backup'));
        $this->assertTrue($this->invoke('isSingleExecutionTool', 'restore_vds_backup'));
        $this->assertFalse($this->invoke('isSingleExecutionTool', 'get_vds_status'));
    }

    public function testDetectAllowedSingleExecutionToolsPower(): void
    {
        $this->assertSame(
            ['vds_power_action'],
            $this->invoke('detectAllowedSingleExecutionTools', 'Please restart the VDS', [])
        );
    }

    public function testDetectAllowedSingleExecutionToolsBackupCreate(): void
    {
        $this->assertSame(
            ['create_vds_backup'],
            $this->invoke('detectAllowedSingleExecutionTools', 'create a new backup now', [])
        );
    }

    public function testDetectAllowedSingleExecutionToolsBackupDelete(): void
    {
        $this->assertSame(
            ['delete_vds_backup'],
            $this->invoke('detectAllowedSingleExecutionTools', 'delete this backup', [])
        );
    }

    public function testDetectAllowedSingleExecutionToolsBackupRestore(): void
    {
        $this->assertSame(
            ['restore_vds_backup'],
            $this->invoke('detectAllowedSingleExecutionTools', 'restore from backup', [])
        );
    }

    public function testDetectAllowedEmptyWhenNoIntent(): void
    {
        $this->assertSame(
            [],
            $this->invoke('detectAllowedSingleExecutionTools', 'what is the status?', [])
        );
    }

    public function testShouldSkipDuplicateToolCall(): void
    {
        $this->assertTrue($this->invoke(
            'shouldSkipDuplicateToolCall',
            ['tool' => 'vds_power_action'],
            ['vds_power_action' => true]
        ));
        $this->assertFalse($this->invoke(
            'shouldSkipDuplicateToolCall',
            ['tool' => 'get_vds_status'],
            ['vds_power_action' => true]
        ));
    }

    public function testIsToolAllowedForLatestIntent(): void
    {
        $this->assertTrue($this->invoke(
            'isToolAllowedForLatestIntent',
            ['tool' => 'get_vds_status'],
            ['vds_power_action']
        ));
        $this->assertTrue($this->invoke(
            'isToolAllowedForLatestIntent',
            ['tool' => 'vds_power_action'],
            ['vds_power_action']
        ));
        $this->assertFalse($this->invoke(
            'isToolAllowedForLatestIntent',
            ['tool' => 'create_vds_backup'],
            ['vds_power_action']
        ));
        $this->assertTrue($this->invoke(
            'isToolAllowedForLatestIntent',
            ['tool' => 'create_vds_backup'],
            []
        ));
    }

    public function testFormatToolsForPrompt(): void
    {
        $stub = new class implements ToolInterface {
            public function execute(array $params, array $user, array $pageContext = []): mixed
            {
                return null;
            }

            public function getDescription(): string
            {
                return 'd';
            }

            public function getParameters(): array
            {
                return ['instance_id' => 'VDS id'];
            }
        };
        $handler = (new ReflectionClass(VdsToolHandler::class))->newInstanceWithoutConstructor();
        $prop = (new ReflectionClass($handler))->getProperty('tools');
        $prop->setValue($handler, ['get_vds_status' => $stub]);

        $text = $this->invoke('formatToolsForPrompt', $handler);
        $this->assertStringContainsString('get_vds_status(instance_id: VDS id)', $text);
        $this->assertStringContainsString('TOOL_CALL: tool_name', $text);
        $this->assertStringContainsString('navigate vds', $text);
    }

    public function testBuildMalformedToolCorrection(): void
    {
        $handler = (new ReflectionClass(VdsToolHandler::class))->newInstanceWithoutConstructor();
        $prop = (new ReflectionClass($handler))->getProperty('tools');
        $prop->setValue($handler, ['get_vds_status' => new class implements ToolInterface {
            public function execute(array $params, array $user, array $pageContext = []): mixed
            {
                return null;
            }

            public function getDescription(): string
            {
                return 'd';
            }

            public function getParameters(): array
            {
                return [];
            }
        }]);

        $text = $this->invoke('buildMalformedToolCorrection', $handler);
        $this->assertStringContainsString('get_vds_status', $text);
        $this->assertStringContainsString('invalid TOOL_CALL', $text);
    }
}
