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
use App\Plugins\Builder\PluginBuilderGraph;
use App\Plugins\PluginGraphRuntime;

/**
 * Pure graph catalog / normalize helpers not covered by the heavier graph runtime suite.
 */
class PluginBuilderGraphPureTest extends TestCase
{
    public function testCatalogAndTypeIdsStayInSync(): void
    {
        $catalog = PluginBuilderGraph::catalog();
        $this->assertNotEmpty($catalog);
        $ids = array_column($catalog, 'id');
        $this->assertSame($ids, array_values(array_unique($ids)));

        $typeMap = PluginBuilderGraph::typeIds();
        $this->assertSame(array_fill_keys($ids, true), $typeMap);
        foreach ($catalog as $node) {
            $this->assertArrayHasKey('name', $node);
            $this->assertArrayHasKey('group', $node);
            $this->assertTrue($typeMap[$node['id']]);
        }
    }

    public function testNormalizeListCoercesAndDropsJunk(): void
    {
        $this->assertSame([], PluginBuilderGraph::normalizeList(null));
        $this->assertSame([], PluginBuilderGraph::normalizeList('nope'));

        $list = PluginBuilderGraph::normalizeList([
            ['id' => 'g1', 'name' => 'One', 'nodes' => [], 'edges' => []],
            'skip-me',
            ['id' => 'g2', 'name' => 'Two'],
        ]);
        $this->assertCount(2, $list);
        $this->assertSame('g1', $list[0]['id']);
        $this->assertSame('g2', $list[1]['id']);
        $this->assertArrayHasKey('nodes', $list[1]);
        $this->assertArrayHasKey('edges', $list[1]);
        $this->assertArrayHasKey('viewport', $list[1]);
    }

    public function testFindReturnsNormalizedGraphOrNull(): void
    {
        $spec = [
            'graphs' => PluginBuilderGraph::normalizeList([
                ['id' => 'alpha', 'name' => 'Alpha', 'nodes' => [], 'edges' => []],
                ['id' => 'beta', 'name' => 'Beta', 'nodes' => [], 'edges' => []],
            ]),
        ];
        $found = PluginBuilderGraph::find($spec, 'beta');
        $this->assertIsArray($found);
        $this->assertSame('beta', $found['id']);
        $this->assertNull(PluginBuilderGraph::find($spec, 'missing'));
        $this->assertNull(PluginBuilderGraph::find(['graphs' => []], 'alpha'));
    }

    public function testPublicGraphErrorsEmptyWhenMissingAndFlagsBlockedTypes(): void
    {
        $this->assertSame([], PluginBuilderGraph::publicGraphErrors(['graphs' => []], 'missing', 'route r1'));

        $blocked = PluginGraphRuntime::PUBLIC_BLOCKED_TYPES[0] ?? null;
        if ($blocked === null) {
            $this->markTestSkipped('No public-blocked graph types defined');
        }

        $spec = [
            'graphs' => PluginBuilderGraph::normalizeList([
                [
                    'id' => 'risky',
                    'name' => 'Risky',
                    'nodes' => [
                        ['id' => 'n1', 'type' => 'route', 'data' => []],
                        ['id' => 'n2', 'type' => $blocked, 'data' => []],
                    ],
                    'edges' => [],
                ],
            ]),
        ];
        $errors = PluginBuilderGraph::publicGraphErrors($spec, 'risky', 'route r1');
        $this->assertNotEmpty($errors);
        $this->assertStringContainsString($blocked, $errors[0]);
    }
}
