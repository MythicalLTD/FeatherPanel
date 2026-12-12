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

use App\Services\Wings\Wings;
use PHPUnit\Framework\TestCase;
use App\Services\Wings\WingsConnection;
use App\Services\Backup\BackupAdapterResolver;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * normalizeStored / isPbs / toDaemonAdapter only — resolveDefault and listAvailableAdapters talk to Wings HTTP.
 */
class BackupAdapterResolverTest extends TestCase
{
    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function normalizeCases(): iterable
    {
        yield 'null' => [null, BackupAdapterResolver::ADAPTER_WINGS];
        yield 'empty' => ['', BackupAdapterResolver::ADAPTER_WINGS];
        yield 'unknown' => ['ftp', BackupAdapterResolver::ADAPTER_WINGS];
        yield 'wings' => ['wings', BackupAdapterResolver::ADAPTER_WINGS];
        yield 'WINGS padded' => ['  WINGS  ', BackupAdapterResolver::ADAPTER_WINGS];
        yield 'pbs' => ['pbs', BackupAdapterResolver::ADAPTER_PBS];
        yield 'proxmox kebab' => ['proxmox-backup-server', BackupAdapterResolver::ADAPTER_PBS];
        yield 'PBS upper' => ['PBS', BackupAdapterResolver::ADAPTER_PBS];
        yield 's3' => ['s3', BackupAdapterResolver::ADAPTER_S3];
        yield 'resumable' => ['resumable', BackupAdapterResolver::ADAPTER_RESUMABLE];
        yield 'ddup-bak' => ['ddup-bak', BackupAdapterResolver::ADAPTER_DDUP_BAK];
        yield 'btrfs' => ['btrfs', BackupAdapterResolver::ADAPTER_BTRFS];
        yield 'zfs' => ['zfs', BackupAdapterResolver::ADAPTER_ZFS];
        yield 'restic' => ['restic', BackupAdapterResolver::ADAPTER_RESTIC];
        yield 'kopia' => ['kopia', BackupAdapterResolver::ADAPTER_KOPIA];
    }

    #[DataProvider('normalizeCases')]
    public function testNormalizeStored(mixed $disk, string $expected): void
    {
        $this->assertSame($expected, BackupAdapterResolver::normalizeStored($disk));
    }

    public function testIsPbs(): void
    {
        $this->assertTrue(BackupAdapterResolver::isPbs('pbs'));
        $this->assertTrue(BackupAdapterResolver::isPbs('proxmox-backup-server'));
        $this->assertTrue(BackupAdapterResolver::isPbs(' PBS '));
        $this->assertFalse(BackupAdapterResolver::isPbs('wings'));
        $this->assertFalse(BackupAdapterResolver::isPbs('s3'));
        $this->assertFalse(BackupAdapterResolver::isPbs(null));
    }

    public function testToDaemonAdapterFeatherWingsMapsPbsNamesToPbs(): void
    {
        $wings = $this->wingsMock(false);

        $this->assertSame(
            BackupAdapterResolver::ADAPTER_PBS,
            BackupAdapterResolver::toDaemonAdapter(BackupAdapterResolver::ADAPTER_PBS, $wings)
        );
        $this->assertSame(
            BackupAdapterResolver::ADAPTER_PBS,
            BackupAdapterResolver::toDaemonAdapter(BackupAdapterResolver::ADAPTER_PROXMOX_BACKUP_SERVER, $wings)
        );
        $this->assertSame(
            BackupAdapterResolver::ADAPTER_S3,
            BackupAdapterResolver::toDaemonAdapter('s3', $wings)
        );
        $this->assertSame(
            BackupAdapterResolver::ADAPTER_WINGS,
            BackupAdapterResolver::toDaemonAdapter('wings', $wings)
        );
        $this->assertSame(
            BackupAdapterResolver::ADAPTER_RESTIC,
            BackupAdapterResolver::toDaemonAdapter('restic', $wings)
        );
    }

    public function testToDaemonAdapterWingsRsMapsPbsToProxmoxBackupServer(): void
    {
        $wings = $this->wingsMock(true);

        $this->assertSame(
            BackupAdapterResolver::ADAPTER_PROXMOX_BACKUP_SERVER,
            BackupAdapterResolver::toDaemonAdapter(BackupAdapterResolver::ADAPTER_PBS, $wings)
        );
        $this->assertSame(
            BackupAdapterResolver::ADAPTER_PROXMOX_BACKUP_SERVER,
            BackupAdapterResolver::toDaemonAdapter(BackupAdapterResolver::ADAPTER_PROXMOX_BACKUP_SERVER, $wings)
        );
        $this->assertSame(
            BackupAdapterResolver::ADAPTER_WINGS,
            BackupAdapterResolver::toDaemonAdapter('wings', $wings)
        );
        $this->assertSame(
            BackupAdapterResolver::ADAPTER_KOPIA,
            BackupAdapterResolver::toDaemonAdapter('kopia', $wings)
        );
    }

    private function wingsMock(bool $wingsRs): Wings
    {
        $connection = $this->createMock(WingsConnection::class);
        $connection->method('isWingsRs')->willReturn($wingsRs);

        $wings = $this->createMock(Wings::class);
        $wings->method('getConnection')->willReturn($connection);

        return $wings;
    }
}
