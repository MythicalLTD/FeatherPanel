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
use App\Services\Chatbot\Tools\WebSpace\WebSpaceToolAccess;

/**
 * Pure early-exit paths for WebSpaceToolAccess (no gateway / DB).
 */
class WebSpaceToolAccessTest extends TestCase
{
    public function testMissingUserUuid(): void
    {
        $r = WebSpaceToolAccess::resolve(['uuid_short' => 'abc'], [], []);
        $this->assertFalse($r['ok']);
        $this->assertSame('User not authenticated.', $r['error']);
    }

    public function testEmptyUserUuidString(): void
    {
        $r = WebSpaceToolAccess::resolve([], ['uuid' => ''], []);
        $this->assertFalse($r['ok']);
        $this->assertSame('User not authenticated.', $r['error']);
    }

    public function testMissingWebSpaceKey(): void
    {
        $r = WebSpaceToolAccess::resolve([], ['uuid' => 'user-1'], []);
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('uuid_short is required', $r['error']);
    }

    public function testBlankUuidShortIgnored(): void
    {
        $r = WebSpaceToolAccess::resolve(
            ['uuid_short' => '   '],
            ['uuid' => 'user-1'],
            []
        );
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('uuid_short is required', $r['error']);
    }

    public function testEmptyPageContextWebspaceDoesNotSatisfyKey(): void
    {
        $r = WebSpaceToolAccess::resolve(
            [],
            ['uuid' => 'user-1'],
            ['webspace' => ['name' => 'only']]
        );
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('uuid_short is required', $r['error']);
    }
}
