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
use App\Services\Chatbot\Tools\WebSpaceToolHandler;

/**
 * Registers WebSpace tools via private registerTools (no App constructor).
 */
class WebSpaceToolHandlerRegistryTest extends TestCase
{
    public function testRegisterToolsExposesExpectedNames(): void
    {
        $handler = (new ReflectionClass(WebSpaceToolHandler::class))->newInstanceWithoutConstructor();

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

        $register = new ReflectionMethod(WebSpaceToolHandler::class, 'registerTools');
        $register->invoke($handler);

        $tools = $handler->getAvailableTools();
        $expected = [
            'get_webspace_details',
            'get_webspace_status',
            'list_dns_zones',
            'list_dns_records',
            'get_waf_overview',
            'get_waf_settings',
            'list_schedules',
            'list_backups',
            'list_files',
            'get_file_content',
            'get_app_deploy_config',
            'create_backup',
            'trigger_deploy',
            'renew_ssl',
            'set_waf_mode',
        ];
        foreach ($expected as $name) {
            $this->assertArrayHasKey($name, $tools, $name);
            $this->assertSame($name, $tools[$name]['name']);
        }
        $this->assertCount(count($expected), $tools);
    }
}
