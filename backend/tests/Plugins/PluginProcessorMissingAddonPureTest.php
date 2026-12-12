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

namespace App\Tests\Plugins;

use App\Plugins\PluginProcessor;
use PHPUnit\Framework\TestCase;

/**
 * Missing addon identifiers resolve to null / empty without DB writes.
 */
class PluginProcessorMissingAddonPureTest extends TestCase
{
    public function testResolveEntryClassForUnknownAddonIsNull(): void
    {
        $id = 'agent21-missing-addon-' . bin2hex(random_bytes(4));
        $this->assertNull(PluginProcessor::resolveEntryClass($id));
        $this->assertFalse(PluginProcessor::hasValidEvent($id));
        $this->assertNull(PluginProcessor::getEventProcessor($id));
        $this->assertSame([], PluginProcessor::getMixins($id));
        $this->assertFalse(PluginProcessor::hasMixin($id, 'does-not-exist'));
        $this->assertNull(PluginProcessor::getMixin($id, 'does-not-exist'));
    }
}
