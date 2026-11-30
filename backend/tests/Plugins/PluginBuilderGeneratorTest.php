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

use App\Plugins\PluginConfig;
use PHPUnit\Framework\TestCase;
use App\Plugins\Builder\PluginBuilderHtml;
use App\Plugins\Builder\PluginBuilderSpec;
use App\Plugins\Builder\PluginBuilderCatalog;
use App\Plugins\Builder\PluginBuilderGenerator;

class PluginBuilderGeneratorTest extends TestCase
{
    public function testPresetsGenerateValidPhpAndRequiredFiles(): void
    {
        $required = array_keys(PluginConfig::getRequired());

        foreach (PluginBuilderCatalog::presets() as $id => $preset) {
            $spec = PluginBuilderSpec::normalize($preset['spec']);
            $generated = PluginBuilderGenerator::generate($spec);
            $this->assertSame([], PluginBuilderGenerator::lintFiles($generated['files']), 'Preset ' . $id . ' lint failed');
            $this->assertArrayHasKey('builder.json', $generated['files']);
            $this->assertArrayHasKey('conf.yml', $generated['files']);
            $this->assertArrayHasKey('README.md', $generated['files']);
            $this->assertArrayHasKey($generated['class_name'] . '.php', $generated['files']);
            $this->assertArrayHasKey('Routes/BuilderRoutes.php', $generated['files']);
            $this->assertStringContainsString('namespace App\\Addons\\' . $generated['identifier'] . ';', $generated['files'][$generated['class_name'] . '.php']);

            $conf = Symfony\Component\Yaml\Yaml::parse($generated['files']['conf.yml']);
            $this->assertIsArray($conf);
            $this->assertSame($generated['identifier'], $conf['plugin']['identifier']);
            $this->assertSame($generated['class_name'], $conf['plugin']['name']);
            foreach ($required as $key) {
                $this->assertArrayHasKey($key, $conf['plugin'], 'Preset ' . $id . ' conf.yml missing ' . $key);
            }

            $builder = json_decode($generated['files']['builder.json'], true);
            $this->assertIsArray($builder);
            $this->assertSame(PluginBuilderSpec::VERSION, $builder['builder_version']);
            $this->assertSame($generated['identifier'], $builder['spec']['meta']['identifier']);
        }
    }

    public function testPreviewHtmlIncludesSdkAndPreviewMarker(): void
    {
        $spec = PluginBuilderSpec::normalize(PluginBuilderCatalog::preset('admin_dashboard')['spec']);
        $page = $spec['pages'][0];
        $html = PluginBuilderGenerator::previewHtml($spec, $page['blocks'], $page['title'], $page['area'], false);
        $this->assertStringContainsString(PluginBuilderHtml::PREVIEW_MARKER, $html);
        $this->assertStringContainsString('window.__FPB_PREVIEW__=true', $html);
        $this->assertStringContainsString('/components/_sdk/featherpanel-plugin.js', $html);
        $this->assertStringContainsString('id="fpb-config"', $html);
    }

    public function testClassNameAndTableNameHelpers(): void
    {
        $this->assertSame('HelloWorld', PluginBuilderGenerator::className('hello world'));
        $this->assertSame('featherpanel_demo_players', PluginBuilderGenerator::tableName('demo', 'players'));
        $this->assertSame('server', PluginBuilderGenerator::widgetArea('server-console'));
        $this->assertSame('admin', PluginBuilderGenerator::widgetArea('admin-users'));
        $this->assertSame('client', PluginBuilderGenerator::widgetArea('dashboard'));
    }

    public function testSnippetErrorsCatchInvalidPhp(): void
    {
        $errors = PluginBuilderGenerator::snippetErrors('echo "unterminated;', 'custom code');
        $this->assertNotEmpty($errors);
        $this->assertSame([], PluginBuilderGenerator::snippetErrors('return 1;', 'custom code'));
    }

    public function testCatalogExposesComponentsAndPresets(): void
    {
        $catalog = PluginBuilderCatalog::all();
        $this->assertSame(PluginBuilderSpec::VERSION, $catalog['version']);
        $ids = array_column($catalog['components'], 'id');
        foreach (['section', 'grid', 'heading', 'text', 'stat', 'badges', 'table', 'keyvalue', 'alert', 'divider', 'spacer', 'code', 'embed', 'button', 'form', 'toggle', 'select'] as $type) {
            $this->assertContains($type, $ids);
        }
        $presetIds = array_column($catalog['presets'], 'id');
        $this->assertContains('blank', $presetIds);
        $this->assertContains('admin_dashboard', $presetIds);
        $this->assertNotEmpty($catalog['events']);
        $this->assertNotEmpty($catalog['widget_pages']);
        $this->assertNotEmpty($catalog['widget_locations']);
    }
}
