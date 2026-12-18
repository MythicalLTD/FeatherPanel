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
use App\Plugins\Builder\PluginBuilderSpec;

class PluginBuilderSpecHelpersTest extends TestCase
{
    public function testFlattenBlocksWalksNestedChildren(): void
    {
        $blocks = [
            [
                'id' => 'root',
                'type' => 'section',
                'props' => [],
                'children' => [
                    [
                        [
                            'id' => 'child',
                            'type' => 'text',
                            'props' => [],
                            'children' => [],
                        ],
                    ],
                ],
            ],
        ];

        $flat = PluginBuilderSpec::flattenBlocks($blocks);
        $this->assertCount(2, $flat);
        $this->assertSame(['root', 'child'], array_column($flat, 'id'));
    }

    public function testChildSlotCountByType(): void
    {
        $this->assertSame(2, PluginBuilderSpec::childSlotCount('grid', []));
        $this->assertSame(4, PluginBuilderSpec::childSlotCount('grid', ['columns' => 9]));
        $this->assertSame(2, PluginBuilderSpec::childSlotCount('grid', ['columns' => 1]));
        $this->assertSame(3, PluginBuilderSpec::childSlotCount('tabs', ['tabs' => ['a', 'b', 'c']]));
        $this->assertSame(1, PluginBuilderSpec::childSlotCount('tabs', ['tabs' => []]));
        $this->assertSame(1, PluginBuilderSpec::childSlotCount('section', []));
        $this->assertSame(1, PluginBuilderSpec::childSlotCount('stack', []));
        $this->assertSame(1, PluginBuilderSpec::childSlotCount('modal', []));
        $this->assertSame(0, PluginBuilderSpec::childSlotCount('heading', []));
    }

    public function testBindPropsInfersSourceFromRouteOrGraph(): void
    {
        $this->assertSame(
            ['source' => 'static', 'route' => '', 'graph_id' => '', 'field' => ''],
            PluginBuilderSpec::bindProps([])
        );
        $this->assertSame(
            ['source' => 'route', 'route' => 'r1', 'graph_id' => '', 'field' => 'items'],
            PluginBuilderSpec::bindProps(['route' => 'r1', 'field' => 'items'])
        );
        $this->assertSame(
            ['source' => 'graph', 'route' => '', 'graph_id' => 'g1', 'field' => ''],
            PluginBuilderSpec::bindProps(['graph_id' => 'g1'])
        );
        $this->assertSame(
            ['source' => 'static', 'route' => 'r1', 'graph_id' => '', 'field' => ''],
            PluginBuilderSpec::bindProps(['source' => 'static', 'route' => 'r1'])
        );
    }

    public function testNormalizePermissionTrimsFields(): void
    {
        $this->assertSame(
            [
                'name' => 'admin.plugins.view',
                'display_name' => 'View',
                'description' => 'See plugins',
            ],
            PluginBuilderSpec::normalizePermission([
                'name' => ' admin.plugins.view ',
                'display_name' => 'View',
                'description' => 'See plugins',
            ])
        );
    }

    public function testNormalizePluginIconFallsBackForLucideNames(): void
    {
        $default = PluginBuilderSpec::normalizePluginIcon('');
        $this->assertNotSame('', $default);
        $this->assertSame($default, PluginBuilderSpec::normalizePluginIcon('puzzle'));
        $this->assertSame(
            'https://cdn.example.com/i.png',
            PluginBuilderSpec::normalizePluginIcon('https://cdn.example.com/i.png')
        );
    }

    public function testRestrictedPublicHandlersAndSafeLinks(): void
    {
        $this->assertTrue(PluginBuilderSpec::isRestrictedPublicHandler('console'));
        $this->assertFalse(PluginBuilderSpec::isRestrictedPublicHandler('json'));

        $this->assertTrue(PluginBuilderSpec::isHttpUrl('https://example.com/x'));
        $this->assertFalse(PluginBuilderSpec::isHttpUrl('ftp://example.com/x'));
        $this->assertFalse(PluginBuilderSpec::isSafeLink('javascript:alert(1)'));
        $this->assertFalse(PluginBuilderSpec::isSafeLink('/../etc/passwd'));
        $this->assertTrue(PluginBuilderSpec::isSafeLink('/admin/x'));
    }
}
