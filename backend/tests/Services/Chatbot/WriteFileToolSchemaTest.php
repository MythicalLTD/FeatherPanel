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

use ReflectionClass;
use PHPUnit\Framework\TestCase;
use App\Services\Chatbot\Tools\WriteFileTool;
use App\Services\Chatbot\Tools\ToolInterface;

/**
 * Schema-only coverage for WriteFileTool (no Wings / DB).
 */
class WriteFileToolSchemaTest extends TestCase
{
    private function tool(): WriteFileTool
    {
        return (new ReflectionClass(WriteFileTool::class))->newInstanceWithoutConstructor();
    }

    public function testImplementsToolInterface(): void
    {
        $this->assertInstanceOf(ToolInterface::class, $this->tool());
    }

    public function testDescriptionMentionsWrite(): void
    {
        $desc = $this->tool()->getDescription();
        $this->assertStringContainsString('Write', $desc);
        $this->assertStringContainsString('file', strtolower($desc));
    }

    public function testParametersIncludePathAndContent(): void
    {
        $params = $this->tool()->getParameters();
        $this->assertArrayHasKey('path', $params);
        $this->assertArrayHasKey('content', $params);
        $this->assertArrayHasKey('server_uuid', $params);
        $this->assertArrayHasKey('server_name', $params);
        $this->assertStringContainsString('required', strtolower($params['path']));
        $this->assertStringContainsString('required', strtolower($params['content']));
    }
}
