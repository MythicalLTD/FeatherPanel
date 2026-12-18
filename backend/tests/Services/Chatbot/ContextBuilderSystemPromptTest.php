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

use PHPUnit\Framework\TestCase;
use App\Services\Chatbot\ContextBuilder;
use App\Services\Chatbot\DashboardContextBuilder;

/**
 * File-based loadSystemPrompt helpers (no DB).
 */
final class ContextBuilderSystemPromptTest extends TestCase
{
    public function testServerSystemPromptLoadsFromFile(): void
    {
        $prompt = ContextBuilder::loadSystemPrompt();
        $this->assertNotSame('', trim($prompt));
        $this->assertStringContainsStringIgnoringCase('FeatherPanel', $prompt);
        $file = dirname(__DIR__, 3) . '/app/Services/Chatbot/system-prompt.txt';
        $this->assertFileExists($file);
        $this->assertSame(trim((string) file_get_contents($file)), $prompt);
    }

    public function testDashboardSystemPromptLoadsFromFile(): void
    {
        $prompt = DashboardContextBuilder::loadSystemPrompt();
        $this->assertNotSame('', trim($prompt));
        $file = dirname(__DIR__, 3) . '/app/Services/Chatbot/dashboard-system-prompt.txt';
        $this->assertSame(trim((string) file_get_contents($file)), $prompt);
    }
}
