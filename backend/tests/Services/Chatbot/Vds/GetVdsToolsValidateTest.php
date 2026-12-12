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
use App\Services\Chatbot\Tools\ToolInterface;
use App\Services\Chatbot\Tools\Vds\GetVdsStatusTool;
use App\Services\Chatbot\Tools\Vds\GetVdsBackupsTool;
use App\Services\Chatbot\Tools\Vds\GetVdsDetailsTool;
use App\Services\Chatbot\Tools\Vds\GetVdsSubusersTool;
use App\Services\Chatbot\Tools\Vds\GetVdsActivitiesTool;
use App\Services\Chatbot\Tools\Vds\GetVdsNetworkingTool;

/**
 * Early validation only (missing instance_id) — no gateway / DB.
 */
class GetVdsToolsValidateTest extends TestCase
{
    /**
     * @return list<class-string<ToolInterface>>
     */
    private function classes(): array
    {
        return [
            GetVdsDetailsTool::class,
            GetVdsStatusTool::class,
            GetVdsBackupsTool::class,
            GetVdsActivitiesTool::class,
            GetVdsNetworkingTool::class,
            GetVdsSubusersTool::class,
        ];
    }

    public function testMissingInstanceIdReturnsError(): void
    {
        foreach ($this->classes() as $class) {
            /** @var ToolInterface $tool */
            $tool = (new ReflectionClass($class))->newInstanceWithoutConstructor();
            $result = $tool->execute([], ['uuid' => 'user'], []);
            $this->assertFalse($result['success'], $class);
            $this->assertStringContainsString('Instance ID is required', $result['error'], $class);
        }
    }

    public function testZeroInstanceIdStillRequiresId(): void
    {
        $tool = new GetVdsDetailsTool();
        $result = $tool->execute(['instance_id' => 0], ['uuid' => 'user'], []);
        $this->assertFalse($result['success']);
        $this->assertStringContainsString('Instance ID is required', $result['error']);
    }
}
