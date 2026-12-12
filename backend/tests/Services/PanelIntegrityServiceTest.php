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

namespace App\Tests\Services;

use PHPUnit\Framework\TestCase;
use App\Services\PanelIntegrityService;

class PanelIntegrityServiceTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/fp_integrity_' . uniqid('', true);
        mkdir($this->root . '/app', 0755, true);
        mkdir($this->root . '/storage/config', 0755, true);
        file_put_contents($this->root . '/app/hello.php', "<?php echo 'ok';\n");
        file_put_contents($this->root . '/composer.json', "{\"name\":\"test/panel\"}\n");
    }

    protected function tearDown(): void
    {
        $this->rmTree($this->root);
    }

    private function rmTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $file) {
            $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
        }
        @rmdir($dir);
    }

    public function testConstants(): void
    {
        $this->assertSame('storage/config/panel_integrity_baseline.json', PanelIntegrityService::BASELINE_RELATIVE_PATH);
        $this->assertSame(8_388_608, PanelIntegrityService::MAX_FILE_BYTES);
    }

    public function testToRelativePathViaReflection(): void
    {
        $svc = new PanelIntegrityService($this->root);
        $method = new \ReflectionMethod(PanelIntegrityService::class, 'toRelativePath');

        $abs = $this->root . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'hello.php';
        $this->assertSame('app/hello.php', $method->invoke($svc, $abs));
    }

    public function testCompareToBaselineDetectsMatchModifiedMissingExtra(): void
    {
        $svc = new PanelIntegrityService($this->root);
        $method = new \ReflectionMethod(PanelIntegrityService::class, 'compareToBaseline');

        $scanned = [
            ['path' => 'app/a.php', 'sha256' => 'aaa', 'bytes' => 1],
            ['path' => 'app/b.php', 'sha256' => 'changed', 'bytes' => 2],
            ['path' => 'app/extra.php', 'sha256' => 'eee', 'bytes' => 3],
        ];
        $baseline = [
            'app/a.php' => 'aaa',
            'app/b.php' => 'bbb',
            'app/missing.php' => 'mmm',
        ];

        $cmp = $method->invoke($svc, $scanned, $baseline);
        $this->assertSame(1, $cmp['matches']);
        $this->assertCount(1, $cmp['modified']);
        $this->assertSame('app/b.php', $cmp['modified'][0]['path']);
        $this->assertSame('bbb', $cmp['modified'][0]['expected']);
        $this->assertSame('changed', $cmp['modified'][0]['actual']);
        $this->assertSame([['path' => 'app/missing.php', 'expected' => 'mmm']], $cmp['missing']);
        $this->assertSame([['path' => 'app/extra.php', 'actual' => 'eee']], $cmp['extra']);
    }

    public function testCompareToBaselineReturnsNullWhenBaselineEmpty(): void
    {
        $svc = new PanelIntegrityService($this->root);
        $method = new \ReflectionMethod(PanelIntegrityService::class, 'compareToBaseline');

        $this->assertNull($method->invoke($svc, [], null));
        $this->assertNull($method->invoke($svc, [], []));
    }

    public function testRunScansTempAppTreeAndWritesBaseline(): void
    {
        $svc = new PanelIntegrityService($this->root);
        $result = $svc->run(true);

        $this->assertGreaterThanOrEqual(1, $result['files_scanned']);
        $this->assertSame('backend', $result['app_root_label']);
        $this->assertFalse($result['baseline_present']);
        $this->assertNull($result['comparison']);

        $paths = array_column($result['files'], 'path');
        $this->assertContains('app/hello.php', $paths);
        $this->assertContains('composer.json', $paths);

        $svc->writeBaselineFromScan($result['files']);
        $baselinePath = $this->root . '/storage/config/panel_integrity_baseline.json';
        $this->assertFileExists($baselinePath);

        $again = $svc->run(false);
        $this->assertTrue($again['baseline_present']);
        $this->assertNotNull($again['comparison']);
        $this->assertSame($again['files_scanned'], $again['comparison']['matches']);
        $this->assertSame([], $again['files']);
        $this->assertSame([], $again['comparison']['modified']);
        $this->assertSame([], $again['comparison']['missing']);
        $this->assertSame([], $again['comparison']['extra']);
    }

    public function testLoadBaselineMetaParsesValidAndRejectsCorrupt(): void
    {
        $svc = new PanelIntegrityService($this->root);
        $method = new \ReflectionMethod(PanelIntegrityService::class, 'loadBaselineMeta');

        $empty = $method->invoke($svc);
        $this->assertFalse($empty['present']);
        $this->assertNull($empty['files']);

        $path = $this->root . '/storage/config/panel_integrity_baseline.json';
        file_put_contents($path, json_encode([
            'created_at' => '2026-01-01T00:00:00Z',
            'panel_version' => '1.2.3',
            'files' => [
                'app/hello.php' => 'abc',
                'bad' => 12,
                'win\\path.php' => 'def',
            ],
        ]));

        $meta = $method->invoke($svc);
        $this->assertTrue($meta['present']);
        $this->assertSame('2026-01-01T00:00:00Z', $meta['created_at']);
        $this->assertSame('1.2.3', $meta['panel_version']);
        $this->assertSame(['app/hello.php' => 'abc', 'win/path.php' => 'def'], $meta['files']);

        file_put_contents($path, '{not-json');
        $corrupt = $method->invoke($svc);
        $this->assertTrue($corrupt['present']);
        $this->assertNull($corrupt['files']);
    }

    public function testFromEnvironmentReturnsServiceWithAppRoot(): void
    {
        $svc = PanelIntegrityService::fromEnvironment();
        $this->assertInstanceOf(PanelIntegrityService::class, $svc);
        $ref = new \ReflectionProperty(PanelIntegrityService::class, 'appRoot');
        $this->assertNotSame('', $ref->getValue($svc));
    }

    public function testWriteBaselineRequiresConfigDir(): void
    {
        $orphan = sys_get_temp_dir() . '/fp_integrity_missing_' . uniqid('', true);
        mkdir($orphan, 0755, true);
        $svc = new PanelIntegrityService($orphan);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('storage/config directory does not exist');
        try {
            $svc->writeBaselineFromScan([]);
        } finally {
            @rmdir($orphan);
        }
    }

    public function testSkippedLargeFilesAreReported(): void
    {
        $big = $this->root . '/app/huge.bin';
        $fh = fopen($big, 'wb');
        ftruncate($fh, PanelIntegrityService::MAX_FILE_BYTES + 1);
        fclose($fh);

        $result = (new PanelIntegrityService($this->root))->run(true);
        $this->assertNotEmpty($result['skipped_large_files']);
        $this->assertSame('app/huge.bin', $result['skipped_large_files'][0]['path']);
        $this->assertGreaterThan(PanelIntegrityService::MAX_FILE_BYTES, $result['skipped_large_files'][0]['bytes']);
    }
}
