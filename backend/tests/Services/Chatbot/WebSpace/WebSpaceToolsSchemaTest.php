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
use App\Services\Chatbot\Tools\ToolInterface;
use App\Services\Chatbot\Tools\WebSpace\RenewSslTool;
use App\Services\Chatbot\Tools\WebSpace\ListFilesTool;
use App\Services\Chatbot\Tools\WebSpace\SetWafModeTool;
use App\Services\Chatbot\Tools\WebSpace\ListBackupsTool;
use App\Services\Chatbot\Tools\WebSpace\ListDnsZonesTool;
use App\Services\Chatbot\Tools\WebSpace\ListSchedulesTool;
use App\Services\Chatbot\Tools\WebSpace\TriggerDeployTool;
use App\Services\Chatbot\Tools\WebSpace\GetFileContentTool;
use App\Services\Chatbot\Tools\WebSpace\GetWafOverviewTool;
use App\Services\Chatbot\Tools\WebSpace\GetWafSettingsTool;
use App\Services\Chatbot\Tools\WebSpace\ListDnsRecordsTool;
use App\Services\Chatbot\Tools\WebSpace\GetWebSpaceStatusTool;
use App\Services\Chatbot\Tools\WebSpace\GetAppDeployConfigTool;
use App\Services\Chatbot\Tools\WebSpace\GetWebSpaceDetailsTool;
use App\Services\Chatbot\Tools\WebSpace\CreateWebSpaceBackupTool;

/**
 * Schema / description / parameters only for all WebSpace chatbot tools.
 */
class WebSpaceToolsSchemaTest extends TestCase
{
    /**
     * @return list<class-string<ToolInterface>>
     */
    private function classes(): array
    {
        return [
            GetWebSpaceDetailsTool::class,
            GetWebSpaceStatusTool::class,
            ListDnsZonesTool::class,
            ListDnsRecordsTool::class,
            GetWafOverviewTool::class,
            GetWafSettingsTool::class,
            ListSchedulesTool::class,
            ListBackupsTool::class,
            ListFilesTool::class,
            GetFileContentTool::class,
            GetAppDeployConfigTool::class,
            CreateWebSpaceBackupTool::class,
            TriggerDeployTool::class,
            RenewSslTool::class,
            SetWafModeTool::class,
        ];
    }

    public function testAllToolsHaveNonEmptySchema(): void
    {
        foreach ($this->classes() as $class) {
            /** @var ToolInterface $tool */
            $tool = new $class();
            $this->assertInstanceOf(ToolInterface::class, $tool, $class);
            $this->assertNotSame('', $tool->getDescription(), $class);
            $params = $tool->getParameters();
            $this->assertNotEmpty($params, $class);
            $this->assertArrayHasKey('uuid_short', $params, $class);
        }
    }

    public function testMutatingToolExtraParams(): void
    {
        $this->assertArrayHasKey('mode', (new SetWafModeTool())->getParameters());
        $this->assertArrayHasKey('zone_id', (new ListDnsRecordsTool())->getParameters());
        $this->assertArrayHasKey('file', (new GetFileContentTool())->getParameters());
        $this->assertArrayHasKey('schedule_id', (new TriggerDeployTool())->getParameters());
    }
}
