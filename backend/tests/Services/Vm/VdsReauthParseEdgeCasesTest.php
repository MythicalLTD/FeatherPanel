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

namespace App\Tests\Services\Vm;

use App\Services\Vm\VdsReauth;
use PHPUnit\Framework\TestCase;

/**
 * Extra pure parse/resolve edges for VdsReauth (complements VdsReauthPureTest).
 */
class VdsReauthParseEdgeCasesTest extends TestCase
{
    public function testParseActionsEmptyAndSingleToken(): void
    {
        $this->assertSame([], VdsReauth::parseActions(''));
        $this->assertSame(['reinstall'], VdsReauth::parseActions('ReInstall'));
        $this->assertSame(
            ['reinstall', 'rollback', 'restore', 'wipe'],
            VdsReauth::parseActions('reinstall,rollback,restore,wipe')
        );
    }

    public function testResolveMethodIgnoresUnknownModeShapeViaPasswordFallback(): void
    {
        // Unknown modes still evaluate password / 2FA availability the same way.
        $this->assertSame(
            'password',
            VdsReauth::resolveMethod(['password' => 'x', 'two_fa_enabled' => 'false'], 'off')
        );
        $this->assertNull(
            VdsReauth::resolveMethod(['password' => '', 'two_fa_enabled' => 'false'], 'off')
        );
    }
}
