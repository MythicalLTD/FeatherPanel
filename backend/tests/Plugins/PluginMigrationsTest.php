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

use App\Chat\Database;
use PHPUnit\Framework\TestCase;
use App\Plugins\PluginMigrations;

class PluginMigrationsTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/fp-plugin-mig-' . uniqid('', true);
        mkdir($this->tmpDir . '/Migrations', 0777, true);
        file_put_contents($this->tmpDir . '/Migrations/001_init.sql', 'SELECT 1;');
        file_put_contents($this->tmpDir . '/Migrations/002_next.sql', 'SELECT 2;');
        file_put_contents($this->tmpDir . '/Migrations/readme.txt', 'ignored');
    }

    protected function tearDown(): void
    {
        $files = glob($this->tmpDir . '/Migrations/*') ?: [];
        foreach ($files as $file) {
            @unlink($file);
        }
        @rmdir($this->tmpDir . '/Migrations');
        @rmdir($this->tmpDir);
    }

    public function testScriptKeyUsesAddonPrefix(): void
    {
        $this->assertSame('addon:demo:001_init.sql', PluginMigrations::scriptKey('demo', '001_init.sql'));
    }

    public function testListFilesReturnsSortedSqlOnly(): void
    {
        $files = PluginMigrations::listFiles('demo', $this->tmpDir);
        $this->assertSame(['001_init.sql', '002_next.sql'], $files);
    }

    public function testListFilesReturnsEmptyWhenDirectoryMissing(): void
    {
        $this->assertSame([], PluginMigrations::listFiles('demo', $this->tmpDir . '/missing'));
    }

    public function testPendingAndRunAgainstPanelDatabase(): void
    {
        try {
            $pdo = Database::getPdoConnection();
            $probe = $pdo->query('SELECT 1');
            if ($probe !== false) {
                $probe->fetchColumn();
                $probe->closeCursor();
            }
        } catch (Throwable $e) {
            $this->markTestSkipped('Database is not available: ' . $e->getMessage());
        }

        $identifier = 'testmig' . substr(sha1($this->tmpDir), 0, 8);
        $pdo = Database::getPdoConnection();
        $pdo->prepare('DELETE FROM featherpanel_migrations WHERE script LIKE :prefix')->execute([
            ':prefix' => 'addon:' . $identifier . ':%',
        ]);

        $pending = PluginMigrations::pending($identifier, $this->tmpDir, $pdo);
        $this->assertSame(['001_init.sql', '002_next.sql'], $pending);

        $result = PluginMigrations::run($identifier, $this->tmpDir, $pdo);
        $this->assertSame(2, $result['executed']);
        $this->assertSame(0, $result['failed']);
        $this->assertSame([], PluginMigrations::pending($identifier, $this->tmpDir, $pdo));

        $again = PluginMigrations::run($identifier, $this->tmpDir, $pdo);
        $this->assertSame(0, $again['executed']);
        $this->assertSame(2, $again['skipped']);

        $cleanup = PluginMigrations::cleanup($identifier, ['settings' => false, 'migrations' => true, 'tables' => false], $pdo);
        $this->assertSame(2, $cleanup['migrations']);
        $this->assertSame(['001_init.sql', '002_next.sql'], PluginMigrations::pending($identifier, $this->tmpDir, $pdo));

        $pdo->prepare('DELETE FROM featherpanel_migrations WHERE script LIKE :prefix')->execute([
            ':prefix' => 'addon:' . $identifier . ':%',
        ]);
    }

    public function testLikeEscapeEscapesWildcards(): void
    {
        $this->assertSame('demo\\_tools', PluginMigrations::likeEscape('demo_tools'));
        $this->assertSame('100\\%', PluginMigrations::likeEscape('100%'));
        $this->assertSame('a\\\\b', PluginMigrations::likeEscape('a\\b'));
    }
}
