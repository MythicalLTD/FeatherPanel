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
use App\Plugins\Builder\PluginBuilderGenerator;

/**
 * Graph/area mapping helpers used when emitting builder plugin routes.
 */
class PluginBuilderGeneratorGraphAreasPureTest extends TestCase
{
    public function testPageRouteAreaMapsSurfaces(): void
    {
        $this->assertSame('admin', PluginBuilderGenerator::pageRouteArea('admin'));
        $this->assertSame('server', PluginBuilderGenerator::pageRouteArea('server'));
        $this->assertSame('server', PluginBuilderGenerator::pageRouteArea('vds'));
        $this->assertSame('server', PluginBuilderGenerator::pageRouteArea('webspace'));
        $this->assertSame('public', PluginBuilderGenerator::pageRouteArea('public'));
        $this->assertSame('user', PluginBuilderGenerator::pageRouteArea('client'));
        $this->assertSame('user', PluginBuilderGenerator::pageRouteArea(''));
    }

    public function testBlockGraphIdOnlyWhenBoundToGraph(): void
    {
        $this->assertSame('', PluginBuilderGenerator::blockGraphId(['type' => 'stat', 'props' => []]));
        $this->assertSame('', PluginBuilderGenerator::blockGraphId([
            'type' => 'stat',
            'props' => ['source' => 'route', 'graph_id' => 'g1'],
        ]));
        $this->assertSame('g1', PluginBuilderGenerator::blockGraphId([
            'type' => 'stat',
            'props' => ['source' => 'graph', 'graph_id' => 'g1'],
        ]));
        $this->assertSame('run', PluginBuilderGenerator::blockGraphId([
            'type' => 'button',
            'props' => ['action' => 'graph', 'graph_id' => 'run'],
        ]));
        $this->assertSame('tgt', PluginBuilderGenerator::blockGraphId([
            'type' => 'link',
            'props' => ['target' => 'graph', 'graph_id' => 'tgt'],
        ]));
    }

    public function testUsedUiGraphsCollectsPagesWidgetsAndAdminHooks(): void
    {
        $spec = [
            'pages' => [[
                'area' => 'admin',
                'blocks' => [[
                    'id' => 's1',
                    'type' => 'stat',
                    'props' => ['source' => 'graph', 'graph_id' => 'stats'],
                    'children' => [],
                ]],
            ]],
            'widgets' => [[
                'page' => 'server-console',
                'blocks' => [[
                    'id' => 'b1',
                    'type' => 'button',
                    'props' => ['action' => 'graph', 'graph_id' => 'power'],
                    'children' => [],
                ]],
            ]],
            'hooks' => [
                ['graph_id' => 'hookA', 'route_id' => ''],
                ['graph_id' => 'hookB', 'route_id' => 'r1'],
                ['graph_id' => '', 'route_id' => ''],
            ],
        ];

        $used = PluginBuilderGenerator::usedUiGraphs($spec);
        $this->assertSame(['admin'], $used['stats']);
        $this->assertSame(['server'], $used['power']);
        $this->assertSame(['admin'], $used['hookA']);
        $this->assertArrayNotHasKey('hookB', $used);
    }
}
