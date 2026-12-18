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

namespace App\Tests\Vm;

use App\Services\Vm\IsoLibrary;
use PHPUnit\Framework\TestCase;
use App\Controllers\User\Vds\VmUserExtrasController;

/**
 * Per-instance snapshot limit + user ISO mode gates (no App config fallbacks).
 */
class VmSnapshotLimitAndUserIsosPureTest extends TestCase
{
    public function testSnapshotLimitUsesOwnNonEmptyValue(): void
    {
        $this->assertSame(5, VmUserExtrasController::snapshotLimit(['snapshot_limit' => '5']));
        $this->assertSame(0, VmUserExtrasController::snapshotLimit(['snapshot_limit' => 0]));
        $this->assertSame(0, VmUserExtrasController::snapshotLimit(['snapshot_limit' => '-3']));
        $this->assertSame(12, VmUserExtrasController::snapshotLimit(['snapshot_limit' => 12]));
    }

    public function testUserIsosAllowedRequiresProviderUserModeAndStorage(): void
    {
        $this->assertFalse(IsoLibrary::userIsosAllowed(
            ['iso_mode' => 'provider'],
            ['storage_iso_user' => 'iso-user']
        ));
        $this->assertFalse(IsoLibrary::userIsosAllowed(
            ['iso_mode' => 'provider_user'],
            ['storage_iso_user' => '  ']
        ));
        $this->assertFalse(IsoLibrary::userIsosAllowed(
            ['iso_mode' => 'disabled'],
            ['storage_iso_user' => 'iso-user']
        ));
        $this->assertTrue(IsoLibrary::userIsosAllowed(
            ['iso_mode' => 'provider_user'],
            ['storage_iso_user' => 'iso-user']
        ));
    }

    public function testModesConstant(): void
    {
        $this->assertSame(['provider', 'provider_user', 'disabled'], IsoLibrary::MODES);
        $this->assertSame('fpu-', IsoLibrary::USER_FILE_PREFIX);
    }
}
