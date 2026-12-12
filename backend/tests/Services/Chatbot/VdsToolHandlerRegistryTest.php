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
use App\Services\Chatbot\Tools\VdsToolHandler;

/**
 * Registers VDS tools via private registerTools without relying on App logger usage.
 * Uses real App only for constructor-free registerTools invoke after setting app stub.
 */
class VdsToolHandlerRegistryTest extends TestCase
{
    public function testRegisterToolsExposesExpectedNames(): void
    {
        $handler = (new ReflectionClass(VdsToolHandler::class))->newInstanceWithoutConstructor();

        $appStub = new class {
            public function getLogger(): object
            {
                return new class {
                    public function warning(string $m): void
                    {
                    }

                    public function error(string $m): void
                    {
                    }
                };
            }
        };
        $appProp = (new ReflectionClass($handler))->getProperty('app');
        $appProp->setValue($handler, $appStub);

        $register = new ReflectionMethod(VdsToolHandler::class, 'registerTools');
        $register->invoke($handler);

        $tools = $handler->getAvailableTools();
        $expected = [
            'get_vds_details',
            'get_vds_status',
            'vds_power_action',
            'get_vds_backups',
            'get_vds_activities',
            'create_vds_backup',
            'delete_vds_backup',
            'restore_vds_backup',
            'get_vds_networking',
            'get_vds_subusers',
        ];
        foreach ($expected as $name) {
            $this->assertArrayHasKey($name, $tools, $name);
            $this->assertSame($name, $tools[$name]['name']);
            $this->assertNotSame('', $tools[$name]['description']);
        }
        $this->assertCount(count($expected), $tools);
    }
}
