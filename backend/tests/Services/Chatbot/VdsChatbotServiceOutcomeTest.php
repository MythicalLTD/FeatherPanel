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
use App\Services\Chatbot\VdsChatbotService;

/**
 * Pure outcome-summary helpers on VdsChatbotService.
 */
class VdsChatbotServiceOutcomeTest extends TestCase
{
    private VdsChatbotService $svc;

    protected function setUp(): void
    {
        $this->svc = (new ReflectionClass(VdsChatbotService::class))->newInstanceWithoutConstructor();
    }

    private function invoke(string $method, mixed ...$args): mixed
    {
        $m = new ReflectionMethod(VdsChatbotService::class, $method);

        return $m->invoke($this->svc, ...$args);
    }

    public function testShouldGuaranteeToolOutcome(): void
    {
        $this->assertTrue($this->invoke('shouldGuaranteeToolOutcome', ['success' => false]));
        $this->assertTrue($this->invoke('shouldGuaranteeToolOutcome', [
            'success' => true,
            'data' => ['action_type' => 'vds_power'],
        ]));
        $this->assertFalse($this->invoke('shouldGuaranteeToolOutcome', [
            'success' => true,
            'data' => ['hostname' => 'x'],
        ]));
    }

    public function testExtractOutcomeValues(): void
    {
        $values = $this->invoke(
            'extractOutcomeValues',
            "Result: done\nHostname: box1\nInstance ID: 12"
        );
        $this->assertContains('done', $values);
        $this->assertContains('box1', $values);
        $this->assertContains('12', $values);
    }

    public function testResponseCoversToolOutcomeByValue(): void
    {
        $this->assertTrue($this->invoke(
            'responseCoversToolOutcome',
            'The VDS box1 is online.',
            "Hostname: box1\nStatus: running"
        ));
        $this->assertFalse($this->invoke(
            'responseCoversToolOutcome',
            'Nothing useful.',
            "Hostname: box1\nStatus: running"
        ));
    }

    public function testResponseCoversToolOutcomeSuccessWordWhenNoValues(): void
    {
        $this->assertTrue($this->invoke(
            'responseCoversToolOutcome',
            'The action completed successfully.',
            'no labeled lines'
        ));
        $this->assertFalse($this->invoke(
            'responseCoversToolOutcome',
            '',
            'no labeled lines'
        ));
    }

    public function testAppendMissingToolOutcomes(): void
    {
        $out = $this->invoke('appendMissingToolOutcomes', 'Hello', [
            ['summary' => 'Hostname: unique-host'],
            ['summary' => ''],
        ]);
        $this->assertStringContainsString('Hello', $out);
        $this->assertStringContainsString('Hostname: unique-host', $out);

        $covered = $this->invoke('appendMissingToolOutcomes', 'unique-host is fine', [
            ['summary' => 'Hostname: unique-host'],
        ]);
        $this->assertSame('unique-host is fine', $covered);
    }
}
