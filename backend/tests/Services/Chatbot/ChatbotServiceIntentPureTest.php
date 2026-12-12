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
use App\Services\Chatbot\ChatbotService;

/**
 * Pure private intent / mode / log-gate helpers on ChatbotService (no App boot / providers).
 */
class ChatbotServiceIntentPureTest extends TestCase
{
    private ChatbotService $svc;

    protected function setUp(): void
    {
        $this->svc = (new ReflectionClass(ChatbotService::class))->newInstanceWithoutConstructor();
    }

    private function invoke(string $method, mixed ...$args): mixed
    {
        $m = new ReflectionMethod(ChatbotService::class, $method);

        return $m->invoke($this->svc, ...$args);
    }

    public function testDetectRequiredToolCreateDeleteUpdate(): void
    {
        $this->assertSame('create_database', $this->invoke('detectRequiredTool', 'Please create a new database', []));
        $this->assertSame('delete_database', $this->invoke('detectRequiredTool', 'drop the database named logs', []));
        $this->assertSame('update_database', $this->invoke('detectRequiredTool', 'change this database password', []));
        $this->assertNull($this->invoke('detectRequiredTool', 'what is the server status?', []));
    }

    public function testDetectRequiredToolUsesRecentDatabaseHistoryForPronouns(): void
    {
        $history = [
            ['role' => 'user', 'content' => 'show my databases'],
            ['role' => 'assistant', 'content' => 'Here are database_credentials'],
        ];
        $this->assertSame('delete_database', $this->invoke('detectRequiredTool', 'please delete it', $history));
        $this->assertSame('create_database', $this->invoke('detectRequiredTool', 'create one like that', $history));
        $this->assertSame('update_database', $this->invoke('detectRequiredTool', 'update that one', $history));
        $this->assertNull($this->invoke('detectRequiredTool', 'please delete it', []));
    }

    public function testShouldIncludeLogsAndIsDashboardMode(): void
    {
        $this->assertTrue($this->invoke('shouldIncludeLogs', 'Why did the console crash with an error?'));
        $this->assertTrue($this->invoke('shouldIncludeLogs', "server won't start"));
        $this->assertFalse($this->invoke('shouldIncludeLogs', 'create a backup please'));

        $this->assertTrue($this->invoke('isDashboardMode', ['mode' => 'dashboard', 'route' => '/dashboard']));
        $this->assertTrue($this->invoke('isDashboardMode', ['mode' => 'dashboard', 'page' => '/dashboard/knowledgebase/foo']));
        $this->assertFalse($this->invoke('isDashboardMode', ['mode' => 'dashboard', 'route' => '/server/abc']));
        $this->assertFalse($this->invoke('isDashboardMode', ['mode' => 'server', 'route' => '/dashboard']));
    }

    public function testDetectAllowedSingleExecutionToolsAndDuplicates(): void
    {
        $this->assertSame(
            ['create_database'],
            $this->invoke('detectAllowedSingleExecutionTools', 'create a database', [])
        );
        $this->assertSame(
            ['delete_backup'],
            $this->invoke('detectAllowedSingleExecutionTools', 'delete this backup', [])
        );
        $this->assertSame(
            ['create_schedule', 'create_task'],
            $this->invoke('detectAllowedSingleExecutionTools', 'add a new schedule', [])
        );
        $this->assertSame(
            [],
            $this->invoke('detectAllowedSingleExecutionTools', 'show status', [])
        );

        $this->assertTrue($this->invoke('isSingleExecutionTool', 'create_database'));
        $this->assertFalse($this->invoke('isSingleExecutionTool', 'get_server_status'));
        $this->assertTrue($this->invoke(
            'shouldSkipDuplicateToolCall',
            ['tool' => 'create_backup'],
            ['create_backup' => true]
        ));
        $this->assertFalse($this->invoke(
            'isToolAllowedForLatestIntent',
            ['tool' => 'delete_database'],
            ['create_database']
        ));
        $this->assertTrue($this->invoke(
            'isToolAllowedForLatestIntent',
            ['tool' => 'get_server_status'],
            ['create_database']
        ));
    }
}
