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

use App\Plugins\PluginState;
use App\Plugins\ObsoleteAddons;
use PHPUnit\Framework\TestCase;

class PluginStateTest extends TestCase
{
    protected function setUp(): void
    {
        PluginState::resetCache();
    }

    public function testMissingRowDefaultsToEnabled(): void
    {
        $this->assertTrue(PluginState::isEnabled('definitely-not-a-registered-plugin-' . uniqid()));
    }

    public function testEmptyOrObsoleteIdentifiersAreDisabled(): void
    {
        $this->assertFalse(PluginState::isEnabled(''));
        foreach (['pluginplaceholder'] as $maybe) {
            if (ObsoleteAddons::isObsolete($maybe)) {
                $this->assertFalse(PluginState::isEnabled($maybe));
            }
        }
    }

    public function testSetEnabledRejectsInvalidIdentifier(): void
    {
        $result = PluginState::setEnabled('not a valid id!', true, false);
        $this->assertFalse($result['ok']);
        $this->assertSame('Invalid plugin identifier', $result['message']);
    }

    public function testSetEnabledRejectsMissingPlugin(): void
    {
        $result = PluginState::setEnabled('missingpluginxyz', true, false);
        $this->assertFalse($result['ok']);
        $this->assertSame('Plugin not found', $result['message']);
    }

    public function testSetEnabledRejectsObsoleteAddon(): void
    {
        $obsolete = ObsoleteAddons::IDENTIFIERS[0];
        $result = PluginState::setEnabled($obsolete, true, false);
        $this->assertFalse($result['ok']);
        $this->assertSame('This addon is obsolete', $result['message']);
        $this->assertFalse(PluginState::isEnabled($obsolete));
    }

    public function testListEnabledIdentifiersUsesCandidatesAndSkipsJunk(): void
    {
        $obsolete = ObsoleteAddons::IDENTIFIERS[0];
        $listed = PluginState::listEnabledIdentifiers([
            'alpha',
            '',
            123,
            $obsolete,
            'beta',
        ]);
        $this->assertSame(['alpha', 'beta'], $listed);
    }

    public function testAllReturnsArrayAndResetClearsCache(): void
    {
        $first = PluginState::all();
        $this->assertIsArray($first);
        PluginState::resetCache();
        $second = PluginState::all();
        $this->assertIsArray($second);
    }
}
