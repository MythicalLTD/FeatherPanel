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

use PHPUnit\Framework\TestCase;
use App\Controllers\User\Server\ServerUserController;

class ServerStartupAccessTest extends TestCase
{
    public function testServerOwnerKeepsStartupAccessDespiteStaleSubuserMembership(): void
    {
        $this->assertTrue(ServerUserController::canReadStartupConfiguration(true, true, false, []));
    }

    public function testSubuserWithoutStartupReadCannotReadStartupConfiguration(): void
    {
        $this->assertFalse(ServerUserController::canReadStartupConfiguration(false, true, false, []));
    }

    public function testSubuserWithStartupReadCanReadStartupConfiguration(): void
    {
        $this->assertTrue(ServerUserController::canReadStartupConfiguration(false, true, false, ['startup.read']));
    }

    public function testServerAdminKeepsStartupAccess(): void
    {
        $this->assertTrue(ServerUserController::canReadStartupConfiguration(false, true, true, []));
    }
}
