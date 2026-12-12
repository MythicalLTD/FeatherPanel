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

use ReflectionMethod;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use App\Services\Storage\StorageException;
use App\Services\Storage\Providers\ProviderHttp;
use App\Services\Storage\Providers\OAuthProvider;
use App\Services\Storage\Providers\RelayProvider;
use App\Services\Storage\Providers\SftpProvider;
use App\Services\Storage\Providers\DropboxProvider;
use App\Services\Storage\Providers\OneDriveProvider;
use App\Services\Storage\Providers\WebDavProvider;
use App\Services\Storage\Providers\GoogleDriveProvider;

final class ProviderHelpersTest extends TestCase
{
    public function testOAuthFileNameSanitizesAndTruncates(): void
    {
        $name = OAuthProvider::fileName(
            ['uuid' => 'server-uuid'],
            ['name' => 'My Backup!! / weird', 'uuid' => 'abcdef01-2345-6789-abcd-ef0123456789']
        );
        $this->assertSame('My_Backup_weird-abcdef01.tar.gz', $name);

        $long = OAuthProvider::fileName(
            [],
            ['name' => str_repeat('x', 200), 'uuid' => '12345678-aaaa-bbbb-cccc-ddddeeeeffff']
        );
        $this->assertSame(str_repeat('x', 80) . '-12345678.tar.gz', $long);

        $fallback = OAuthProvider::fileName([], ['uuid' => 'zzzzzzzz-0000-0000-0000-000000000000']);
        $this->assertSame('backup-zzzzzzzz.tar.gz', $fallback);
    }

    public function testCloudProvidersExposePureIdentityAndEndpoints(): void
    {
        $g = new GoogleDriveProvider();
        $this->assertSame('gdrive', $g->key());
        $this->assertSame('Google Drive', $g->label());
        $this->assertTrue($g->isOAuth());
        $this->assertSame('https://www.googleapis.com/drive/v3', GoogleDriveProvider::API);
        $this->assertSame(16777216, GoogleDriveProvider::CHUNK);

        $d = new DropboxProvider();
        $this->assertSame('dropbox', $d->key());
        $this->assertSame('Dropbox', $d->label());
        $this->assertTrue($d->isOAuth());
        $this->assertSame('/FeatherPanel Backups', DropboxProvider::ROOT);
        $this->assertSame(67108864, DropboxProvider::CHUNK);

        $o = new OneDriveProvider();
        $this->assertSame('onedrive', $o->key());
        $this->assertSame('OneDrive', $o->label());
        $this->assertTrue($o->isOAuth());
        $this->assertSame('https://graph.microsoft.com/v1.0', OneDriveProvider::GRAPH);
        $this->assertSame(10485760, OneDriveProvider::CHUNK);
    }

    public function testRelayCleanRootRejectsTraversal(): void
    {
        $clean = new ReflectionMethod(RelayProvider::class, 'cleanRoot');

        $this->assertSame('backups/prod', $clean->invoke(null, '/backups/prod/'));
        $this->assertSame('', $clean->invoke(null, '///'));

        try {
            $clean->invoke(null, 'a/../b');
            $this->fail('dotdot');
        } catch (StorageException $e) {
            $this->assertSame('PATH_INVALID', $e->errorCode());
        }

        try {
            $clean->invoke(null, "bad\x00name");
            $this->fail('control chars');
        } catch (StorageException $e) {
            $this->assertSame('PATH_INVALID', $e->errorCode());
        }
    }

    public function testSftpAndWebDavPureConfigHelpers(): void
    {
        $sftp = new SftpProvider();
        $this->assertSame('sftp', $sftp->key());
        $this->assertFalse($sftp->isOAuth());
        $this->assertTrue($sftp->locationChanged(
            ['host' => 'a.example', 'port' => 22, 'root' => ''],
            ['host' => 'b.example', 'port' => 22, 'root' => '']
        ));
        $this->assertFalse($sftp->locationChanged(
            ['host' => 'a.example', 'port' => 22, 'root' => 'x'],
            ['host' => 'a.example', 'port' => 22, 'root' => 'x']
        ));
        $pub = $sftp->publicConfig([
            'host' => 'sftp.example',
            'port' => 2222,
            'username' => 'u',
            'root' => 'backups',
            'password' => 'secret',
            'private_key' => '',
            'host_key' => 'pin',
        ]);
        $this->assertSame('sftp.example', $pub['host']);
        $this->assertTrue($pub['has_password']);
        $this->assertFalse($pub['has_private_key']);
        $this->assertArrayNotHasKey('password', $pub);

        $webdav = new WebDavProvider();
        $this->assertSame('webdav', $webdav->key());
        $this->assertTrue($webdav->locationChanged(['url' => 'https://a', 'root' => ''], ['url' => 'https://b', 'root' => '']));
        $wpub = $webdav->publicConfig([
            'url' => 'https://dav.example/remote.php',
            'username' => 'u',
            'password' => 'x',
            'root' => 'fp',
        ]);
        $this->assertSame('https://dav.example/remote.php', $wpub['url']);
        $this->assertTrue($wpub['has_password']);
        $this->assertArrayNotHasKey('password', $wpub);
    }

    public function testProviderHttpUrlJsonDescribeArePure(): void
    {
        $prev = getenv(ProviderHttp::MOCK_ENV);
        putenv(ProviderHttp::MOCK_ENV);
        try {
            $this->assertSame(
                'https://api.dropboxapi.com/2/files/list',
                ProviderHttp::url('https://api.dropboxapi.com/2/files/list')
            );

            putenv(ProviderHttp::MOCK_ENV . '=http://127.0.0.1:9300');
            $this->assertSame(
                'http://127.0.0.1:9300/api.dropboxapi.com/2/files/list?x=1',
                ProviderHttp::url('https://api.dropboxapi.com/2/files/list?x=1')
            );

            $this->assertSame(['a' => 1], ProviderHttp::json(new Response(200, [], '{"a":1}')));
            $this->assertSame([], ProviderHttp::json(new Response(200, [], 'not-json')));
            $this->assertSame(
                'HTTP 400: bad token',
                ProviderHttp::describe(new Response(400, [], '{"error_description":"bad token"}'))
            );
            $this->assertSame('HTTP 500', ProviderHttp::describe(new Response(500, [], '{}')));
        } finally {
            if ($prev === false) {
                putenv(ProviderHttp::MOCK_ENV);
            } else {
                putenv(ProviderHttp::MOCK_ENV . '=' . $prev);
            }
        }
    }
}
