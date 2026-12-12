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

namespace App\Tests\Services\Wings;

use App\Enums\NodeJwtScope;
use PHPUnit\Framework\TestCase;
use App\Services\Wings\Utils\TokenGenerator;

class TokenGeneratorTest extends TestCase
{
    private const SECRET = 'unit-test-jwt-secret-key-32chars!!';

    private TokenGenerator $generator;

    protected function setUp(): void
    {
        $this->generator = new TokenGenerator(self::SECRET, 'HS256', 900);
    }

    public function testConstructorDefaultsAndAccessors(): void
    {
        $g = new TokenGenerator();
        $this->assertSame('', $g->getSecret());
        $this->assertSame('HS256', $g->getAlgorithm());
        $this->assertSame(900, $g->getExpiration());

        $g->setSecret('abc');
        $g->setAlgorithm('HS384');
        $g->setExpiration(60);
        $this->assertSame('abc', $g->getSecret());
        $this->assertSame('HS384', $g->getAlgorithm());
        $this->assertSame(60, $g->getExpiration());
    }

    public function testEncodeRequiresSecret(): void
    {
        $g = new TokenGenerator('', 'HS256', 60);
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('JWT secret is not set');
        $g->generateTransferToken('server-uuid');
    }

    public function testGenerateWingsApiTokenClaims(): void
    {
        $before = time();
        $token = $this->generator->generateWingsApiToken(
            'srv-1',
            'user-1',
            ['console', 'files'],
            'https://panel.example',
            'https://wings.example',
            ['extra' => 'yes']
        );
        $after = time();

        $payload = $this->generator->decodeToken($token);

        $this->assertSame('https://panel.example', $payload['iss']);
        $this->assertSame(['https://wings.example'], (array) $payload['aud']);
        $this->assertSame('srv-1', $payload['sub']);
        $this->assertSame('user-1', $payload['user_uuid']);
        $this->assertSame('srv-1', $payload['server_uuid']);
        $this->assertSame(['console', 'files'], (array) $payload['permissions']);
        $this->assertSame('yes', $payload['extra']);
        $this->assertNotEmpty($payload['jti']);
        $this->assertSame($payload['jti'], $payload['unique_id']);
        $this->assertGreaterThanOrEqual($before, $payload['iat']);
        $this->assertLessThanOrEqual($after, $payload['iat']);
        $this->assertSame($payload['iat'] - 300, $payload['nbf']);
        $this->assertSame($payload['iat'] + 900, $payload['exp']);
    }

    public function testEmptyAudienceBecomesEmptyArray(): void
    {
        $token = $this->generator->generateWingsApiToken('s', 'u', [], 'https://panel', '');
        $payload = $this->generator->decodeToken($token);
        $this->assertSame([], (array) $payload['aud']);
    }

    public function testUniqueIdFromAdditionalClaimsIsPreserved(): void
    {
        $token = $this->generator->generateWingsApiToken(
            's',
            'u',
            [],
            'https://panel',
            'https://wings',
            ['unique_id' => 'upload-once-key']
        );
        $payload = $this->generator->decodeToken($token);
        $this->assertSame('upload-once-key', $payload['unique_id']);
    }

    public function testFileDownloadTokenIncludesScopePathAndUser(): void
    {
        $token = $this->generator->generateFileDownloadToken(
            'srv',
            'user',
            '/plugins/foo.jar',
            'uid-1',
            'https://panel',
            'https://wings'
        );
        $payload = $this->generator->decodeToken($token);

        $this->assertSame(NodeJwtScope::FileDownload->value, $payload['scope']);
        $this->assertSame('/plugins/foo.jar', $payload['file_path']);
        $this->assertSame('uid-1', $payload['unique_id']);
        $this->assertSame('user', $payload['user_uuid']);
        $this->assertSame('srv', $payload['sub']);
    }

    public function testFileUploadTokenIncludesIgnoredFilesWhenProvided(): void
    {
        $token = $this->generator->generateFileUploadToken(
            'srv',
            'user',
            'upload-id',
            'https://panel',
            'https://wings',
            ['logs/*', '*.tmp']
        );
        $payload = $this->generator->decodeToken($token);

        $this->assertSame(NodeJwtScope::FileUpload->value, $payload['scope']);
        $this->assertSame('upload-id', $payload['unique_id']);
        $this->assertSame(['logs/*', '*.tmp'], (array) $payload['ignored_files']);
    }

