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
use App\Services\Storage\StorageSettings;

final class StorageSettingsTest extends TestCase
{
    public function testProviderListsAreStable(): void
    {
        $this->assertSame(['s3', 'gdrive', 'dropbox', 'onedrive', 'sftp', 'webdav'], StorageSettings::PROVIDERS);
        $this->assertSame(['sftp', 'webdav'], StorageSettings::RELAY_PROVIDERS);
        $this->assertSame('backup_storage', StorageSettings::CATEGORY);
    }

    public function testSensitiveKeysArePasswordsOnly(): void
    {
        foreach (StorageSettings::SENSITIVE as $key) {
            $this->assertContains($key, [
                StorageSettings::S3_SECRET_KEY,
                StorageSettings::GOOGLE_CLIENT_SECRET,
                StorageSettings::DROPBOX_APP_SECRET,
                StorageSettings::ONEDRIVE_CLIENT_SECRET,
            ]);
        }
        $this->assertNotContains(StorageSettings::S3_ACCESS_KEY, StorageSettings::SENSITIVE);
    }

    public function testSpecsCoverEverySettingKeyOnce(): void
    {
        $specs = StorageSettings::specs();
        $this->assertNotEmpty($specs);

        $keys = [];
        foreach ($specs as $row) {
            $this->assertCount(7, $row);
            $this->assertIsString($row[0]);
            $this->assertIsString($row[1]);
            $this->assertIsString($row[2]);
            $this->assertIsString($row[3]);
            $this->assertIsArray($row[4]);
            $this->assertIsString($row[5]);
            $this->assertIsString($row[6]);
            $keys[] = $row[0];
        }

        $this->assertSame(count($keys), count(array_unique($keys)));
        $this->assertContains(StorageSettings::S3_ENABLED, $keys);
        $this->assertContains(StorageSettings::BYO_PROVIDERS, $keys);
        $this->assertContains(StorageSettings::RELAY_ENABLED, $keys);
        $this->assertContains(StorageSettings::PRESIGN_TTL_MINUTES, $keys);
    }

    public function testCategoryListsSpecKeysInOrder(): void
    {
        $category = StorageSettings::category();

        $this->assertSame('Backup Storage', $category['name']);
        $this->assertSame('database', $category['icon']);
        $this->assertSame(
            array_map(static fn (array $s): string => $s[0], StorageSettings::specs()),
            $category['settings']
        );
    }

    public function testBoolSelectDefaultsAreStrings(): void
    {
        $byKey = [];
        foreach (StorageSettings::specs() as $row) {
            $byKey[$row[0]] = $row;
        }

        $this->assertSame('false', $byKey[StorageSettings::S3_ENABLED][1]);
        $this->assertSame(['true', 'false'], $byKey[StorageSettings::S3_ENABLED][4]);
        $this->assertSame('us-east-1', $byKey[StorageSettings::S3_REGION][1]);
        $this->assertSame('100', $byKey[StorageSettings::PART_SIZE_MB][1]);
        $this->assertSame('password', $byKey[StorageSettings::S3_SECRET_KEY][2]);
    }
}
