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

namespace App\Tests\Services\Storage;

use PHPUnit\Framework\TestCase;
use App\Services\Backup\BackupAdapterResolver;
use App\Services\Storage\BackupStorageService;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Pure remote/resumable detection + download filename sanitizing (no S3/DB).
 */
class BackupStorageServicePureTest extends TestCase
{
    /**
     * @return iterable<string, array{array<string, mixed>, bool, bool}>
     */
    public static function diskCases(): iterable
    {
        yield 'wings' => [['disk' => BackupAdapterResolver::ADAPTER_WINGS], false, false];
        yield 'pbs' => [['disk' => BackupAdapterResolver::ADAPTER_PBS], false, false];
        yield 's3' => [['disk' => BackupAdapterResolver::ADAPTER_S3], true, false];
        yield 'S3 padded' => [['disk' => '  S3  '], true, false];
        yield 'resumable' => [['disk' => BackupAdapterResolver::ADAPTER_RESUMABLE], true, true];
        yield 'empty' => [[], false, false];
        yield 'missing disk' => [['disk' => null], false, false];
    }

    /**
     * @param array<string, mixed> $backup
     */
    #[DataProvider('diskCases')]
    public function testIsRemoteAndIsResumable(array $backup, bool $remote, bool $resumable): void
    {
        $this->assertSame($remote, BackupStorageService::isRemote($backup));
        $this->assertSame($resumable, BackupStorageService::isResumable($backup));
    }

    public function testDownloadNameSanitizesAndAppendsTarGz(): void
    {
        $this->assertSame('nightly.tar.gz', BackupStorageService::downloadName(['name' => 'nightly']));
        $this->assertSame('my_backup_01.tar.gz', BackupStorageService::downloadName(['name' => 'my backup/01']));
        $this->assertSame('a_b_c.tar.gz', BackupStorageService::downloadName(['name' => 'a@@b!!c']));
        $this->assertSame('keep.dots_and-dashes.tar.gz', BackupStorageService::downloadName([
            'name' => 'keep.dots_and-dashes',
        ]));
        $this->assertSame('backup.tar.gz', BackupStorageService::downloadName([]));
        $this->assertSame('backup.tar.gz', BackupStorageService::downloadName(['name' => null]));
    }
}
