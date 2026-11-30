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
use App\Plugins\Builder\PluginBuilderCatalog;
use App\Plugins\Builder\PluginBuilderInstaller;
use App\Controllers\Admin\CloudPluginsController;
use App\Plugins\Builder\PluginBuilderConflictException;
use App\Plugins\Builder\PluginBuilderNotFoundException;

class PluginBuilderInstallerTest extends TestCase
{
    private string $addons;

    protected function setUp(): void
    {
        $this->addons = sys_get_temp_dir() . '/fpb-test-addons-' . bin2hex(random_bytes(4));
        mkdir($this->addons, 0755, true);
    }

    protected function tearDown(): void
    {
        PluginBuilderInstaller::rrmdir($this->addons);
    }

    public function testInspectAndLoadSpecRoundTrip(): void
    {
        $installer = new PluginBuilderInstaller($this->addons);
        $spec = PluginBuilderSpec::normalize(PluginBuilderCatalog::preset('blank')['spec']);
        $generated = App\Plugins\Builder\PluginBuilderGenerator::generate($spec);
        $dir = $this->addons . '/blankplugin';
        mkdir($dir, 0755, true);
        $installer->writeFiles($dir, $generated['files']);

        $info = $installer->inspect('blankplugin');
        $this->assertNotNull($info);
        $this->assertTrue($info['exists']);
        $this->assertTrue($info['has_builder']);

        $loaded = $installer->loadSpec('blankplugin');
        $this->assertIsArray($loaded);
        $this->assertSame('blankplugin', $loaded['meta']['identifier']);
        $this->assertArrayHasKey('builder.json', $installer->readFiles('blankplugin'));
    }

    public function testStageRefusesNonBuilderPlugin(): void
    {
        mkdir($this->addons . '/blankplugin', 0755, true);
        file_put_contents($this->addons . '/blankplugin/conf.yml', "plugin:\n  identifier: blankplugin\n");
        $installer = new PluginBuilderInstaller($this->addons);
        $spec = PluginBuilderSpec::normalize(PluginBuilderCatalog::preset('blank')['spec']);

        $this->expectException(PluginBuilderConflictException::class);
        $installer->stage($spec, false);
    }

    public function testStageWritesFilesAndExportCreatesArchive(): void
    {
        $installer = new PluginBuilderInstaller($this->addons);
        $spec = PluginBuilderSpec::normalize(PluginBuilderCatalog::preset('command_runner')['spec']);
        $staged = $installer->stage($spec, false);
        $this->assertDirectoryExists($staged['dir']);
        $this->assertFileExists($staged['dir'] . '/builder.json');
        $this->assertFileExists($staged['dir'] . '/conf.yml');
        $this->assertContains('builder.json', $staged['files']);

        $export = $installer->export($spec);
        $this->assertSame('cmdrunner.fpa', $export['filename']);
        $this->assertNotSame('', $export['contents']);
        $this->assertContains('conf.yml', $export['entries']);
        $this->assertContains('builder.json', $export['entries']);

        $archive = $this->addons . '/out.fpa';
        file_put_contents($archive, $export['contents']);
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($archive) === true);
        $zip->setPassword(CloudPluginsController::PASSWORD);
        $conf = $zip->getFromName('conf.yml');
        $zip->close();
        $this->assertIsString($conf);
        $this->assertStringContainsString('cmdrunner', $conf);

