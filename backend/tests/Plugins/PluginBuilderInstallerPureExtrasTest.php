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
use App\Plugins\Builder\PluginBuilderInstaller;

class PluginBuilderInstallerPureExtrasTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/fpb-pure-' . bin2hex(random_bytes(4));
        mkdir($this->tmp, 0755, true);
    }

    protected function tearDown(): void
    {
        PluginBuilderInstaller::rrmdir($this->tmp);
    }

    public function testIsSafeIdentifierRejectsBadShapesWithoutApp(): void
    {
        $installer = new PluginBuilderInstaller($this->tmp);
        $this->assertFalse($installer->isSafeIdentifier(''));
        $this->assertFalse($installer->isSafeIdentifier('A'));
        $this->assertFalse($installer->isSafeIdentifier('Bad-Id'));
        $this->assertFalse($installer->isSafeIdentifier('1bad'));
        $this->assertFalse($installer->isSafeIdentifier('has space'));
        $this->assertTrue($installer->isSafeIdentifier('my_plugin'));
        $this->assertTrue($installer->isSafeIdentifier('ab'));
    }

    public function testCollectFilesSkipsStorageAndCapsLargeFiles(): void
    {
        file_put_contents($this->tmp . '/conf.yml', "plugin: {}\n");
        mkdir($this->tmp . '/Storage', 0755, true);
        file_put_contents($this->tmp . '/Storage/secret.bin', 'secret');
        mkdir($this->tmp . '/Src', 0755, true);
        file_put_contents($this->tmp . '/Src/Main.php', "<?php\n");

        $big = $this->tmp . '/big.txt';
        file_put_contents($big, str_repeat('x', 50));

        $files = PluginBuilderInstaller::collectFiles($this->tmp, 10);
        $this->assertArrayHasKey('conf.yml', $files);
        $this->assertArrayHasKey('Src/Main.php', $files);
        $this->assertArrayNotHasKey('Storage/secret.bin', $files);
        $this->assertArrayHasKey('big.txt', $files);
        $this->assertStringContainsString('too large', $files['big.txt']);
    }

    public function testRrmdirIsNoopForMissingPath(): void
    {
        PluginBuilderInstaller::rrmdir($this->tmp . '/does-not-exist');
        $this->assertDirectoryExists($this->tmp);
    }

    public function testFileTreeLanguageMappingCoversCommonExts(): void
    {
        $tree = PluginBuilderInstaller::fileTree([
            'z.md' => '#',
            'a.php' => '<?php',
            'b.yml' => 'x: 1',
            'c.yaml' => 'y: 2',
            'd.json' => '{}',
            'e.sql' => 'SELECT 1',
            'f.html' => '<p>',
            'g.js' => '1',
            'h.css' => 'a{}',
            'i.bin' => 'x',
        ]);
        $byPath = [];
        foreach ($tree as $row) {
            $byPath[$row['path']] = $row['language'];
        }
        $this->assertSame('php', $byPath['a.php']);
        $this->assertSame('yaml', $byPath['b.yml']);
        $this->assertSame('yaml', $byPath['c.yaml']);
        $this->assertSame('json', $byPath['d.json']);
        $this->assertSame('sql', $byPath['e.sql']);
        $this->assertSame('html', $byPath['f.html']);
        $this->assertSame('javascript', $byPath['g.js']);
        $this->assertSame('css', $byPath['h.css']);
        $this->assertSame('markdown', $byPath['z.md']);
        $this->assertSame('text', $byPath['i.bin']);
        $paths = array_column($tree, 'path');
        $sorted = $paths;
        sort($sorted);
        $this->assertSame($sorted, $paths);
    }

    public function testAddonsDirUsesConstructorOverride(): void
    {
        $installer = new PluginBuilderInstaller($this->tmp);
        $this->assertSame($this->tmp, $installer->addonsDir());
    }
}
