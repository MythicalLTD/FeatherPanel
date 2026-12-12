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

/**
 * Pure outcome-summary helpers on WebSpaceChatbotService.
 */
class WebSpaceChatbotServiceOutcomeTest extends TestCase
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

    public function testShouldGuaranteeToolOutcome(): void
    {
        $this->assertTrue($this->invoke('shouldGuaranteeToolOutcome', ['success' => false]));
        $this->assertTrue($this->invoke('shouldGuaranteeToolOutcome', [
            'success' => true,
            'data' => ['action_type' => 'webspace_set_waf_mode'],
        ]));
        $this->assertFalse($this->invoke('shouldGuaranteeToolOutcome', [
            'success' => true,
            'data' => ['files' => []],
        ]));
    }

    public function testExtractOutcomeValues(): void
    {
        $values = $this->invoke('extractOutcomeValues', "Mode: block\nUuid Short: abc");
        $this->assertContains('block', $values);
        $this->assertContains('abc', $values);
    }

    public function testResponseCoversAndAppend(): void
    {
        $this->assertTrue($this->invoke(
            'responseCoversToolOutcome',
            'WAF is now block',
            'Mode: block'
        ));

        $out = $this->invoke('appendMissingToolOutcomes', '', [
            ['summary' => 'Mode: detect'],
        ]);
        $this->assertStringContainsString('Mode: detect', $out);
    }
}