        PluginBuilderInstaller::rrmdir($staged['dir']);
    }

    public function testExportInstalledMissingPluginThrows(): void
    {
        $installer = new PluginBuilderInstaller($this->addons);
        $this->expectException(PluginBuilderNotFoundException::class);
        $installer->export(null, 'missingplugin');
    }

    public function testSafeJoinRejectsTraversal(): void
    {
        $installer = new PluginBuilderInstaller($this->addons);
        $this->expectException(InvalidArgumentException::class);
        $installer->writeFiles($this->addons, ['../outside.txt' => 'nope']);
    }

    public function testFileTreeSortsAndTagsLanguage(): void
    {
        $tree = PluginBuilderInstaller::fileTree([
            'conf.yml' => "plugin: {}\n",
            'Src.php' => "<?php\n",
        ]);
        $this->assertSame(['Src.php', 'conf.yml'], array_column($tree, 'path'));
        $this->assertSame('php', $tree[0]['language']);
        $this->assertSame('yaml', $tree[1]['language']);
    }

    public function testInspectRejectsUnsafeIdentifier(): void
    {
        $installer = new PluginBuilderInstaller($this->addons);
        $this->assertNull($installer->inspect('../etc'));
        $this->assertNull($installer->inspect('AB'));
    }

    public function testStageWritesIncrementalMigrationWhenSchemaGrows(): void
    {
        $installer = new PluginBuilderInstaller($this->addons);
        $initial = PluginBuilderSpec::normalize([
            'meta' => ['identifier' => 'schemaplug', 'name' => 'Schema Plug', 'version' => '1.0.0'],
            'tables' => [[
                'name' => 'items',
                'timestamps' => true,
                'columns' => [['name' => 'name', 'type' => 'varchar', 'length' => 191]],
            ]],
        ]);
        $generated = App\Plugins\Builder\PluginBuilderGenerator::generate($initial);
        $dir = $this->addons . '/schemaplug';
        mkdir($dir, 0755, true);
        $installer->writeFiles($dir, $generated['files']);
        $this->assertFileExists($dir . '/Migrations/001_schema.sql');
        $this->assertFileDoesNotExist($dir . '/Migrations/002_schema.sql');

        $updated = PluginBuilderSpec::normalize([
            'meta' => ['identifier' => 'schemaplug', 'name' => 'Schema Plug', 'version' => '1.1.0'],
            'tables' => [[
                'name' => 'items',
                'timestamps' => true,
                'columns' => [
                    ['name' => 'name', 'type' => 'varchar', 'length' => 191],
                    ['name' => 'qty', 'type' => 'int', 'nullable' => true],
                ],
            ]],
        ]);
        $staged = $installer->stage($updated, false);
        $this->assertContains('Migrations/002_schema.sql', $staged['migrations']);
        $this->assertFileExists($staged['dir'] . '/Migrations/001_schema.sql');
        $this->assertFileExists($staged['dir'] . '/Migrations/002_schema.sql');
        $sql = file_get_contents($staged['dir'] . '/Migrations/002_schema.sql');
        $this->assertIsString($sql);
        $this->assertStringContainsString('ALTER TABLE', $sql);
        $this->assertStringContainsString('`qty`', $sql);
        $this->assertSame([], $staged['migration_warnings']);

        PluginBuilderInstaller::rrmdir($staged['dir']);
    }

    public function testStageKeepsPreviousMigrationsAndReportsUnappliedDrops(): void
    {
        $installer = new PluginBuilderInstaller($this->addons);
        $initial = PluginBuilderSpec::normalize([
            'meta' => ['identifier' => 'schemaplug', 'name' => 'Schema Plug', 'version' => '1.0.0'],
            'tables' => [[
                'name' => 'items',
                'timestamps' => true,
                'columns' => [
                    ['name' => 'name', 'type' => 'varchar', 'length' => 191],
                    ['name' => 'legacy', 'type' => 'varchar', 'length' => 64],
                ],
            ]],
        ]);
        $generated = App\Plugins\Builder\PluginBuilderGenerator::generate($initial);
        $dir = $this->addons . '/schemaplug';
        mkdir($dir, 0755, true);
        $installer->writeFiles($dir, $generated['files']);
        file_put_contents($dir . '/Migrations/002_schema.sql', "-- already applied\n");

        $updated = PluginBuilderSpec::normalize([
            'meta' => ['identifier' => 'schemaplug', 'name' => 'Schema Plug', 'version' => '1.1.0'],
            'tables' => [[
                'name' => 'items',
                'timestamps' => true,
                'columns' => [['name' => 'name', 'type' => 'varchar', 'length' => 191]],
            ]],
        ]);
        $staged = $installer->stage($updated, false);
        $this->assertFileExists($staged['dir'] . '/Migrations/002_schema.sql');
        $this->assertSame("-- already applied\n", file_get_contents($staged['dir'] . '/Migrations/002_schema.sql'));
        $this->assertNotEmpty($staged['migration_warnings']);
        $this->assertTrue(str_contains(strtolower(implode(' ', $staged['migration_warnings'])), 'legacy'));
        $this->assertSame([], $staged['migrations']);

        PluginBuilderInstaller::rrmdir($staged['dir']);
    }
}
