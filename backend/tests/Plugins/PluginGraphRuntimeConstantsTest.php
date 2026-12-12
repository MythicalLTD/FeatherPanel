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
use App\Plugins\PluginGraphRuntime;
use App\Plugins\Builder\PluginBuilderGraph;

/**
 * Contract checks for runtime entry / public-blocked type catalogs.
 */
class PluginGraphRuntimeConstantsTest extends TestCase
{
    public function testEntryTypesAreUniqueNonEmptyStrings(): void
    {
        $types = PluginGraphRuntime::ENTRY_TYPES;
        $this->assertNotEmpty($types);
        $this->assertSame($types, array_values(array_unique($types)));
        foreach ($types as $type) {
            $this->assertIsString($type);
            $this->assertNotSame('', $type);
        }
        $this->assertContains('route_request', $types);
        $this->assertContains('panel_event', $types);
        $this->assertContains('cron_tick', $types);
    }

    public function testPublicBlockedTypesAreUniqueAndKnownToCatalog(): void
    {
        $blocked = PluginGraphRuntime::PUBLIC_BLOCKED_TYPES;
        $this->assertNotEmpty($blocked);
        $this->assertSame($blocked, array_values(array_unique($blocked)));

        $catalogIds = array_column(PluginBuilderGraph::catalog(), 'id');
        foreach ($blocked as $type) {
            $this->assertContains($type, $catalogIds, $type . ' must exist in graph catalog');
        }
        $this->assertContains('custom_php', $blocked);
        $this->assertContains('settings_write', $blocked);
        $this->assertContains('db_delete', $blocked);
    }
}
