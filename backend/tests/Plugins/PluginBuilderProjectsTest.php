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
use App\Plugins\Builder\PluginBuilderCatalog;
use App\Plugins\Builder\PluginBuilderProjects;

class PluginBuilderProjectsTest extends TestCase
{
    private string $dir;
    private PluginBuilderProjects $projects;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/fpb-projects-' . bin2hex(random_bytes(4));
        $this->projects = new PluginBuilderProjects($this->dir);
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->dir)) {
            return;
        }
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir);
    }

    public function testCreateListUpdateDeleteAndImportJson(): void
    {
        $blank = PluginBuilderCatalog::preset('blank');
        $this->assertIsArray($blank['spec'] ?? null);

        $created = $this->projects->create($blank['spec'], [
            'name' => 'My draft',
            'description' => 'hello',
        ]);
        $this->assertNotSame('', $created['id']);
        $this->assertSame('My draft', $created['name']);
        $this->assertSame('hello', $created['description']);

        $list = $this->projects->list();
        $this->assertCount(1, $list);
        $this->assertSame($created['id'], $list[0]['id']);

        $updated = $this->projects->update($created['id'], [
            'name' => 'Renamed',
            'tip_step' => 2,
            'spec' => $created['spec'],
        ]);
        $this->assertNotNull($updated);
        $this->assertSame('Renamed', $updated['name']);
        $this->assertSame(2, $updated['tip_step']);

        $imported = $this->projects->import(json_encode(['spec' => $created['spec']], JSON_THROW_ON_ERROR), 'builder.json');
        $this->assertNotSame($created['id'], $imported['id']);
        $this->assertCount(2, $this->projects->list());

        $this->assertTrue($this->projects->delete($created['id']));
        $this->assertNull($this->projects->get($created['id']));
        $this->assertCount(1, $this->projects->list());
    }
}
