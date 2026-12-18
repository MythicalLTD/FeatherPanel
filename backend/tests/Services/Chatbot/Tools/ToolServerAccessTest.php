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

namespace App\Tests\Services\Chatbot\Tools;

use App\SubuserPermissions;
use PHPUnit\Framework\TestCase;
use App\Services\Chatbot\Tools\ToolServerAccess;

/**
 * ToolServerAccess with stub user/server arrays: unknown identities are denied
 * without Wings. Relies on gateway returning false for missing users (no permission grant).
 */
final class ToolServerAccessTest extends TestCase
{
    public function testDeniesWhenUserUuidMissing(): void
    {
        $ok = ToolServerAccess::allowed(
            ['id' => 0, 'uuid' => ''],
            ['id' => 1, 'uuid' => 'server-uuid'],
            SubuserPermissions::FILE_READ
        );
        $this->assertFalse($ok);
    }

    public function testDeniesUnknownStubUser(): void
    {
        $ok = ToolServerAccess::allowed(
            ['id' => 999999991, 'uuid' => '00000000-0000-4000-8000-000000000099'],
            ['id' => 999999992, 'uuid' => '00000000-0000-4000-8000-000000000098'],
            SubuserPermissions::BACKUP_READ
        );
        $this->assertFalse($ok);
    }

    public function testAcceptsVariadicPermissionKeys(): void
    {
        $ok = ToolServerAccess::allowed(
            ['id' => 0, 'uuid' => ''],
            ['id' => 0, 'uuid' => ''],
            SubuserPermissions::FILE_READ,
            SubuserPermissions::FILE_UPDATE
        );
        $this->assertFalse($ok);
    }
}
