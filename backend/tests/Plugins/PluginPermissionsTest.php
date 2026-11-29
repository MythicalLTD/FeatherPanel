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

use App\Chat\Subuser;
use App\SubuserPermissions;
use PHPUnit\Framework\TestCase;
use App\Plugins\PluginPermissions;

class PluginPermissionsTest extends TestCase
{
    protected function setUp(): void
    {
        PluginPermissions::resetCache();
    }

    public function testNodePrefixesIdentifier(): void
    {
        $this->assertSame('plugin.myplugin.players.view', PluginPermissions::node('myplugin', 'players.view'));
        $this->assertSame('plugin.myplugin.players.view', PluginPermissions::node('myplugin', 'plugin.myplugin.players.view'));
    }

    public function testFromConfigParsesAdminAndSubuserLists(): void
    {
        $parsed = PluginPermissions::fromConfig('demoplugin', [
            'permissions' => [
                ['name' => 'players.view', 'display_name' => 'View players', 'description' => 'See the roster'],
                'players.manage',
                ['name' => 'Bad Name!'],
                42,
            ],
            'subuser_permissions' => [
                ['name' => 'players.view', 'group' => 'players'],
            ],
        ]);

        $this->assertCount(2, $parsed['admin']);
        $this->assertSame('plugin.demoplugin.players.view', $parsed['admin'][0]['value']);
        $this->assertSame('View players', $parsed['admin'][0]['display_name']);
        $this->assertSame('plugin.demoplugin.players.manage', $parsed['admin'][1]['value']);
        $this->assertCount(1, $parsed['subuser']);
        $this->assertSame('players', $parsed['subuser'][0]['group']);
        $this->assertSame('plugin.demoplugin.players.view', $parsed['subuser'][0]['value']);
    }

    public function testFromConfigReadsNestedPluginKeys(): void
    {
        $parsed = PluginPermissions::fromConfig('nested', [
            'plugin' => [
                'permissions' => [['name' => 'settings.edit']],
                'subuser_permissions' => [['name' => 'settings.view']],
            ],
        ]);

        $this->assertSame('plugin.nested.settings.edit', $parsed['admin'][0]['value']);
        $this->assertSame('plugin.nested.settings.view', $parsed['subuser'][0]['value']);
    }

    public function testMergeAdminCatalogSkipsDuplicates(): void
    {
        $existing = [
            [
                'constant' => 'ADMIN_ROOT',
                'value' => 'admin.root',
                'category' => 'Admin Root',
                'description' => 'Full access',
            ],
            [
                'constant' => 'PLUGIN_DEMO_VIEW',
                'value' => 'plugin.demo.view',
                'category' => 'Plugin: demo',
                'description' => 'View',
            ],
        ];

        $merged = PluginPermissions::mergeAdminCatalog($existing);
        $values = array_column($merged, 'value');
        $this->assertContains('admin.root', $values);
        $this->assertSame(1, count(array_filter($values, static fn ($v) => $v === 'plugin.demo.view')));
    }

    public function testMergeSubuserGroupedAddsPluginGroup(): void
    {
        $grouped = [
            'file' => ['permissions' => ['file.read']],
        ];
        $merged = PluginPermissions::mergeSubuserGrouped($grouped);
        $this->assertContains('file.read', $merged['file']['permissions']);
        $this->assertIsArray($merged);
    }

    public function testGetAllPermissionValuesIncludesCoreNodes(): void
    {
        $values = SubuserPermissions::getAllPermissionValues();
        $this->assertContains(SubuserPermissions::FILE_READ, $values);
        $this->assertContains(SubuserPermissions::CONTROL_CONSOLE, $values);
    }

    public function testValidatePermissionsAcceptsCoreNodesAndRejectsUnknown(): void
    {
        $this->assertTrue(Subuser::validatePermissions([SubuserPermissions::FILE_READ]));
        $this->assertFalse(Subuser::validatePermissions(['plugin.missing.not-a-real-node']));
    }
}
