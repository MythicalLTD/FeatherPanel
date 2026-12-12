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

/**
 * Pure kept/adapter/node allow-list helpers (no Wings / DB lookups).
 */
class ServerFromBackupPureHelpersTest extends TestCase
{
    protected function setUp(): void
    {
        ServerFromBackupService::clearFeatureCache();
    }

    public function testRestorableAdaptersAndFeatureConstants(): void
    {
        $this->assertSame(
            [
                BackupAdapterResolver::ADAPTER_WINGS,
                BackupAdapterResolver::ADAPTER_PBS,
                BackupAdapterResolver::ADAPTER_S3,
                BackupAdapterResolver::ADAPTER_RESUMABLE,
            ],
            ServerFromBackupService::RESTORABLE_ADAPTERS
        );
        $this->assertSame('backup_restore_from_source', ServerFromBackupService::FEATURE_RESTORE_FROM_SOURCE);
        $this->assertSame('keep_backups_on_delete', ServerFromBackupService::FEATURE_KEEP_ON_DELETE);
        $this->assertSame(60, ServerFromBackupService::FEATURE_CACHE_TTL);
    }

    public function testIsKeptRequiresEmptyServerIdAndKeptAt(): void
    {
        $this->assertTrue(ServerFromBackupService::isKept([
            'server_id' => null,
            'kept_at' => '2026-01-01 00:00:00',
        ]));
        $this->assertTrue(ServerFromBackupService::isKept([
            'server_id' => 0,
            'kept_at' => '2026-01-01 00:00:00',
        ]));
        $this->assertFalse(ServerFromBackupService::isKept([
            'server_id' => 12,
            'kept_at' => '2026-01-01 00:00:00',
        ]));
        $this->assertFalse(ServerFromBackupService::isKept([
            'server_id' => null,
            'kept_at' => null,
        ]));
    }

    public function testSourceServerForKeptBackupUsesRememberedFields(): void
    {
        $source = ServerFromBackupService::sourceServerFor([
            'server_id' => null,
            'source_server_uuid' => 'src-uuid-1',
            'source_server_name' => 'Old Box',
            'node_id' => 9,
            'owner_id' => 4,
        ]);

        $this->assertSame([
            'id' => null,
            'uuid' => 'src-uuid-1',
            'name' => 'Old Box',
            'node_id' => 9,
            'owner_id' => 4,
        ], $source);
    }

    public function testSourceServerForMissingUuidReturnsNull(): void
    {
        $this->assertNull(ServerFromBackupService::sourceServerFor([
            'server_id' => null,
            'source_server_uuid' => '',
        ]));
    }

    public function testAdapterOfNormalizesStoredDisk(): void
    {
        $this->assertSame(
            BackupAdapterResolver::ADAPTER_PBS,
            ServerFromBackupService::adapterOf(['disk' => 'proxmox-backup-server'])
        );
        $this->assertSame(
            BackupAdapterResolver::ADAPTER_S3,
            ServerFromBackupService::adapterOf(['disk' => 'S3'])
        );
        $this->assertSame(
            BackupAdapterResolver::ADAPTER_WINGS,
            ServerFromBackupService::adapterOf([])
        );
    }

    public function testAllowedNodeIdsForRemoteAdaptersIsNull(): void
    {
        $this->assertNull(ServerFromBackupService::allowedNodeIds([
            'disk' => BackupAdapterResolver::ADAPTER_S3,
            'source_server_uuid' => 'x',
            'node_id' => 1,
        ]));
        $this->assertNull(ServerFromBackupService::allowedNodeIds([
            'disk' => BackupAdapterResolver::ADAPTER_RESUMABLE,
            'source_server_uuid' => 'x',
            'node_id' => 2,
        ]));
    }

    public function testAllowedNodeIdsForLocalUsesSourceNode(): void
    {
        $this->assertSame([5], ServerFromBackupService::allowedNodeIds([
            'disk' => BackupAdapterResolver::ADAPTER_WINGS,
            'server_id' => null,
            'source_server_uuid' => 'src',
            'node_id' => 5,
        ]));
        $this->assertSame([], ServerFromBackupService::allowedNodeIds([
            'disk' => BackupAdapterResolver::ADAPTER_PBS,
            'server_id' => null,
            'source_server_uuid' => 'src',
            'node_id' => 0,
        ]));
    }

    public function testAllowedNodeIdsForUnsupportedAdapterIsEmpty(): void
    {
        $this->assertSame([], ServerFromBackupService::allowedNodeIds([
            'disk' => BackupAdapterResolver::ADAPTER_RESTIC,
            'source_server_uuid' => 'src',
            'node_id' => 3,
        ]));
    }
}
