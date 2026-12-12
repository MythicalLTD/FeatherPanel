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
 * Pure outcome-summary / correction helpers on ChatbotService.
 */
class ChatbotServiceOutcomePureTest extends TestCase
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

    public function testShouldGuaranteeToolOutcome(): void
    {
        $this->assertTrue($this->invoke('shouldGuaranteeToolOutcome', 'anything', ['success' => false]));
        $this->assertTrue($this->invoke('shouldGuaranteeToolOutcome', 'create_database', [
            'success' => true,
            'data' => ['success' => true],
        ]));
        $this->assertTrue($this->invoke('shouldGuaranteeToolOutcome', 'create_backup', [
            'success' => true,
            'data' => ['action_type' => 'backup'],
        ]));
        $this->assertFalse($this->invoke('shouldGuaranteeToolOutcome', 'get_server_status', [
            'success' => true,
            'data' => ['state' => 'running'],
        ]));
    }

    public function testAppendMissingToolOutcomesPrefersDatabaseCredentials(): void
    {
        $summary = "Database Name: app_db\nUsername: u1\nPassword: s3cret\nHost: 127.0.0.1";
        $this->assertTrue($this->invoke('summaryContainsDatabaseCredentials', $summary));

        $out = $this->invoke('appendMissingToolOutcomes', 'Done.', [
            ['summary' => $summary],
        ]);
        $this->assertStringContainsString('actual credentials returned by the tool', $out);
        $this->assertStringContainsString('app_db', $out);

        $covered = $this->invoke('appendMissingToolOutcomes', 'Created app_db for you', [
            ['summary' => $summary],
        ]);
        $this->assertSame('Created app_db for you', $covered);
    }

    public function testBuildRequiredToolCorrectionMentionsToolAndHistory(): void
    {
        $text = $this->invoke(
            'buildRequiredToolCorrection',
            'delete_database',
            [['role' => 'user', 'content' => 'remove hide and seek']],
            ['route' => '/server/abc/databases']
        );
        $this->assertStringContainsString('delete_database', $text);
        $this->assertStringContainsString('TOOL_CALL: delete_database', $text);
        $this->assertStringContainsString('hide and seek', $text);
        $this->assertStringContainsString('/server/abc/databases', $text);
    }
}
