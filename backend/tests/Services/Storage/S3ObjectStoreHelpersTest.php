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

use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use PHPUnit\Framework\TestCase;
use GuzzleHttp\Handler\MockHandler;
use App\Services\Storage\S3ObjectStore;

final class S3ObjectStoreHelpersTest extends TestCase
{
    private function store(array $config): S3ObjectStore
    {
        $mock = new MockHandler([]);

        return new S3ObjectStore($config, [], new Client(['handler' => HandlerStack::create($mock), 'http_errors' => false]));
    }

    public function testKeyForJoinsPrefixAndNormalizesSlashes(): void
    {
        $store = $this->store([
            'endpoint' => 'https://s3.test',
            'bucket' => 'b',
            'prefix' => '/backups/',
            'access_key' => 'k',
            'secret_key' => 's',
        ]);
        $this->assertSame('backups/srv/a.tar.gz', $store->keyFor('/srv\\a.tar.gz'));
        $this->assertSame('backups/x', $store->keyFor('x'));

        $bare = $this->store([
            'endpoint' => 'https://s3.test',
            'bucket' => 'b',
            'prefix' => '',
            'access_key' => 'k',
            'secret_key' => 's',
        ]);
        $this->assertSame('only/key', $bare->keyFor('/only/key'));
    }

    public function testObjectUrlPathStyleAndVirtualHosted(): void
    {
        $path = $this->store([
            'endpoint' => 'https://minio.example:9000',
            'bucket' => 'my bucket',
            'access_key' => 'k',
            'secret_key' => 's',
            'path_style' => true,
        ]);
        $this->assertSame(
            'https://minio.example:9000/my%20bucket/a%20b/c',
            $path->objectUrl('a b/c')
        );

        $vhost = $this->store([
            'endpoint' => 'https://s3.eu-west-1.amazonaws.com',
            'bucket' => 'bk',
            'access_key' => 'k',
            'secret_key' => 's',
            'path_style' => false,
        ]);
        $this->assertSame('https://bk.s3.eu-west-1.amazonaws.com/x/y', $vhost->objectUrl('x/y'));
    }

    public function testDefaultAwsEndpointAndPathStyleCoercion(): void
    {
        $store = $this->store([
            'region' => 'us-west-2',
            'bucket' => 'b',
            'access_key' => 'k',
            'secret_key' => 's',
            'path_style' => 'yes',
        ]);
        $this->assertSame('https://s3.us-west-2.amazonaws.com', $store->endpoint());
        $this->assertSame('https://s3.us-west-2.amazonaws.com/b/k', $store->objectUrl('k'));
    }

    public function testChoosePartSizeRespectsMinimumAndMaxParts(): void
    {
        $this->assertSame(S3ObjectStore::MIN_PART_SIZE, S3ObjectStore::choosePartSize(100, 1024));
        $this->assertSame(100 * 1048576, S3ObjectStore::choosePartSize(1024 * 1048576, 100 * 1048576));

        $huge = 2 * 1024 * 1024 * 1048576;
        $part = S3ObjectStore::choosePartSize($huge, 5 * 1048576);
        $this->assertLessThanOrEqual(S3ObjectStore::MAX_PARTS, (int) ceil($huge / $part));
        $this->assertSame(0, $part % 1048576);
        $this->assertGreaterThanOrEqual(S3ObjectStore::MIN_PART_SIZE, $part);
    }

    public function testConstructorRequiresCredentialsAndHttpEndpoint(): void
    {
        try {
            new S3ObjectStore(['bucket' => '', 'access_key' => 'k', 'secret_key' => 's']);
            $this->fail('missing bucket');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('bucket', $e->getMessage());
        }

        try {
            new S3ObjectStore(['endpoint' => 'ftp://x', 'bucket' => 'b', 'access_key' => 'k', 'secret_key' => 's']);
            $this->fail('bad scheme');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('http(s)', $e->getMessage());
        }
    }
}
