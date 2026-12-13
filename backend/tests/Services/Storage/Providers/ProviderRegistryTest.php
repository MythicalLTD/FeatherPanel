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

namespace App\Tests\Services\Storage\Providers;

use PHPUnit\Framework\TestCase;
use App\Services\Storage\StorageException;
use App\Services\Storage\Providers\SftpProvider;
use App\Services\Storage\Providers\OAuthProvider;
use App\Services\Storage\Providers\RelayProvider;
use App\Services\Storage\Providers\WebDavProvider;
use App\Services\Storage\Providers\DropboxProvider;
use App\Services\Storage\Providers\OneDriveProvider;
use App\Services\Storage\Providers\ProviderRegistry;
use App\Services\Storage\Providers\GoogleDriveProvider;

final class ProviderRegistryTest extends TestCase
{
    protected function tearDown(): void
    {
        ProviderRegistry::$overrides = [];
    }

    public function testHasKnownProvidersOnly(): void
    {
        foreach (['gdrive', 'dropbox', 'onedrive', 'sftp', 'webdav'] as $p) {
            $this->assertTrue(ProviderRegistry::has($p), $p);
        }
        $this->assertFalse(ProviderRegistry::has('s3'));
        $this->assertFalse(ProviderRegistry::has('ftp'));
        $this->assertFalse(ProviderRegistry::has(''));
    }

    public function testGetReturnsConcreteProviders(): void
    {
        $this->assertInstanceOf(GoogleDriveProvider::class, ProviderRegistry::get('gdrive'));
        $this->assertInstanceOf(DropboxProvider::class, ProviderRegistry::get('dropbox'));
        $this->assertInstanceOf(OneDriveProvider::class, ProviderRegistry::get('onedrive'));
        $this->assertInstanceOf(SftpProvider::class, ProviderRegistry::get('sftp'));
        $this->assertInstanceOf(WebDavProvider::class, ProviderRegistry::get('webdav'));
    }

    public function testGetUnknownThrows(): void
    {
        $this->expectException(StorageException::class);
        $this->expectExceptionMessage('Unknown storage provider');
        ProviderRegistry::get('s3');
    }

    public function testOAuthAndRelayClassification(): void
    {
        $this->assertTrue(ProviderRegistry::isOAuth('gdrive'));
        $this->assertTrue(ProviderRegistry::isOAuth('dropbox'));
        $this->assertTrue(ProviderRegistry::isOAuth('onedrive'));
        $this->assertFalse(ProviderRegistry::isOAuth('sftp'));
        $this->assertFalse(ProviderRegistry::isOAuth('webdav'));
        $this->assertFalse(ProviderRegistry::isOAuth('s3'));

        $this->assertTrue(ProviderRegistry::isRelay('sftp'));
        $this->assertTrue(ProviderRegistry::isRelay('webdav'));
        $this->assertFalse(ProviderRegistry::isRelay('gdrive'));
        $this->assertFalse(ProviderRegistry::isRelay('missing'));
    }

    public function testOauthAndRelayHelpersTypeCheck(): void
    {
        $this->assertInstanceOf(OAuthProvider::class, ProviderRegistry::oauth('dropbox'));
        $this->assertInstanceOf(RelayProvider::class, ProviderRegistry::relay('sftp'));

        try {
            ProviderRegistry::oauth('sftp');
            $this->fail('sftp is not oauth');
        } catch (StorageException $e) {
            $this->assertSame('PROVIDER_NOT_OAUTH', $e->errorCode());
        }

        try {
            ProviderRegistry::relay('gdrive');
            $this->fail('gdrive is not relay');
        } catch (StorageException $e) {
            $this->assertSame('PROVIDER_NOT_RELAY', $e->errorCode());
        }
    }

    public function testOverridesWin(): void
    {
        $fake = new class () extends DropboxProvider {
            public function key(): string
            {
                return 'dropbox';
            }
        };
        ProviderRegistry::$overrides['dropbox'] = $fake;
        $this->assertSame($fake, ProviderRegistry::get('dropbox'));
    }
}
