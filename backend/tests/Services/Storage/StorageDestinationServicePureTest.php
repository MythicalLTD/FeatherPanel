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
use App\Services\Storage\EndpointGuard;
use App\Services\Storage\StorageException;
use App\Services\Storage\StorageDestinationService;

/**
 * Pure location diff + schedule payload parsing + S3 normalize with DNS seam.
 */
class StorageDestinationServicePureTest extends TestCase
{
    protected function setUp(): void
    {
        EndpointGuard::$resolver = static fn (string $host): array => ['1.1.1.1'];
    }

    protected function tearDown(): void
    {
        EndpointGuard::$resolver = null;
    }

    public function testLocationChangedDetectsEndpointBucketRegionPrefixAndPathStyle(): void
    {
        $base = [
            'endpoint' => 'https://s3.example.com',
            'bucket' => 'b1',
            'region' => 'us-east-1',
            'prefix' => 'panel',
            'path_style' => true,
        ];

        $this->assertFalse(StorageDestinationService::locationChanged($base, $base));
        $this->assertFalse(StorageDestinationService::locationChanged($base, $base + ['access_key' => 'new']));

        $this->assertTrue(StorageDestinationService::locationChanged($base, ['endpoint' => 'https://other.example'] + $base));
        $this->assertTrue(StorageDestinationService::locationChanged($base, ['bucket' => 'b2'] + $base));
        $this->assertTrue(StorageDestinationService::locationChanged($base, ['region' => 'eu-west-1'] + $base));
        $this->assertTrue(StorageDestinationService::locationChanged($base, ['prefix' => 'other'] + $base));
        $this->assertTrue(StorageDestinationService::locationChanged($base, ['path_style' => false] + $base));
    }

    public function testLocationChangedTreatsMissingPathStyleAsTrue(): void
    {
        $a = ['endpoint' => 'https://s3.example.com', 'bucket' => 'b', 'region' => 'r', 'prefix' => ''];
        $b = $a + ['path_style' => true];
        $this->assertFalse(StorageDestinationService::locationChanged($a, $b));
        $this->assertTrue(StorageDestinationService::locationChanged($a, $a + ['path_style' => false]));
    }

    public function testDestinationIdFromPayloadAcceptsPositiveInts(): void
    {
        $this->assertNull(StorageDestinationService::destinationIdFromPayload(''));
        $this->assertNull(StorageDestinationService::destinationIdFromPayload('{}'));
        $this->assertNull(StorageDestinationService::destinationIdFromPayload('{"destination_id":null}'));
        $this->assertNull(StorageDestinationService::destinationIdFromPayload('{"destination_id":""}'));
        $this->assertNull(StorageDestinationService::destinationIdFromPayload('{"name":"x"}'));

        $this->assertSame(12, StorageDestinationService::destinationIdFromPayload('{"destination_id":12}'));
        $this->assertSame(99, StorageDestinationService::destinationIdFromPayload('{"destination_id":"99"}'));
    }

    public function testDestinationIdFromPayloadRejectsInvalidValues(): void
    {
        foreach (['{"destination_id":0}', '{"destination_id":-1}', '{"destination_id":"01"}', '{"destination_id":"abc"}', '{"destination_id":1.5}'] as $payload) {
            try {
                StorageDestinationService::destinationIdFromPayload($payload);
                $this->fail('Expected StorageException for ' . $payload);
            } catch (StorageException $e) {
                $this->assertSame('INVALID_DESTINATION_ID', $e->errorCode());
                $this->assertSame(422, $e->status());
            }
        }
    }

    public function testNormalizeS3ConfigFillsDefaultsAndKeepsExistingSecret(): void
    {
        $config = StorageDestinationService::normalizeS3Config([
            'region' => 'eu-central-1',
            'bucket' => 'my-bucket',
            'prefix' => '/backups/',
            'access_key' => 'AKIA',
            'path_style' => false,
        ], [
            'secret_key' => 'existing-secret',
        ]);

        $this->assertSame('https://s3.eu-central-1.amazonaws.com', $config['endpoint']);
        $this->assertSame('eu-central-1', $config['region']);
        $this->assertSame('my-bucket', $config['bucket']);
        $this->assertSame('backups', $config['prefix']);
        $this->assertSame('AKIA', $config['access_key']);
        $this->assertSame('existing-secret', $config['secret_key']);
        $this->assertFalse($config['path_style']);

        $keptEndpoint = StorageDestinationService::normalizeS3Config([
            'bucket' => 'my-bucket',
            'access_key' => 'AKIA',
            'secret_key' => 'fresh',
        ], [
            'endpoint' => 'https://legacy.example',
            'region' => 'us-east-1',
        ]);
        $this->assertSame('https://legacy.example', $keptEndpoint['endpoint']);
        $this->assertSame('fresh', $keptEndpoint['secret_key']);
    }

    public function testNormalizeS3ConfigRejectsInvalidBucket(): void
    {
        $this->expectException(StorageException::class);
        try {
            StorageDestinationService::normalizeS3Config([
                'endpoint' => 'https://s3.example.com',
                'bucket' => 'x',
                'access_key' => 'a',
                'secret_key' => 's',
            ]);
        } catch (StorageException $e) {
            $this->assertSame('BUCKET_INVALID', $e->errorCode());
            throw $e;
        }
    }
}
