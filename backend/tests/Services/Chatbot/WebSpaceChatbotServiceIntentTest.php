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
use App\Services\Chatbot\WebSpaceChatbotService;
use App\Services\Chatbot\Tools\ToolInterface;
use App\Services\Chatbot\Tools\WebSpaceToolHandler;

/**
 * Pure private intent / single-execution helpers on WebSpaceChatbotService.
 */
class WebSpaceChatbotServiceIntentTest extends TestCase
{
    private WebSpaceChatbotService $svc;

    protected function setUp(): void
    {
        $this->svc = (new ReflectionClass(WebSpaceChatbotService::class))->newInstanceWithoutConstructor();
    }

    private function invoke(string $method, mixed ...$args): mixed
    {
        $m = new ReflectionMethod(WebSpaceChatbotService::class, $method);

        return $m->invoke($this->svc, ...$args);
    }

    public function testIsSingleExecutionTool(): void
    {
        $this->assertTrue($this->invoke('isSingleExecutionTool', 'create_backup'));
        $this->assertTrue($this->invoke('isSingleExecutionTool', 'trigger_deploy'));
        $this->assertTrue($this->invoke('isSingleExecutionTool', 'renew_ssl'));
        $this->assertTrue($this->invoke('isSingleExecutionTool', 'set_waf_mode'));
        $this->assertFalse($this->invoke('isSingleExecutionTool', 'list_files'));
    }

    public function testDetectCreateBackupIntent(): void
    {
        $this->assertSame(
            ['create_backup'],
            $this->invoke('detectAllowedSingleExecutionTools', 'Please create a backup', [])
        );
    }

    public function testDetectDeployIntent(): void
    {
        $allowed = $this->invoke('detectAllowedSingleExecutionTools', 'trigger deploy now', []);
        $this->assertContains('trigger_deploy', $allowed);
    }

    public function testDetectSslRenewIntent(): void
    {
        $allowed = $this->invoke('detectAllowedSingleExecutionTools', 'renew SSL certificate', []);
        $this->assertContains('renew_ssl', $allowed);
    }

    public function testDetectWafModeIntent(): void
    {
        $allowed = $this->invoke('detectAllowedSingleExecutionTools', 'set waf mode to block', []);
        $this->assertContains('set_waf_mode', $allowed);
    }

    public function testDetectEmptyIntent(): void
    {
        $this->assertSame(
            [],
            $this->invoke('detectAllowedSingleExecutionTools', 'show me status please', [])
        );
    }

    public function testShouldSkipDuplicateAndAllowIntent(): void
    {
        $this->assertTrue($this->invoke(
            'shouldSkipDuplicateToolCall',
            ['tool' => 'renew_ssl'],
            ['renew_ssl' => true]
        ));
        $this->assertFalse($this->invoke(
            'isToolAllowedForLatestIntent',
            ['tool' => 'set_waf_mode'],
            ['renew_ssl']
        ));
        $this->assertTrue($this->invoke(
            'isToolAllowedForLatestIntent',
            ['tool' => 'list_dns_zones'],
            ['renew_ssl']
        ));
    }

    public function testFormatToolsForPrompt(): void
    {
        $stub = new class implements ToolInterface {
            public function execute(array $params, array $user, array $pageContext = []): mixed
            {
                return null;
            }

            public function getDescription(): string
            {
                return 'd';
            }

            public function getParameters(): array
            {
                return ['uuid_short' => 'id'];
            }
        };
        $handler = (new ReflectionClass(WebSpaceToolHandler::class))->newInstanceWithoutConstructor();
        $prop = (new ReflectionClass($handler))->getProperty('tools');
        $prop->setValue($handler, ['get_webspace_status' => $stub]);

        $text = $this->invoke('formatToolsForPrompt', $handler);
        $this->assertStringContainsString('get_webspace_status(uuid_short: id)', $text);
        $this->assertStringContainsString('navigate webspace', $text);
    }

    public function testBuildMalformedToolCorrection(): void
    {
        $handler = (new ReflectionClass(WebSpaceToolHandler::class))->newInstanceWithoutConstructor();
        $prop = (new ReflectionClass($handler))->getProperty('tools');
        $prop->setValue($handler, ['list_backups' => new class implements ToolInterface {
            public function execute(array $params, array $user, array $pageContext = []): mixed
            {
                return null;
            }

            public function getDescription(): string
            {
                return 'd';
            }

            public function getParameters(): array
            {
                return [];
            }
        }]);

        $text = $this->invoke('buildMalformedToolCorrection', $handler);
        $this->assertStringContainsString('list_backups', $text);
        $this->assertStringContainsString('navigate webspace', $text);
    }
}
