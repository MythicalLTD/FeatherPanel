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

namespace App\Tests\Services\Chatbot\Vds;

use ReflectionClass;
use PHPUnit\Framework\TestCase;
use App\Services\Chatbot\Tools\Vds\VdsPowerActionTool;

/**
 * Pure validation paths for VdsPowerActionTool (before gateway).
 */
class VdsPowerActionToolValidateTest extends TestCase
{
    private function tool(): VdsPowerActionTool
    {
        return (new ReflectionClass(VdsPowerActionTool::class))->newInstanceWithoutConstructor();
    }

    public function testMissingAction(): void
    {
        $r = $this->tool()->execute([], ['uuid' => 'u'], []);
        $this->assertFalse($r['success']);
        $this->assertStringContainsString('Action is required', $r['error']);
    }

    public function testInvalidAction(): void
    {
        $r = $this->tool()->execute(['action' => 'suspend'], ['uuid' => 'u'], []);
        $this->assertFalse($r['success']);
        $this->assertStringContainsString("Invalid action 'suspend'", $r['error']);
    }

    public function testValidActionMissingInstanceId(): void
    {
        $r = $this->tool()->execute(['action' => 'start'], ['uuid' => 'u'], []);
        $this->assertFalse($r['success']);
        $this->assertStringContainsString('Instance ID is required', $r['error']);
    }

    public function testSchema(): void
    {
        $tool = $this->tool();
        $this->assertStringContainsString('power', strtolower($tool->getDescription()));
        $this->assertArrayHasKey('action', $tool->getParameters());
    }
}
