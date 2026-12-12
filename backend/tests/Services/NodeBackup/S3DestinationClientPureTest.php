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
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Pure credential validation + key/URL helpers (no PutObject/List).
 */
class S3DestinationClientPureTest extends TestCase
{
    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidCredentials(): iterable
    {
        yield 'empty' => [[]];
        yield 'missing bucket' => [['access_key' => 'a', 'secret_key' => 's']];
        yield 'missing access' => [['bucket' => 'b', 'secret_key' => 's']];
        yield 'missing secret' => [['bucket' => 'b', 'access_key' => 'a']];
        yield 'blank bucket' => [['bucket' => '  ', 'access_key' => 'a', 'secret_key' => 's']];
    }

    /**
     * @param array<string, mixed> $credentials
     */
    #[DataProvider('invalidCredentials')]
    public function testConstructorRequiresBucketAndKeys(array $credentials): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('S3 destination requires bucket, access_key, and secret_key');
        new S3DestinationClient($credentials);
    }

    public function testDefaultsRegionEndpointAndTrimsPrefix(): void
    {
        $client = new S3DestinationClient([
            'bucket' => 'my-bucket',
            'access_key' => 'AKIA',
            'secret_key' => 'secret',
            'prefix' => '/panel/backups/',
        ]);

        $ref = new ReflectionClass($client);
        $this->assertSame('https://s3.us-east-1.amazonaws.com', $ref->getProperty('endpoint')->getValue($client));
        $this->assertSame('us-east-1', $ref->getProperty('region')->getValue($client));
        $this->assertSame('panel/backups', $ref->getProperty('prefix')->getValue($client));
        $this->assertTrue($ref->getProperty('pathStyle')->getValue($client));
    }

    public function testCustomEndpointRegionAndVirtualHost(): void
    {
        $client = new S3DestinationClient([
            'endpoint' => 'https://minio.example:9000/',
            'region' => 'eu-central-1',
            'bucket' => 'bk',
            'access_key' => 'k',
            'secret_key' => 's',
            'path_style' => false,
        ]);

        $ref = new ReflectionClass($client);
        $this->assertSame('https://minio.example:9000', $ref->getProperty('endpoint')->getValue($client));

        $this->assertSame(
            'https://bk.minio.example/wings/n/a.tar.gz',
            $this->invoke($client, 'objectUrl', $this->invoke($client, 'objectKey', 'wings/n/a.tar.gz'))
        );
    }

    public function testObjectKeyJoinsPrefixAndNormalizesSlashes(): void
    {
        $withPrefix = new S3DestinationClient([
            'bucket' => 'b',
            'access_key' => 'k',
            'secret_key' => 's',
            'prefix' => 'node-backups',
            'endpoint' => 'https://s3.test',
        ]);
        $this->assertSame('node-backups/wings/x.tar.gz', $this->invoke($withPrefix, 'objectKey', '/wings\\x.tar.gz'));

        $bare = new S3DestinationClient([
            'bucket' => 'b',
            'access_key' => 'k',
            'secret_key' => 's',
            'endpoint' => 'https://s3.test',
        ]);
        $this->assertSame('wings/x.tar.gz', $this->invoke($bare, 'objectKey', '/wings/x.tar.gz'));
    }

    public function testBucketUrlPathStyleEncodesBucket(): void
    {
        $client = new S3DestinationClient([
            'endpoint' => 'https://minio.example:9000',
            'bucket' => 'my bucket',
            'access_key' => 'k',
            'secret_key' => 's',
            'path_style' => true,
        ]);
        $this->assertSame('https://minio.example:9000/my%20bucket', $this->invoke($client, 'bucketUrl'));
        $this->assertSame(
            'https://minio.example:9000/my%20bucket/a%20b/c',
            $this->invoke($client, 'objectUrl', 'a b/c')
        );
    }

    public function testSignAddsAuthorizationAndAmzHeaders(): void
    {
        $client = new S3DestinationClient([
            'endpoint' => 'https://s3.us-east-1.amazonaws.com',
            'region' => 'us-east-1',
            'bucket' => 'b',
            'access_key' => 'AKIAEXAMPLE',
            'secret_key' => 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY',
            'path_style' => true,
        ]);
        $headers = $this->invoke(
            $client,
            'sign',
            'GET',
            'https://s3.us-east-1.amazonaws.com/b?list-type=2',
            ['x-amz-content-sha256' => hash('sha256', '')],
            hash('sha256', '')
        );

        $this->assertArrayHasKey('Authorization', $headers);
        $this->assertStringStartsWith('AWS4-HMAC-SHA256 Credential=AKIAEXAMPLE/', $headers['Authorization']);
        $this->assertStringContainsString('SignedHeaders=', $headers['Authorization']);
        $this->assertStringContainsString('Signature=', $headers['Authorization']);
        $this->assertArrayHasKey('x-amz-date', $headers);
        $this->assertSame('s3.us-east-1.amazonaws.com', $headers['Host']);
        $this->assertSame(hash('sha256', ''), $headers['x-amz-content-sha256']);
    }

    private function invoke(object $client, string $method, mixed ...$args): mixed
    {
        return (new ReflectionClass($client))->getMethod($method)->invoke($client, ...$args);
    }
}
