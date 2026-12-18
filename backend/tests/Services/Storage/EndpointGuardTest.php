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

final class EndpointGuardTest extends TestCase
{
    private mixed $previousAllow;
    private bool $hadAllowEnv;
    private mixed $previousAllowArray;

    protected function setUp(): void
    {
        EndpointGuard::$resolver = null;
        $this->previousAllow = getenv(EndpointGuard::ENV_ALLOW_PRIVATE);
        $this->hadAllowEnv = array_key_exists(EndpointGuard::ENV_ALLOW_PRIVATE, $_ENV);
        $this->previousAllowArray = $this->hadAllowEnv ? $_ENV[EndpointGuard::ENV_ALLOW_PRIVATE] : null;
        putenv(EndpointGuard::ENV_ALLOW_PRIVATE);
        unset($_ENV[EndpointGuard::ENV_ALLOW_PRIVATE], $_SERVER[EndpointGuard::ENV_ALLOW_PRIVATE]);
    }

    protected function tearDown(): void
    {
        EndpointGuard::$resolver = null;
        if ($this->previousAllow === false) {
            putenv(EndpointGuard::ENV_ALLOW_PRIVATE);
        } else {
            putenv(EndpointGuard::ENV_ALLOW_PRIVATE . '=' . $this->previousAllow);
        }
        if ($this->hadAllowEnv) {
            $_ENV[EndpointGuard::ENV_ALLOW_PRIVATE] = $this->previousAllowArray;
        } else {
            unset($_ENV[EndpointGuard::ENV_ALLOW_PRIVATE]);
        }
        unset($_SERVER[EndpointGuard::ENV_ALLOW_PRIVATE]);
    }

    public function testAssertShapeAcceptsHttps(): void
    {
        EndpointGuard::assertShape('https://s3.example.com');
        EndpointGuard::assertShape('https://s3.example.com:8443/path');
        $this->assertTrue(true);
    }

    public function testAssertShapeRejectsBadUrls(): void
    {
        $cases = [
            ['not-a-url', 'ENDPOINT_INVALID'],
            ['https://user:pass@evil.example/', 'ENDPOINT_INVALID'],
            ['http://s3.example.com', 'ENDPOINT_NOT_HTTPS'],
            ['ftp://s3.example.com', 'ENDPOINT_NOT_HTTPS'],
        ];
        foreach ($cases as [$url, $code]) {
            try {
                EndpointGuard::assertShape($url);
                $this->fail('Expected StorageException for ' . $url);
            } catch (StorageException $e) {
                $this->assertSame($code, $e->errorCode());
                $this->assertSame(422, $e->status());
            }
        }
    }

    public function testAssertShapeAllowsHttpWhenPrivateEndpointsEnabled(): void
    {
        putenv(EndpointGuard::ENV_ALLOW_PRIVATE . '=true');
        $_ENV[EndpointGuard::ENV_ALLOW_PRIVATE] = 'true';
        $this->assertTrue(EndpointGuard::allowPrivate());
        EndpointGuard::assertShape('http://minio.local:9000');
    }

    public function testResolveHostRejectsInvalidAndPrivate(): void
    {
        try {
            EndpointGuard::resolveHost('');
            $this->fail('empty host');
        } catch (StorageException $e) {
            $this->assertSame('ENDPOINT_INVALID', $e->errorCode());
        }

        try {
            EndpointGuard::resolveHost('bad host!');
            $this->fail('invalid chars');
        } catch (StorageException $e) {
            $this->assertSame('ENDPOINT_INVALID', $e->errorCode());
        }

        try {
            EndpointGuard::resolveHost('127.0.0.1');
            $this->fail('loopback');
        } catch (StorageException $e) {
            $this->assertSame('ENDPOINT_PRIVATE_ADDRESS', $e->errorCode());
        }

        $this->assertSame(['8.8.8.8'], EndpointGuard::resolveHost('8.8.8.8'));
    }

    public function testResolveHostUsesResolverSeam(): void
    {
        EndpointGuard::$resolver = static fn (string $host): array => $host === 'cdn.example' ? ['1.1.1.1', '1.0.0.1'] : [];
        $this->assertSame(['1.1.1.1', '1.0.0.1'], EndpointGuard::resolveHost('cdn.example'));

        EndpointGuard::$resolver = static fn (string $host): array => [];
        try {
            EndpointGuard::resolveHost('missing.example');
            $this->fail('unresolvable');
        } catch (StorageException $e) {
            $this->assertSame('ENDPOINT_UNRESOLVABLE', $e->errorCode());
        }

        EndpointGuard::$resolver = static fn (string $host): array => ['10.0.0.5'];
        try {
            EndpointGuard::resolveHost('private.example');
            $this->fail('private');
        } catch (StorageException $e) {
            $this->assertSame('ENDPOINT_PRIVATE_ADDRESS', $e->errorCode());
        }
    }

    public function testPinBuildsCurlResolveForHostnames(): void
    {
        EndpointGuard::$resolver = static fn (string $host): array => ['1.1.1.1'];
        $opts = EndpointGuard::pin(['https://bucket.example:8443/path']);

        $this->assertArrayHasKey('curl', $opts);
        $this->assertSame(['bucket.example:8443:1.1.1.1'], $opts['curl'][CURLOPT_RESOLVE]);
    }

    public function testPinSkipsResolveEntryForLiteralIp(): void
    {
        $opts = EndpointGuard::pin(['https://8.8.8.8/']);
        $this->assertSame([], $opts);
    }

    public function testPinWrapsIpv6InBrackets(): void
    {
        EndpointGuard::$resolver = static fn (string $host): array => ['2001:4860:4860::8888'];
        $opts = EndpointGuard::pin(['https://ipv6.example/']);
        $this->assertSame(['ipv6.example:443:[2001:4860:4860::8888]'], $opts['curl'][CURLOPT_RESOLVE]);
    }
}
