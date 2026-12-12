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

use PHPUnit\Framework\TestCase;
use App\Services\Wings\WingsConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Services\Wings\Exceptions\WingsRequestException;
use App\Services\Wings\Exceptions\WingsAuthenticationException;

class WingsConnectionPureTest extends TestCase
{
    public function testGettersAuthTokenAndDaemonFlags(): void
    {
        $conn = new WingsConnection('node.example.com', 8443, 'https', 'secret-token', 12, false, 'wings_rs');

        $this->assertSame('https://node.example.com:8443', $conn->getBaseUrl());
        $this->assertSame('secret-token', $conn->getAuthToken());
        $this->assertSame('wings_rs', $conn->getDaemonType());
        $this->assertTrue($conn->isWingsRs());
        $this->assertInstanceOf(\App\Services\Wings\Utils\TokenGenerator::class, $conn->getTokenGenerator());
    }

    public function testBehindProxyOmitsPortFromBaseUrl(): void
    {
        $conn = new WingsConnection('panel.example.com', 443, 'https', 'tok', 5, true, 'featherwings');

        $this->assertSame('https://panel.example.com', $conn->getBaseUrl());
        $this->assertFalse($conn->isWingsRs());
        $this->assertSame('featherwings', $conn->getDaemonType());
    }

    public function testInvalidDaemonTypeNormalizesToFeatherWings(): void
    {
        $conn = new WingsConnection('127.0.0.1', 8080, 'http', '', 5, false, 'unknown-daemon');

        $this->assertSame('featherwings', $conn->getDaemonType());
        $this->assertFalse($conn->isWingsRs());
        $this->assertSame('http://127.0.0.1:8080', $conn->getBaseUrl());
    }

    public function testSetAuthTokenUpdatesAndClearsBearer(): void
    {
        $conn = new WingsConnection('host', 8443, 'https', 'initial', 5);
        $conn->setAuthToken('rotated');
        $this->assertSame('rotated', $conn->getAuthToken());

        $conn->setAuthToken('');
        $this->assertSame('', $conn->getAuthToken());
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function dnsErrorCases(): iterable
    {
        yield 'could not resolve' => ['Could not resolve host: node.example.com', true];
        yield 'name not known' => ['Name or service not known', true];
        yield 'temporary failure' => ['Temporary failure in name resolution', true];
        yield 'curl 6' => ['cURL error 6: Could not resolve host', true];
        yield 'unrelated' => ['Connection refused', false];
    }

    #[DataProvider('dnsErrorCases')]
    public function testIsDnsResolutionError(string $message, bool $expected): void
    {
        $conn = new WingsConnection('host', 8443, 'https', 'tok', 5);
        $method = new \ReflectionMethod(WingsConnection::class, 'isDnsResolutionError');
        $method->setAccessible(true);

        $this->assertSame($expected, $method->invoke($conn, new \RuntimeException($message)));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function timeoutErrorCases(): iterable
    {
        yield 'timeout' => ['Operation timeout after 10000ms', true];
        yield 'timed out' => ['Connection timed out', true];
        yield 'curl 28' => ['cURL error 28: Operation timed out', true];
        yield 'unrelated' => ['HTTP 500', false];
    }

    #[DataProvider('timeoutErrorCases')]
    public function testIsTimeoutError(string $message, bool $expected): void
    {
        $conn = new WingsConnection('host', 8443, 'https', 'tok', 5);
        $method = new \ReflectionMethod(WingsConnection::class, 'isTimeoutError');
        $method->setAccessible(true);

        $this->assertSame($expected, $method->invoke($conn, new \RuntimeException($message)));
    }

    public function testHandleHttpErrorThrowsAuthenticationFor401And403(): void
    {
        $conn = new WingsConnection('host', 8443, 'https', 'tok', 5);
        $method = new \ReflectionMethod(WingsConnection::class, 'handleHttpError');
        $method->setAccessible(true);

        try {
            $method->invoke($conn, 401, ['error' => 'bad token'], '/api/system');
            $this->fail('Expected WingsAuthenticationException');
        } catch (WingsAuthenticationException $e) {
            $this->assertSame(401, $e->getCode());
            $this->assertStringContainsString('Authentication failed', $e->getMessage());
            $this->assertStringContainsString('bad token', $e->getMessage());
        }

        try {
            $method->invoke($conn, 403, ['message' => 'denied'], '/api/system');
            $this->fail('Expected WingsAuthenticationException');
        } catch (WingsAuthenticationException $e) {
            $this->assertSame(403, $e->getCode());
            $this->assertStringContainsString('Access forbidden', $e->getMessage());
        }
    }

    public function testHandleHttpErrorThrowsRequestExceptionWithRequestId(): void
    {
        $conn = new WingsConnection('host', 8443, 'https', 'tok', 5);
        $method = new \ReflectionMethod(WingsConnection::class, 'handleHttpError');
        $method->setAccessible(true);

        try {
            $method->invoke($conn, 404, ['error' => 'missing', 'request_id' => 'req-99'], '/api/servers/x');
            $this->fail('Expected WingsRequestException');
        } catch (WingsRequestException $e) {
            $this->assertSame(404, $e->getCode());
            $this->assertSame('req-99', $e->getRequestId());
            $this->assertStringContainsString('missing', $e->getMessage());
            $this->assertStringContainsString('wings_request_id=req-99', $e->getMessage());
            $this->assertSame(['error' => 'missing', 'request_id' => 'req-99'], $e->getResponseBody());
        }
    }
}
