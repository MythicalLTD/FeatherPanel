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

namespace App\Tests\Services\NodeBackup;

use ReflectionClass;
use PHPUnit\Framework\TestCase;
use App\Services\NodeBackup\S3DestinationClient;
use App\Services\NodeBackup\SftpDestinationClient;

/**
 * Leftover pure Destination client helpers not covered by the main S3/SFTP suites
 * (no sftp process, no HTTP PutObject).
 */
class DestinationClientLeftoversPureTest extends TestCase
{
    public function testSftpStoresAuthMaterialAndCommandExists(): void
    {
        $client = new SftpDestinationClient([
            'host' => 'sftp.example',
            'username' => 'u',
            'password' => 'pw',
            'private_key' => "-----BEGIN KEY-----\nABC\n-----END KEY-----",
            'passphrase' => 'ph',
            'base_path' => '',
        ]);
        $ref = new ReflectionClass($client);
        $this->assertSame('pw', $ref->getProperty('password')->getValue($client));
        $this->assertStringContainsString('BEGIN KEY', $ref->getProperty('privateKey')->getValue($client));
        $this->assertSame('ph', $ref->getProperty('passphrase')->getValue($client));
        $this->assertSame('', $ref->getProperty('basePath')->getValue($client));

        $exists = $ref->getMethod('commandExists');
        $this->assertTrue($exists->invoke($client, 'bash') || $exists->invoke($client, 'sh'));
        $this->assertFalse($exists->invoke($client, 'definitely-missing-fp-bin-' . uniqid()));
    }

    public function testS3VirtualHostBucketUrlAndSignHostPort(): void
    {
        $vh = new S3DestinationClient([
            'endpoint' => 'https://minio.example:9000',
            'bucket' => 'bk',
            'access_key' => 'k',
            'secret_key' => 's',
            'path_style' => false,
            'prefix' => '',
        ]);
        $ref = new ReflectionClass($vh);
        $this->assertSame(
            'https://bk.minio.example',
            $ref->getMethod('bucketUrl')->invoke($vh)
        );

        $path = new S3DestinationClient([
            'endpoint' => 'https://s3.example:8443',
            'region' => 'eu-west-1',
            'bucket' => 'b',
            'access_key' => 'AKIAPORT',
            'secret_key' => 'secret',
            'path_style' => true,
        ]);
        $headers = (new ReflectionClass($path))->getMethod('sign')->invoke(
            $path,
            'DELETE',
            'https://s3.example:8443/b/obj',
            ['x-amz-content-sha256' => hash('sha256', '')],
            hash('sha256', '')
        );
        $this->assertSame('s3.example:8443', $headers['Host']);
        $this->assertStringStartsWith('AWS4-HMAC-SHA256 Credential=AKIAPORT/', $headers['Authorization']);
        $this->assertStringContainsString('/eu-west-1/s3/aws4_request', $headers['Authorization']);
    }
}
