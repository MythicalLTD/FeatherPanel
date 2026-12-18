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

namespace App\Tests\Services\Chatbot\WebSpace;

use PHPUnit\Framework\TestCase;
use App\Services\Chatbot\Tools\WebSpace\RenewSslTool;
use App\Services\Chatbot\Tools\WebSpace\SetWafModeTool;
use App\Services\Chatbot\Tools\WebSpace\TriggerDeployTool;
use App\Services\Chatbot\Tools\WebSpace\CreateWebSpaceBackupTool;

/**
 * Early validation for mutating WebSpace tools (access / required fields).
 */
class WebSpaceWriteToolsValidateTest extends TestCase
{
    public function testCreateBackupUnauthenticated(): void
    {
        $r = (new CreateWebSpaceBackupTool())->execute([], [], []);
        $this->assertFalse($r['success']);
        $this->assertSame('User not authenticated.', $r['error']);
    }

    public function testTriggerDeployMissingUuid(): void
    {
        $r = (new TriggerDeployTool())->execute(
            ['schedule_id' => 1],
            ['uuid' => 'user-1'],
            []
        );
        $this->assertFalse($r['success']);
        $this->assertStringContainsString('uuid_short is required', $r['error']);
    }

    public function testRenewSslMissingUuid(): void
    {
        $r = (new RenewSslTool())->execute([], ['uuid' => 'user-1'], []);
        $this->assertFalse($r['success']);
        $this->assertStringContainsString('uuid_short is required', $r['error']);
    }

    public function testSetWafModeMissingUuid(): void
    {
        $r = (new SetWafModeTool())->execute(
            ['mode' => 'block'],
            ['uuid' => 'user-1'],
            []
        );
        $this->assertFalse($r['success']);
        $this->assertStringContainsString('uuid_short is required', $r['error']);
    }

    public function testWriteToolSchemasMentionMutations(): void
    {
        $this->assertStringContainsString('backup', strtolower((new CreateWebSpaceBackupTool())->getDescription()));
        $this->assertStringContainsString('schedule', strtolower((new TriggerDeployTool())->getDescription()));
        $this->assertStringContainsString('ssl', strtolower((new RenewSslTool())->getDescription()));
        $this->assertStringContainsString('waf', strtolower((new SetWafModeTool())->getDescription()));
        $this->assertArrayHasKey('mode', (new SetWafModeTool())->getParameters());
    }
}
