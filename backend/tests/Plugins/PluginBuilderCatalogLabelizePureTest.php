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
use App\Plugins\Builder\PluginBuilderCatalog;

/**
 * Hook / catalog id humanization for the builder UI.
 */
class PluginBuilderCatalogLabelizePureTest extends TestCase
{
    public function testLabelizeStripsPrefixesAndTitleCases(): void
    {
        $m = new ReflectionMethod(PluginBuilderCatalog::class, 'labelize');
        $this->assertSame('Players View', $m->invoke(null, 'toolbar.players_view'));
        $this->assertSame('Admin Menu', $m->invoke(null, 'shell.admin-menu'));
        $this->assertSame('Hello World', $m->invoke(null, 'hello.world'));
        $this->assertSame('', $m->invoke(null, '   '));
    }

    public function testAllExposesHookTargetsWithHumanLabels(): void
    {
        $all = PluginBuilderCatalog::all();
        $this->assertArrayHasKey('hook_targets', $all);
        $this->assertNotEmpty($all['hook_targets']);
        foreach ($all['hook_targets'] as $target) {
            $this->assertArrayHasKey('id', $target);
            $this->assertArrayHasKey('label', $target);
            $this->assertNotSame('', $target['label']);
        }
    }
}
