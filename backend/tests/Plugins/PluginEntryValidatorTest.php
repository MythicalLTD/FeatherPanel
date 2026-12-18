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

use App\App;
use PHPUnit\Framework\TestCase;
use App\Plugins\PluginEntryValidator;

class PluginEntryValidatorTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        if (!defined('APP_DEBUG')) {
            define('APP_DEBUG', false);
        }
        // Soft/test boot — required only when validatePackage reaches isConfigValid.
        App::getInstance(false, true, true);

        $this->tmp = sys_get_temp_dir() . '/fp-entry-' . uniqid('', true);
        mkdir($this->tmp, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->rmTree($this->tmp);
    }

    public function testMissingConfFails(): void
    {
        $result = PluginEntryValidator::validatePackage($this->tmp);
        $this->assertFalse($result['valid']);
        $this->assertSame(['Missing conf.yml'], $result['errors']);
        $this->assertNull($result['identifier']);
        $this->assertNull($result['entry_class']);
    }

    public function testInvalidYamlFails(): void
    {
        file_put_contents($this->tmp . '/conf.yml', "plugin:\n  name: [unterminated");
        $result = PluginEntryValidator::validatePackage($this->tmp);
        $this->assertFalse($result['valid']);
        $this->assertStringContainsString('Failed to parse conf.yml', $result['errors'][0] ?? '');
    }

    public function testIncompleteConfigFails(): void
    {
        file_put_contents($this->tmp . '/conf.yml', "plugin:\n  name: OnlyName\n");
        $result = PluginEntryValidator::validatePackage($this->tmp);
        $this->assertFalse($result['valid']);
        $this->assertContains('Invalid or incomplete plugin configuration in conf.yml', $result['errors']);
    }

    public function testIdentifierMismatchAndMissingEntryClass(): void
    {
        $this->writeValidConf('entryplug', 'EntryPlug');
        $result = PluginEntryValidator::validatePackage($this->tmp, 'otherplug');
        $this->assertFalse($result['valid']);
        $this->assertTrue(
            (bool) array_filter(
                $result['errors'],
                static fn (string $e): bool => str_contains($e, 'does not match expected')
            )
        );
    }

    public function testValidPackageWithMatchingEntryClass(): void
    {
        $this->writeValidConf('entryplug', 'EntryPlug');
        file_put_contents($this->tmp . '/EntryPlug.php', <<<'PHP'
<?php
namespace App\Addons\entryplug;

use App\Plugins\AppPlugin;

class EntryPlug implements AppPlugin
{
    public static function processEvents(\App\Plugins\PluginEvents $event): void {}
    public static function pluginInstall(): void {}
    public static function pluginUninstall(): void {}
}
PHP);

        $result = PluginEntryValidator::validatePackage($this->tmp);
        $this->assertTrue($result['valid'], implode('; ', $result['errors']));
        $this->assertSame('entryplug', $result['identifier']);
        $this->assertSame('App\\Addons\\entryplug\\EntryPlug', $result['entry_class']);
    }

    public function testWrongNamespaceIsRejected(): void
    {
        $this->writeValidConf('entryplug', 'EntryPlug');
        file_put_contents($this->tmp . '/EntryPlug.php', <<<'PHP'
<?php
namespace App\Addons\wrongns;

use App\Plugins\AppPlugin;

class EntryPlug implements AppPlugin
{
    public static function processEvents(\App\Plugins\PluginEvents $event): void {}
    public static function pluginInstall(): void {}
    public static function pluginUninstall(): void {}
}
PHP);

        $result = PluginEntryValidator::validatePackage($this->tmp);
        $this->assertFalse($result['valid']);
        $this->assertTrue(
            (bool) array_filter(
                $result['errors'],
                static fn (string $e): bool => str_contains($e, 'namespace')
            )
        );
    }

    public function testDiscoversSingleAppPluginWhenNameFileMissing(): void
    {
        $this->writeValidConf('entryplug', 'WrongName');
        file_put_contents($this->tmp . '/ActualEntry.php', <<<'PHP'
<?php
namespace App\Addons\entryplug;

use App\Plugins\AppPlugin;

class ActualEntry implements AppPlugin
{
    public static function processEvents(\App\Plugins\PluginEvents $event): void {}
    public static function pluginInstall(): void {}
    public static function pluginUninstall(): void {}
}
PHP);

        $result = PluginEntryValidator::validatePackage($this->tmp);
        $this->assertTrue($result['valid'], implode('; ', $result['errors']));
        $this->assertSame('App\\Addons\\entryplug\\ActualEntry', $result['entry_class']);
    }

    private function writeValidConf(string $identifier, string $name): void
    {
        $yaml = <<<YAML
plugin:
  name: {$name}
  identifier: {$identifier}
  description: Entry validator fixture
  flags:
    - hasEvents
  version: 1.0.0
  target: v2
  author:
    - Tests
  icon: https://example.com/icon.png
  dependencies: []
  requiredConfigs: []
YAML;
        file_put_contents($this->tmp . '/conf.yml', $yaml);
    }

    private function rmTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_dir($path)) {
                $this->rmTree($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
