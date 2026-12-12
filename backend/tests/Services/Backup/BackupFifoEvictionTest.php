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

namespace App\Tests\Services\Backup;

use App\App;
use PHPUnit\Framework\TestCase;
use App\Config\ConfigInterface;
use App\Services\Backup\BackupFifoEviction;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Pure override + retention meta resolution. evictOldest* (Wings/Proxmox/DB) is skipped.
 */
class BackupFifoEvictionTest extends TestCase
{
    private ?string $savedRetentionMode = null;

    protected function setUp(): void
    {
        new App(false, false, true);
        $this->savedRetentionMode = App::getInstance(true)->getConfig()->getSetting(
            ConfigInterface::SERVER_BACKUP_RETENTION_MODE,
            BackupFifoEviction::MODE_HARD_LIMIT
        );
    }

    protected function tearDown(): void
    {
        App::getInstance(true)->getConfig()->setSetting(
            ConfigInterface::SERVER_BACKUP_RETENTION_MODE,
            $this->savedRetentionMode ?? BackupFifoEviction::MODE_HARD_LIMIT
        );
    }

    /**
     * @return iterable<string, array{mixed, ?string}>
     */
    public static function overrideCases(): iterable
    {
        yield 'null' => [null, null];
        yield 'int' => [1, null];
        yield 'empty' => ['', null];
        yield 'whitespace' => ['   ', null];
        yield 'inherit' => ['inherit', null];
        yield 'Inherit' => ['Inherit', null];
        yield 'panel' => ['panel', null];
        yield 'PANEL' => ['PANEL', null];
        yield 'unknown' => ['rolling', null];
        yield 'fifo' => [BackupFifoEviction::MODE_FIFO_ROLLING, BackupFifoEviction::MODE_FIFO_ROLLING];
        yield 'fifo padded' => ['  fifo_rolling  ', BackupFifoEviction::MODE_FIFO_ROLLING];
        yield 'hard' => [BackupFifoEviction::MODE_HARD_LIMIT, BackupFifoEviction::MODE_HARD_LIMIT];
        yield 'hard padded' => [' hard_limit ', BackupFifoEviction::MODE_HARD_LIMIT];
    }

    #[DataProvider('overrideCases')]
    public function testNormalizeEntityOverride(mixed $value, ?string $expected): void
    {
        $this->assertSame($expected, BackupFifoEviction::normalizeEntityOverride($value));
    }

    public function testRetentionMetaUsesPanelWhenNoOverride(): void
    {
        $this->setPanelMode(BackupFifoEviction::MODE_HARD_LIMIT);

        $meta = BackupFifoEviction::retentionMetaForServer([]);
        $this->assertSame(BackupFifoEviction::MODE_HARD_LIMIT, $meta['panel_backup_retention_mode']);
        $this->assertNull($meta['backup_retention_mode_override']);
        $this->assertSame(BackupFifoEviction::MODE_HARD_LIMIT, $meta['effective_backup_retention_mode']);
        $this->assertFalse($meta['fifo_rolling_enabled']);
        $this->assertFalse(BackupFifoEviction::isFifoRollingForServer([]));

        $vm = BackupFifoEviction::retentionMetaForVm(['backup_retention_mode' => 'inherit']);
        $this->assertNull($vm['backup_retention_mode_override']);
        $this->assertSame(BackupFifoEviction::MODE_HARD_LIMIT, $vm['effective_backup_retention_mode']);
        $this->assertFalse(BackupFifoEviction::isFifoRollingForVm(['backup_retention_mode' => '']));
    }

    public function testRetentionMetaOverrideWinsOverPanel(): void
    {
        $this->setPanelMode(BackupFifoEviction::MODE_HARD_LIMIT);

        $server = ['backup_retention_mode' => BackupFifoEviction::MODE_FIFO_ROLLING];
        $meta = BackupFifoEviction::retentionMetaForServer($server);
        $this->assertSame(BackupFifoEviction::MODE_HARD_LIMIT, $meta['panel_backup_retention_mode']);
        $this->assertSame(BackupFifoEviction::MODE_FIFO_ROLLING, $meta['backup_retention_mode_override']);
        $this->assertSame(BackupFifoEviction::MODE_FIFO_ROLLING, $meta['effective_backup_retention_mode']);
        $this->assertTrue($meta['fifo_rolling_enabled']);
        $this->assertTrue(BackupFifoEviction::isFifoRollingForServer($server));

        $this->setPanelMode(BackupFifoEviction::MODE_FIFO_ROLLING);
        $instance = ['backup_retention_mode' => BackupFifoEviction::MODE_HARD_LIMIT];
        $vm = BackupFifoEviction::retentionMetaForVm($instance);
        $this->assertSame(BackupFifoEviction::MODE_FIFO_ROLLING, $vm['panel_backup_retention_mode']);
        $this->assertSame(BackupFifoEviction::MODE_HARD_LIMIT, $vm['backup_retention_mode_override']);
        $this->assertSame(BackupFifoEviction::MODE_HARD_LIMIT, $vm['effective_backup_retention_mode']);
        $this->assertFalse($vm['fifo_rolling_enabled']);
        $this->assertFalse(BackupFifoEviction::isFifoRollingForVm($instance));
    }

    public function testPanelFifoRollingWithoutOverride(): void
    {
        $this->setPanelMode(BackupFifoEviction::MODE_FIFO_ROLLING);

        $meta = BackupFifoEviction::retentionMetaForServer([]);
        $this->assertSame(BackupFifoEviction::MODE_FIFO_ROLLING, $meta['panel_backup_retention_mode']);
        $this->assertSame(BackupFifoEviction::MODE_FIFO_ROLLING, $meta['effective_backup_retention_mode']);
        $this->assertTrue($meta['fifo_rolling_enabled']);
        $this->assertTrue(BackupFifoEviction::isFifoRollingForServer([]));
        $this->assertTrue(BackupFifoEviction::isFifoRollingForVm([]));
    }

    public function testGetPanelRetentionModeFallsBackToHardLimit(): void
    {
        $this->setPanelMode('not_a_mode');
        $this->assertSame(BackupFifoEviction::MODE_HARD_LIMIT, BackupFifoEviction::getPanelRetentionMode());
    }

    private function setPanelMode(string $mode): void
    {
        App::getInstance(true)->getConfig()->setSetting(ConfigInterface::SERVER_BACKUP_RETENTION_MODE, $mode);
    }
}
