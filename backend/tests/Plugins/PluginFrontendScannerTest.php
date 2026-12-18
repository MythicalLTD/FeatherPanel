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

use App\Plugins\PluginHelper;
use App\Plugins\ObsoleteAddons;
use PHPUnit\Framework\TestCase;
use App\Plugins\PluginFrontendScanner;

class PluginFrontendScannerTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/fp-scanner-' . uniqid('', true);
        mkdir($this->tmp, 0777, true);
        PluginHelper::setPluginsDir($this->tmp);
    }

    protected function tearDown(): void
    {
        PluginHelper::setPluginsDir(null);
        $this->rmTree($this->tmp);
    }

    public function testComponentPublicUrlEncodesPluginAndKeepsRelativePath(): void
    {
        $this->assertSame(
            '/components/my_plugin/Frontend/page.json',
            PluginFrontendScanner::componentPublicUrl('my_plugin', 'Frontend/page.json')
        );
        $this->assertSame(
            '/components/my_plugin/assets/app.js',
            PluginFrontendScanner::componentPublicUrl('my_plugin', '\\assets\\app.js')
        );
        $this->assertSame(
            '/components/' . rawurlencode('weird name') . '/x',
            PluginFrontendScanner::componentPublicUrl('weird name', '/x')
        );
    }

    public function testGetAddonsDirUsesPluginHelperOverride(): void
    {
        $this->assertSame($this->tmp, PluginFrontendScanner::getAddonsDir());
    }

    public function testListPluginIdentifiersSkipsFilesAndObsolete(): void
    {
        mkdir($this->tmp . '/alpha');
        mkdir($this->tmp . '/beta');
        file_put_contents($this->tmp . '/notadir.txt', 'x');
        $obsolete = ObsoleteAddons::IDENTIFIERS[0];
        mkdir($this->tmp . '/' . $obsolete);

        $ids = PluginFrontendScanner::listPluginIdentifiers(true);
        sort($ids);
        $this->assertSame(['alpha', 'beta'], $ids);
        $this->assertNotContains($obsolete, $ids);
    }

    public function testReadJsonFileReturnsNullOnMissingOrInvalid(): void
    {
        mkdir($this->tmp . '/gamma');
        $this->assertNull(PluginFrontendScanner::readJsonFile('gamma', 'Frontend/missing.json'));

        file_put_contents($this->tmp . '/gamma/bad.json', '{not json');
        $this->assertNull(PluginFrontendScanner::readJsonFile('gamma', 'bad.json'));

        file_put_contents($this->tmp . '/gamma/empty.json', "  \n");
        $this->assertNull(PluginFrontendScanner::readJsonFile('gamma', 'empty.json'));

        file_put_contents($this->tmp . '/gamma/ok.json', '{"a":1,"b":["c"]}');
        $this->assertSame(['a' => 1, 'b' => ['c']], PluginFrontendScanner::readJsonFile('gamma', 'ok.json'));
    }

    public function testListPluginIdentifiersEmptyWhenDirMissing(): void
    {
        PluginHelper::setPluginsDir($this->tmp . '/does-not-exist');
        $this->assertSame([], PluginFrontendScanner::listPluginIdentifiers(true));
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
