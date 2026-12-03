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

namespace Tests\Helpers;

use PHPUnit\Framework\TestCase;
use App\Chat\ServerCustomVariable;

final class ServerCustomVariableOverlayTest extends TestCase
{
    public function testCustomVariableNeverReplacesASpellVariable(): void
    {
        $merged = ServerCustomVariable::overlay(
            ['SERVER_JARFILE' => 'server.jar', 'MC_VERSION' => 'latest'],
            ['SERVER_JARFILE' => 'other.jar', 'MY_FLAG' => '1']
        );

        $this->assertSame('server.jar', $merged['SERVER_JARFILE']);
        $this->assertSame('latest', $merged['MC_VERSION']);
        $this->assertSame('1', $merged['MY_FLAG']);
    }

    public function testCustomVariableCannotSupplyANameTheSpellDefines(): void
    {
        $merged = ServerCustomVariable::overlay(
            ['EXTRA_FLAG' => 'x'],
            ['game_mode' => 'a', 'GAME_MODE' => 'b', 'MY_FLAG' => '1'],
            ['GAME_MODE']
        );

        $this->assertArrayNotHasKey('GAME_MODE', $merged);
        $this->assertArrayNotHasKey('game_mode', $merged);
        $this->assertSame('1', $merged['MY_FLAG']);
    }
}
