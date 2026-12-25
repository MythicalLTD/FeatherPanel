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

namespace App\Tests\Services\VpnDetection;

use GuzzleHttp\Client;
use GuzzleHttp\Middleware;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Exception\ConnectException;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Services\VpnDetection\ProxyCheckService;

class ProxyCheckServiceTest extends TestCase
{
    private array $history = [];

    public static function detections(): array
    {
        return [
            'clean' => [[], null],
            'vpn' => [['vpn' => true, 'anonymous' => true], 'vpn'],
            'proxy' => [['proxy' => true], 'proxy'],
            'tor' => [['tor' => true], 'tor'],
            'hosting only' => [['hosting' => true, 'risk' => 33], null],
            'compromised home user' => [['compromised' => true, 'risk' => 100], null],
        ];
    }

    #[DataProvider('detections')]
    public function testDetections(array $flags, ?string $expected): void
    {
        $result = $this->service($this->answer('ok', $flags))->check('203.0.113.7');

        $this->assertSame(['success' => true, 'detection' => $expected, 'error' => null], $result);
    }

    public function testWarningStillCarriesAResult(): void
    {
        $result = $this->service($this->answer('warning', ['vpn' => true]))->check('203.0.113.7');

        $this->assertSame('vpn', $result['detection']);
    }

    public function testRequestTargetsTheAddressAndOnlySendsAKeyWhenSet(): void
    {
        $service = $this->service($this->answer('ok', []), $this->answer('ok', []));
        $service->check('2001:4860:4860::8888');
        $service->check('203.0.113.7', 'my-key');

        $first = $this->history[0]['request']->getUri();
        $this->assertSame('https', $first->getScheme());
        $this->assertSame('proxycheck.io', $first->getHost());
        $this->assertSame('/v3/2001:4860:4860::8888', $first->getPath());
        $this->assertStringNotContainsString('key=', $first->getQuery());
        $this->assertStringContainsString('key=my-key', $this->history[1]['request']->getUri()->getQuery());
    }

    public function testFailuresAreReportedAndNeverCountAsDetection(): void
    {
        $service = $this->service(
            new Response(429, [], json_encode(['status' => 'denied', 'message' => 'Free queries exhausted'])),
            new Response(502, [], '<html>'),
            new Response(200, [], json_encode(['status' => 'ok'])),
        );

        $this->assertSame('Free queries exhausted (HTTP 429)', $service->check('203.0.113.7')['error']);
        foreach ([1, 2] as $ignored) {
            $result = $service->check('203.0.113.7');
            $this->assertFalse($result['success']);
            $this->assertNull($result['detection']);
        }
    }

    public function testConnectionErrorDoesNotLeakTheKey(): void
    {
        $service = $this->service(new ConnectException(
            'timeout for https://proxycheck.io/v3/203.0.113.7?key=my-key',
            new Request('GET', '/')
        ));
        $result = $service->check('203.0.113.7', 'my-key');

        $this->assertFalse($result['success']);
        $this->assertStringNotContainsString('my-key', (string) $result['error']);
    }

    private function answer(string $status, array $flags): Response
    {
        $detections = $flags + ['proxy' => false, 'vpn' => false, 'tor' => false, 'compromised' => false, 'hosting' => false];

        return new Response(200, [], json_encode(['status' => $status, '203.0.113.7' => ['detections' => $detections], 'query_time' => 1]));
    }

    private function service(mixed ...$queue): ProxyCheckService
    {
        $stack = HandlerStack::create(new MockHandler($queue));
        $stack->push(Middleware::history($this->history));

        return new ProxyCheckService(new Client(['handler' => $stack, 'http_errors' => false]));
    }
}
