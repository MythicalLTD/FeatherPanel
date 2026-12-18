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

use PHPUnit\Framework\TestCase;
use App\Services\Chatbot\Tools\ServerPowerActionTool;

/**
 * Pure schema + argument validation before Wings/DB server resolution.
 */
final class ServerPowerActionToolTest extends TestCase
{
    public function testDescriptionAndParameters(): void
    {
        $tool = (new \ReflectionClass(ServerPowerActionTool::class))->newInstanceWithoutConstructor();
        $this->assertStringContainsStringIgnoringCase('power', $tool->getDescription());
        $this->assertSame(
            ['server_uuid', 'server_name', 'action'],
            array_keys($tool->getParameters())
        );
    }

    public function testMissingActionFailsWithoutServerLookup(): void
    {
        $tool = (new \ReflectionClass(ServerPowerActionTool::class))->newInstanceWithoutConstructor();
        $result = $tool->execute([], ['id' => 1, 'uuid' => 'x'], []);
        $this->assertFalse($result['success']);
        $this->assertStringContainsString('Action is required', $result['error']);
        $this->assertSame('server_power', $result['action_type']);
    }

    public function testInvalidActionFailsWithoutServerLookup(): void
    {
        $tool = (new \ReflectionClass(ServerPowerActionTool::class))->newInstanceWithoutConstructor();
        $result = $tool->execute(['action' => 'hibernate'], ['id' => 1, 'uuid' => 'x'], []);
        $this->assertFalse($result['success']);
        $this->assertStringContainsString('Invalid action', $result['error']);
    }
}
