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
use App\Services\Backup\BackupAdapterResolver;
use App\Services\Backup\ServerFromBackupService;
use App\Services\Backup\ServerFromBackupException;

/**
 * Pure early guards for delete/download + present/prefill without Node/DB lookups.
 */
class ServerFromBackupGuardsPureTest extends TestCase
{
    public function testDeleteKeptRejectsNonKeptAndLocked(): void
    {
        try {
            ServerFromBackupService::deleteKept([
                'server_id' => 5,
                'kept_at' => '2026-01-01 00:00:00',
                'id' => 1,
            ]);
            $this->fail('expected not kept');
        } catch (ServerFromBackupException $e) {
            $this->assertSame('BACKUP_NOT_KEPT', $e->errorCode());
            $this->assertSame(422, $e->status());
        }

        try {
            ServerFromBackupService::deleteKept([
                'server_id' => null,
                'kept_at' => '2026-01-01 00:00:00',
                'is_locked' => 1,
                'id' => 2,
            ]);
            $this->fail('expected locked');
        } catch (ServerFromBackupException $e) {
            $this->assertSame('BACKUP_LOCKED', $e->errorCode());
            $this->assertSame(423, $e->status());
        }
    }

    public function testDownloadUrlRejectsUnsuccessfulPbsAndUnknownSource(): void
    {
        try {
            ServerFromBackupService::downloadUrl(['is_successful' => 0], ['uuid' => 'u']);
            $this->fail('unsuccessful');
        } catch (ServerFromBackupException $e) {
            $this->assertSame('BACKUP_NOT_SUCCESSFUL', $e->errorCode());
        }

        try {
            ServerFromBackupService::downloadUrl([
                'is_successful' => 1,
                'disk' => BackupAdapterResolver::ADAPTER_PBS,
            ], ['uuid' => 'u']);
            $this->fail('pbs');
        } catch (ServerFromBackupException $e) {
            $this->assertSame('PBS_DOWNLOAD_UNSUPPORTED', $e->errorCode());
        }

        try {
            ServerFromBackupService::downloadUrl([
                'is_successful' => 1,
                'disk' => BackupAdapterResolver::ADAPTER_WINGS,
                'server_id' => null,
                'source_server_uuid' => '',
            ], ['uuid' => 'u']);
            $this->fail('unknown source');
        } catch (ServerFromBackupException $e) {
            $this->assertSame('BACKUP_SOURCE_UNKNOWN', $e->errorCode());
            $this->assertSame(422, $e->status());
        }
    }

    public function testPrefillWithoutSnapshotOrServerIsNone(): void
    {
        $result = ServerFromBackupService::prefill([
            'server_id' => null,
            'server_snapshot' => null,
        ]);
        $this->assertSame('none', $result['source']);
        $this->assertNull($result['prefill']);
        $this->assertSame([], $result['warnings']);
    }

    public function testPresentShapesKeptRemoteBackupWithoutNodeLookup(): void
    {
        $out = ServerFromBackupService::present([
            'id' => 44,
            'uuid' => 'bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbbbbbb',
            'name' => 'cloud',
            'disk' => BackupAdapterResolver::ADAPTER_S3,
            'bytes' => 100,
            'is_successful' => 1,
            'is_locked' => 0,
            'created_at' => '2026-01-01 00:00:00',
            'completed_at' => '2026-01-01 01:00:00',
            'server_id' => null,
            'kept_at' => '2026-01-02 00:00:00',
            'source_server_uuid' => 'src-uuid',
            'source_server_name' => 'Old',
            'owner_id' => 8,
            'node_id' => null,
            'server_snapshot' => null,
        ]);

        $this->assertSame(44, $out['id']);
        $this->assertSame(BackupAdapterResolver::ADAPTER_S3, $out['adapter']);
        $this->assertTrue($out['kept']);
        $this->assertTrue($out['is_successful']);
        $this->assertFalse($out['is_locked']);
        $this->assertNull($out['server_id']);
        $this->assertNull($out['node']);
        $this->assertFalse($out['has_snapshot']);
        $this->assertNull($out['allowed_node_ids']);
        $this->assertTrue($out['restorable']);
        $this->assertSame('src-uuid', $out['source_server']['uuid']);
        $this->assertSame('Old', $out['source_server']['name']);
        $this->assertSame(8, $out['owner_id']);
    }

    public function testPresentMarksUnsuccessfulAsNotRestorable(): void
    {
        $out = ServerFromBackupService::present([
            'id' => 1,
            'uuid' => 'u',
            'disk' => BackupAdapterResolver::ADAPTER_WINGS,
            'is_successful' => 0,
            'server_id' => null,
            'kept_at' => '2026-01-01 00:00:00',
            'source_server_uuid' => 'src',
            'node_id' => null,
        ]);
        $this->assertFalse($out['restorable']);
        $this->assertTrue($out['kept']);
        $this->assertSame([], $out['allowed_node_ids']);
    }
}