    public function testFileUploadTokenOmitsIgnoredFilesWhenEmpty(): void
    {
        $token = $this->generator->generateFileUploadToken('srv', 'user', 'id', 'https://p', 'https://w');
        $payload = $this->generator->decodeToken($token);
        $this->assertArrayNotHasKey('ignored_files', $payload);
    }

    public function testDirectoryDownloadTokenUsesFileDownloadScope(): void
    {
        $token = $this->generator->generateDirectoryDownloadToken(
            'srv',
            'user',
            '/world',
            'dir-id',
            'https://panel',
            'https://wings',
            ['cache']
        );
        $payload = $this->generator->decodeToken($token);

        $this->assertSame(NodeJwtScope::FileDownload->value, $payload['scope']);
        $this->assertSame('/world', $payload['file_path']);
        $this->assertSame(['cache'], (array) $payload['ignored_files']);
    }

    public function testTransferTokenUsesServerAsSubject(): void
    {
        $token = $this->generator->generateTransferToken('dest-server');
        $payload = $this->generator->decodeToken($token);

        $this->assertSame(NodeJwtScope::ServerTransfer->value, $payload['scope']);
        $this->assertSame('dest-server', $payload['sub']);
        $this->assertStringStartsWith('wings_', $payload['unique_id']);
        $this->assertArrayNotHasKey('iss', $payload);
    }

    public function testWebSocketTokenScope(): void
    {
        $token = $this->generator->generateWebSocketToken(
            'srv',
            'user',
            ['*'],
            'https://panel',
            'https://wings'
        );
        $payload = $this->generator->decodeToken($token);
        $this->assertSame(NodeJwtScope::Websocket->value, $payload['scope']);
        $this->assertSame(['*'], (array) $payload['permissions']);
    }

    public function testServerActionTokenIncludesActionWhenSet(): void
    {
        $token = $this->generator->generateServerActionToken(
            'srv',
            'user',
            ['control.console'],
            'https://panel',
            'https://wings',
            'restart'
        );
        $payload = $this->generator->decodeToken($token);
        $this->assertSame('restart', $payload['action']);
    }

    public function testBackupDownloadSetsBackupDownloadScope(): void
    {
        $token = $this->generator->generateBackupOperationToken(
            'srv',
            'user',
            [],
            'https://panel',
            'https://wings',
            'bak-uuid',
            'download'
        );
        $payload = $this->generator->decodeToken($token);

        $this->assertSame('backup', $payload['type']);
        $this->assertSame('bak-uuid', $payload['backup_uuid']);
        $this->assertSame('download', $payload['operation']);
        $this->assertSame(NodeJwtScope::BackupDownload->value, $payload['scope']);
    }

    public function testSignedUrlsContainTokenAndEncodedPath(): void
    {
        $download = $this->generator->generateFileDownloadUrl(
            'https://wings.example/',
            'srv',
            'user',
            'path/with spaces.txt',
            'uid'
        );
        $this->assertStringStartsWith('https://wings.example/download/file?token=', $download);
        $this->assertStringContainsString('&server=srv&file=' . urlencode('path/with spaces.txt'), $download);

        $upload = $this->generator->generateFileUploadUrl('https://wings.example/', 'srv', 'user', 'uid');
        $this->assertStringStartsWith('https://wings.example/upload/file?token=', $upload);
        $this->assertStringContainsString('&server=srv', $upload);

        $ws = $this->generator->generateWebSocketUrl('https://wings.example', 'srv', 'user', ['console']);
        $this->assertStringStartsWith('wss://wings.example/api/servers/srv/ws?token=', $ws);
    }

    public function testDecodeRejectsTamperedToken(): void
    {
        $token = $this->generator->generateTransferToken('srv');
        $parts = explode('.', $token);
        $parts[2] = str_repeat('a', strlen($parts[2]));
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Invalid token:');
        $this->generator->decodeToken(implode('.', $parts));
    }

    public function testIsTokenExpiredTreatsInvalidAsExpired(): void
    {
        $this->assertTrue($this->generator->isTokenExpired('not.a.jwt'));
        $fresh = $this->generator->generateTransferToken('srv');
        $this->assertFalse($this->generator->isTokenExpired($fresh));
        $this->assertNotNull($this->generator->getTokenExpiration($fresh));
        $this->assertNull($this->generator->getTokenExpiration('bad'));
    }

    public function testExpiredTokenIsDetected(): void
    {
        $short = new TokenGenerator(self::SECRET, 'HS256', -10);
        $token = $short->generateTransferToken('srv');
        $this->assertTrue($this->generator->isTokenExpired($token));
    }
}
