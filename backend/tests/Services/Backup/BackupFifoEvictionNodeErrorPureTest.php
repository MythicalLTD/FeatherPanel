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

use ReflectionMethod;
use PHPUnit\Framework\TestCase;
use App\Services\Backup\BackupFifoEviction;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Pure Wings missing-backup error matching + PBS snapshot extraction.
 */
class BackupFifoEvictionNodeErrorPureTest extends TestCase
{
    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function missingErrorCases(): iterable
    {
        yield 'requested backup was not found' => ['Requested backup was not found on node', true];
        yield 'backup was not found' => ['The backup was not found', true];
        yield 'backup not found' => ['backup not found', true];
        yield 'no such backup' => ['No such backup exists', true];
        yield 'unrelated' => ['connection refused', false];
        yield 'empty' => ['', false];
    }

    #[DataProvider('missingErrorCases')]
    public function testIsMissingBackupOnNodeError(string $error, bool $expected): void
    {
        $m = new ReflectionMethod(BackupFifoEviction::class, 'isMissingBackupOnNodeError');
        $this->assertSame($expected, $m->invoke(null, $error));
    }

    public function testPbsSnapshotForBackupRequiresPbsDiskAndChecksum(): void
    {
        $m = new ReflectionMethod(BackupFifoEviction::class, 'pbsSnapshotForBackup');

        $this->assertSame('ns/vm/snap', $m->invoke(null, [
            'disk' => 'pbs',
            'checksum' => ' ns/vm/snap ',
        ]));
        $this->assertSame('ns/vm/snap', $m->invoke(null, [
            'disk' => '  PBS  ',
            'checksum' => 'ns/vm/snap',
        ]));
        $this->assertNull($m->invoke(null, [
            'disk' => 'pbs',
            'checksum' => '  ',
        ]));
        $this->assertNull($m->invoke(null, [
            'disk' => 'wings',
            'checksum' => 'ns/vm/snap',
        ]));
        $this->assertNull($m->invoke(null, [
            'disk' => 'proxmox-backup-server',
            'checksum' => 'ns/vm/snap',
        ]));
        $this->assertNull($m->invoke(null, []));
    }
}
