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

use App\Plugins\PluginFlags;
use PHPUnit\Framework\TestCase;
use App\Plugins\Builder\PluginBuilderSpec;
use App\Plugins\Builder\PluginBuilderCatalog;

class PluginBuilderCatalogPureTest extends TestCase
{
    public function testAllExposesExpectedTopLevelKeys(): void
    {
        $catalog = PluginBuilderCatalog::all();
        foreach ([
            'version',
            'components',
            'page_areas',
            'widget_pages',
            'widget_locations',
            'widget_sizes',
            'setting_types',
            'column_types',
            'route_areas',
            'route_methods',
            'route_handlers',
            'graph_nodes',
            'flags',
            'dependency_types',
            'events',
            'cron_intervals',
            'icons',
            'hook_kinds',
            'hook_targets',
            'presets',
        ] as $key) {
            $this->assertArrayHasKey($key, $catalog, $key);
        }

        $this->assertSame(PluginBuilderSpec::VERSION, $catalog['version']);
        $this->assertSame(PluginBuilderSpec::WIDGET_SIZES, $catalog['widget_sizes']);
        $this->assertSame(PluginBuilderSpec::SETTING_TYPES, $catalog['setting_types']);
        $this->assertIsArray($catalog['flags']);
        $this->assertNotEmpty($catalog['flags']);
        $flagIds = array_column($catalog['flags'], 'id');
        foreach (PluginFlags::getFlags() as $flag) {
            $this->assertContains($flag, $flagIds);
        }
    }

    public function testEventsMapIsUniqueAndIncludesMailFilters(): void
    {
        $events = PluginBuilderCatalog::events();
        $this->assertNotEmpty($events);

        $ids = array_column($events, 'id');
        $this->assertSame($ids, array_values(array_unique($ids)));
        $this->assertContains('onMailSending', $ids);
        $this->assertContains('onMailSent', $ids);

        foreach ($events as $event) {
            $this->assertArrayHasKey('label', $event);
            $this->assertArrayHasKey('group', $event);
            $this->assertArrayHasKey('mode', $event);
            $this->assertContains($event['mode'], ['listen', 'filter']);
        }
    }

    public function testPresetLookupAndSummaryShape(): void
    {
        $this->assertNull(PluginBuilderCatalog::preset('does-not-exist'));
        $blank = PluginBuilderCatalog::preset('blank');
        $this->assertIsArray($blank);
        $this->assertSame('blank', $blank['id']);
        $this->assertArrayHasKey('spec', $blank);

        $summaries = PluginBuilderCatalog::all()['presets'];
        $this->assertIsArray($summaries);
        $this->assertNotEmpty($summaries);
        foreach ($summaries as $row) {
            $this->assertArrayHasKey('id', $row);
            $this->assertArrayHasKey('name', $row);
            $this->assertArrayNotHasKey('spec', $row);
        }
    }

    public function testPresetsIncludeStartersAndTemplatePack(): void
    {
        $presets = PluginBuilderCatalog::presets();
        $this->assertArrayHasKey('blank', $presets);
        $this->assertArrayHasKey('server_utility', $presets);
        $this->assertArrayHasKey('admin_dashboard', $presets);
        $this->assertArrayHasKey('command_runner', $presets);
        $this->assertGreaterThan(4, count($presets));
    }
}
