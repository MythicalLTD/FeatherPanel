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
use App\Services\Chatbot\Tools\Vds\VdsPowerActionTool;
use App\Services\Chatbot\Tools\Vds\CreateVdsBackupTool;
use App\Services\Chatbot\Tools\Vds\DeleteVdsBackupTool;
use App\Services\Chatbot\Tools\Vds\GetVdsActivitiesTool;
use App\Services\Chatbot\Tools\Vds\GetVdsNetworkingTool;
use App\Services\Chatbot\Tools\Vds\RestoreVdsBackupTool;

/**
 * Schema / description / parameters only for all VDS chatbot tools.
 */
class VdsToolsSchemaTest extends TestCase
{
    /**
     * @return list<class-string<ToolInterface>>
     */
    private function classes(): array
    {
        return [
            GetVdsDetailsTool::class,
            GetVdsStatusTool::class,
            VdsPowerActionTool::class,
            GetVdsBackupsTool::class,
            GetVdsActivitiesTool::class,
            CreateVdsBackupTool::class,
            DeleteVdsBackupTool::class,
            RestoreVdsBackupTool::class,
            GetVdsNetworkingTool::class,
            GetVdsSubusersTool::class,
        ];
    }

    private function make(string $class): ToolInterface
    {
        return (new ReflectionClass($class))->newInstanceWithoutConstructor();
    }

    public function testAllToolsImplementInterfaceAndHaveNonEmptySchema(): void
    {
        foreach ($this->classes() as $class) {
            $tool = $this->make($class);
            $this->assertInstanceOf(ToolInterface::class, $tool, $class);
            $desc = $tool->getDescription();
            $this->assertNotSame('', $desc, $class);
            $params = $tool->getParameters();
            $this->assertIsArray($params, $class);
            $this->assertNotEmpty($params, $class);
            foreach ($params as $name => $description) {
                $this->assertIsString($name, $class);
                $this->assertIsString($description, $class);
                $this->assertNotSame('', $description, "{$class}::{$name}");
            }
        }
    }

    public function testPowerAndBackupParameterKeys(): void
    {
        $power = $this->make(VdsPowerActionTool::class)->getParameters();
        $this->assertArrayHasKey('instance_id', $power);
        $this->assertArrayHasKey('action', $power);

        $create = $this->make(CreateVdsBackupTool::class)->getParameters();
        $this->assertArrayHasKey('instance_id', $create);

        $delete = $this->make(DeleteVdsBackupTool::class)->getParameters();
        $this->assertArrayHasKey('volid', $delete);
        $this->assertArrayHasKey('storage', $delete);

        $restore = $this->make(RestoreVdsBackupTool::class)->getParameters();
        $this->assertArrayHasKey('volid', $restore);
        $this->assertArrayHasKey('storage', $restore);
    }

    public function testReadToolsRequireInstanceIdParam(): void
    {
        foreach ([
            GetVdsDetailsTool::class,
            GetVdsStatusTool::class,
            GetVdsBackupsTool::class,
            GetVdsActivitiesTool::class,
            GetVdsNetworkingTool::class,
            GetVdsSubusersTool::class,
        ] as $class) {
            $this->assertArrayHasKey('instance_id', $this->make($class)->getParameters(), $class);
        }
    }
}
