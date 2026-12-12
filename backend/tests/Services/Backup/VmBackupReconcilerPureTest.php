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

use PHPUnit\Framework\TestCase;
use App\Services\Backup\VmBackupReconciler;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Pure stale / archive-match helpers (Proxmox + PDO paths skipped).
 */
class VmBackupReconcilerPureTest extends TestCase
{
    public function testReconcileReturnsUnchangedWhenNotARunningBackup(): void
    {
        $wrongType = ['task_type' => 'migrate', 'status' => 'running', 'task_id' => 't1'];
        $this->assertSame($wrongType, VmBackupReconciler::reconcile($wrongType));

        $done = ['task_type' => 'backup', 'status' => 'completed', 'task_id' => 't2'];
        $this->assertSame($done, VmBackupReconciler::reconcile($done));

        $failed = ['task_type' => 'backup', 'status' => 'failed', 'task_id' => 't3'];
        $this->assertSame($failed, VmBackupReconciler::reconcile($failed));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, bool}>
     */
    public static function missingArchiveCases(): iterable
    {
        yield 'completed empty volid' => [['status' => 'completed', 'volid' => ''], true];
        yield 'completed pending volid' => [['status' => 'completed', 'volid' => 'pending'], true];
        yield 'completed real volid' => [['status' => 'completed', 'volid' => 'nas:backup/real.vma.zst'], false];
        yield 'pending' => [['status' => 'pending', 'volid' => 'pending'], false];
        yield 'running' => [['status' => 'running', 'volid' => ''], false];
        yield 'failed' => [['status' => 'failed', 'volid' => ''], false];
    }

    /**
     * @param array<string, mixed> $backup
     */
    #[DataProvider('missingArchiveCases')]
    public function testHasMissingArchive(array $backup, bool $expected): void
    {
        $this->assertSame($expected, VmBackupReconciler::hasMissingArchive($backup));
    }

    public function testIsStaleForPendingRunningOrMissingArchive(): void
    {
        $old = '2026-08-31 12:00:00';
        $this->assertTrue(VmBackupReconciler::isStale(['status' => 'pending', 'created_at' => $old]));
        $this->assertTrue(VmBackupReconciler::isStale(['status' => 'running', 'created_at' => $old]));
        $this->assertTrue(VmBackupReconciler::isStale(['status' => 'completed', 'volid' => '', 'created_at' => $old]));
        $this->assertTrue(VmBackupReconciler::isStale(['status' => 'completed', 'volid' => 'pending', 'created_at' => $old]));

        $this->assertFalse(VmBackupReconciler::isStale([
            'status' => 'completed',
            'volid' => 'nas:backup/real.vma.zst',
            'created_at' => $old,
        ]));
        $this->assertFalse(VmBackupReconciler::isStale([
            'status' => 'pending',
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]));
        $this->assertFalse(VmBackupReconciler::isStale(['status' => 'pending']));
    }

    public function testMatchArchiveAcceptsLxcAndPlainStringLogs(): void
    {
        $archive = [
            'vmid' => 50,
            'storage' => 'local',
            'volid' => 'local:backup/vzdump-lxc-50-2026_01_02-03_04_05.tar.zst',
        ];
        $logs = ["INFO: creating archive '/var/lib/vz/dump/vzdump-lxc-50-2026_01_02-03_04_05.tar.zst'"];
        $this->assertSame($archive, VmBackupReconciler::matchArchive($logs, [$archive], 50));
    }

    public function testMatchArchiveRejectsAmbiguousOrWrongBasename(): void
    {
        $a = ['vmid' => 10, 'storage' => 'nas', 'volid' => 'nas:backup/vzdump-qemu-10-a.vma.zst'];
        $b = ['vmid' => 10, 'storage' => 'nas', 'volid' => 'nas:backup/vzdump-qemu-10-b.vma.zst'];
        $logs = [['t' => 'vzdump-qemu-10-a.vma.zst and also vzdump-qemu-10-b.vma.zst']];

        $this->assertNull(VmBackupReconciler::matchArchive($logs, [$a, $b], 10));
        $this->assertNull(VmBackupReconciler::matchArchive(
            [['t' => 'vzdump-qemu-10-a.vma.zst']],
            [['vmid' => 10, 'storage' => 'nas', 'volid' => 'nas:backup/other.vma.zst']],
            10
        ));
        $this->assertNull(VmBackupReconciler::matchArchive(
            [['t' => 'vzdump-qemu-10-a.vma.zst']],
            [['vmid' => 10, 'volid' => 'nas:backup/vzdump-qemu-10-a.vma.zst']],
            10
        ));
    }

    public function testMatchArchiveIgnoresOtherVmidsInListing(): void
    {
        $wanted = ['vmid' => 103, 'storage' => 'nas', 'volid' => 'nas:backup/vzdump-qemu-103-x.vma.zst'];
        $other = ['vmid' => 99, 'storage' => 'nas', 'volid' => 'nas:backup/vzdump-qemu-103-x.vma.zst'];
        $logs = [['t' => "creating vzdump archive 'vzdump-qemu-103-x.vma.zst'"]];
        $this->assertSame($wanted, VmBackupReconciler::matchArchive($logs, [$other, $wanted], 103));
    }
}
