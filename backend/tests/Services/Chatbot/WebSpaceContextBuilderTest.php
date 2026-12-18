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
use App\Services\Chatbot\WebSpaceContextBuilder;

/**
 * Static / pure pieces of WebSpaceContextBuilder.
 */
class WebSpaceContextBuilderTest extends TestCase
{
    public function testLoadSystemPromptReadsFile(): void
    {
        $prompt = WebSpaceContextBuilder::loadSystemPrompt();
        $this->assertNotSame('', $prompt);
        $this->assertStringContainsString('FeatherPanel WebSpace AI', $prompt);
        $this->assertStringContainsString('DNS', $prompt);
    }

    public function testLoadSystemPromptIsTrimmed(): void
    {
        $prompt = WebSpaceContextBuilder::loadSystemPrompt();
        $this->assertSame($prompt, trim($prompt));
    }
}
