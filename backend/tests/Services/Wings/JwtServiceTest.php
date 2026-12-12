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
use App\Services\Wings\Services\JwtService;

/**
 * Mint / claims subset for JwtService — no network or App bootstrap.
 */
class JwtServiceTest extends TestCase
{
    private const SECRET = 'unit-test-node-secret-key-32chr!!';
    private const PANEL = 'https://panel.example';
    private const WINGS = 'https://wings.example';

    private JwtService $jwt;

    protected function setUp(): void
    {
        $this->jwt = new JwtService(self::SECRET, self::PANEL, self::WINGS, 600);
    }

    public function testUrlAndSecretAccessors(): void
    {
        $this->assertSame(self::PANEL, $this->jwt->getPanelUrl());
        $this->assertSame(self::WINGS, $this->jwt->getWingsUrl());
        $this->assertSame(self::SECRET, $this->jwt->getNodeSecret());

        $this->jwt->setPanelUrl('https://p2');
        $this->jwt->setWingsUrl('https://w2');
        $this->jwt->setNodeSecret('rotated-secret');
        $this->assertSame('https://p2', $this->jwt->getPanelUrl());
        $this->assertSame('https://w2', $this->jwt->getWingsUrl());
        $this->assertSame('rotated-secret', $this->jwt->getNodeSecret());
        $this->assertSame('rotated-secret', $this->jwt->getTokenGenerator()->getSecret());
    }

    public function testGenerateApiTokenMintsIssAudSubAndPermissions(): void
    {
        $token = $this->jwt->generateApiToken('srv-uuid', 'user-uuid', ['control.console'], ['custom' => 1]);
        $payload = $this->jwt->validateToken($token);

        $this->assertSame(self::PANEL, $payload['iss']);
        $this->assertSame([self::WINGS], (array) $payload['aud']);
        $this->assertSame('srv-uuid', $payload['sub']);
        $this->assertSame('user-uuid', $payload['user_uuid']);
        $this->assertSame(['control.console'], (array) $payload['permissions']);
        $this->assertSame(1, $payload['custom']);
        $this->assertFalse($this->jwt->isTokenExpired($token));
        $this->assertSame($payload['exp'], $this->jwt->getTokenExpiration($token));
    }

    public function testWebSocketTokenIncludesWebsocketScope(): void
    {
        $token = $this->jwt->generateWebSocketToken('srv', 'user', ['*'], ['room' => 'console']);
        $payload = $this->jwt->validateToken($token);

        $this->assertSame(NodeJwtScope::Websocket->value, $payload['scope']);
        $this->assertSame('console', $payload['room']);
        $this->assertSame(self::PANEL, $payload['iss']);
    }

    public function testServerControlTokenIncludesAction(): void
    {
        $token = $this->jwt->generateServerControlToken('srv', 'user', ['control.power'], 'start');
        $payload = $this->jwt->validateToken($token);
        $this->assertSame('start', $payload['action']);
    }

    public function testBackupDownloadTokenScope(): void
    {
        $token = $this->jwt->generateBackupToken('srv', 'user', [], 'bak-1', 'download');
        $payload = $this->jwt->validateToken($token);

        $this->assertSame(NodeJwtScope::BackupDownload->value, $payload['scope']);
        $this->assertSame('bak-1', $payload['backup_uuid']);
        $this->assertSame('download', $payload['operation']);
        $this->assertSame('backup', $payload['type']);
    }

    public function testFileDownloadAndUploadClaims(): void
    {
        $download = $this->jwt->validateToken(
            $this->jwt->generateFileDownloadToken('srv', 'user', '/a.txt', ['tmp'])
        );
        $this->assertSame(NodeJwtScope::FileDownload->value, $download['scope']);
        $this->assertSame('/a.txt', $download['file_path']);
        $this->assertSame(['tmp'], (array) $download['ignored_files']);

        $upload = $this->jwt->validateToken(
            $this->jwt->generateFileUploadToken('srv', 'user', 'once-key', ['logs'])
        );
        $this->assertSame(NodeJwtScope::FileUpload->value, $upload['scope']);
        $this->assertSame('once-key', $upload['unique_id']);
        $this->assertSame(['logs'], (array) $upload['ignored_files']);
    }

    public function testDirectoryDownloadTokenAndUrl(): void
    {
        $token = $this->jwt->generateDirectoryDownloadToken('srv', 'user', '/plugins', ['cache']);
        $payload = $this->jwt->validateToken($token);
        $this->assertSame(NodeJwtScope::FileDownload->value, $payload['scope']);
        $this->assertSame('/plugins', $payload['file_path']);

        $url = $this->jwt->generateDirectoryDownloadUrl('srv', 'user', '/plugins', []);
        $this->assertStringStartsWith(self::WINGS . '/download/directory?token=', $url);
        $this->assertStringContainsString('&server=srv&directory=' . urlencode('/plugins'), $url);
    }

    public function testTransferTokensUseTransferScope(): void
    {
        $transfer = $this->jwt->validateToken(
            $this->jwt->generateTransferToken('dest', 'user', ['admin'])
        );
        $this->assertSame(NodeJwtScope::ServerTransfer->value, $transfer['scope']);
        $this->assertSame('transfer', $transfer['type']);
        $this->assertSame('dest', $transfer['server_uuid']);

        $fileTransfer = $this->jwt->validateToken(
            $this->jwt->generateFileTransferToken('dest', 'user', '/', '/target')
        );
        $this->assertSame(NodeJwtScope::ServerTransfer->value, $fileTransfer['scope']);
        $this->assertSame('dest', $fileTransfer['server']);
        $this->assertSame('/', $fileTransfer['root']);
        $this->assertSame('/target', $fileTransfer['destination_path']);
    }

    public function testTypedOperationClaims(): void
    {
        $file = $this->jwt->validateToken(
            $this->jwt->generateFileOperationToken('srv', 'user', ['files'], 'write', '/eula.txt')
        );
        $this->assertSame('file', $file['type']);
        $this->assertSame('write', $file['operation']);
        $this->assertSame('/eula.txt', $file['file_path']);

        $docker = $this->jwt->validateToken(
            $this->jwt->generateDockerOperationToken('srv', 'user', [], 'rebuild')
        );
        $this->assertSame('docker', $docker['type']);
        $this->assertSame('rebuild', $docker['operation']);

        $system = $this->jwt->validateToken(
            $this->jwt->generateSystemOperationToken('srv', 'user', [], 'resources')
        );
        $this->assertSame('system', $system['type']);
        $this->assertSame('resources', $system['operation']);
    }
}
