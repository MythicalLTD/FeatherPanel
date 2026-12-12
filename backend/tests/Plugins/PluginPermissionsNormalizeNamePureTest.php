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

use ReflectionMethod;
use PHPUnit\Framework\TestCase;
use App\Plugins\PluginPermissions;

/**
 * Permission name stripping before plugin.* node composition.
 */
class PluginPermissionsNormalizeNamePureTest extends TestCase
{
    public function testNormalizeNameTrimsAndStripsPluginPrefix(): void
    {
        $m = new ReflectionMethod(PluginPermissions::class, 'normalizeName');
        $this->assertSame('players.view', $m->invoke(null, '  players.view  '));
        $this->assertSame('players.view', $m->invoke(null, 'plugin.demo.players.view'));
        $this->assertSame('settings.edit', $m->invoke(null, 'plugin.other.settings.edit'));
        $this->assertSame('plugin', $m->invoke(null, 'plugin.'));
        $this->assertSame('x', $m->invoke(null, '.x'));
    }

    public function testFromConfigAppliesNormalizeNameToPrefixedEntries(): void
    {
        $parsed = PluginPermissions::fromConfig('demo', [
            'permissions' => [
                ['name' => 'plugin.demo.roster.view', 'display_name' => 'Roster'],
            ],
        ]);
        $this->assertCount(1, $parsed['admin']);
        $this->assertSame('roster.view', $parsed['admin'][0]['name']);
        $this->assertSame('plugin.demo.roster.view', $parsed['admin'][0]['value']);
    }
}
