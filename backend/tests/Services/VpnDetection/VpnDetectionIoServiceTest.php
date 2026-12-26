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
use App\Services\VpnDetection\VpnDetectionIoService;

class VpnDetectionIoServiceTest extends TestCase
{
    private array $history = [];

    public static function detections(): array
    {
        return [
            'clean' => [[], null],
            'vpn' => [['is_vpn' => true], 'vpn'],
            'tor' => [['is_tor' => true], 'tor'],
            'datacenter proxy' => [['is_dcproxy' => true], 'proxy'],
            'privacy relay' => [['is_relay' => true], null],
            'privacy relay that is a proxy too' => [['is_relay' => true, 'is_pubproxy' => true], null],
            'home user in a proxy network' => [['is_resproxy' => true], null],
            'hosting only' => [['is_hosting' => true], null],
        ];
    }

    #[DataProvider('detections')]
    public function testDetections(array $flags, ?string $expected): void
    {
        $result = $this->service($this->answer($flags))->check('203.0.113.7', 'my-key');

        $this->assertSame(['success' => true, 'detection' => $expected, 'error' => null], $result);
    }

    public function testRequestTargetsTheAddressAndOnlySendsAKeyWhenSet(): void
    {
        $service = $this->service($this->answer([]), $this->answer([]));
        $service->check('2001:4860:4860::8888');
        $service->check('203.0.113.7', 'my-key');

        $first = $this->history[0]['request'];
        $this->assertSame('https://api.vpndetection.io/2001:4860:4860::8888', (string) $first->getUri());
        $this->assertFalse($first->hasHeader('X-Api-Key'));
        $this->assertSame('my-key', $this->history[1]['request']->getHeaderLine('X-Api-Key'));
    }

    public function testAnswerWithoutTheVpnFieldIsUnknownNotClean(): void
    {
        $service = $this->service(
            new Response(200, [], json_encode(['is_tor' => false, 'is_relay' => false])),
            new Response(200, [], json_encode(['is_tor' => true, 'is_relay' => false])),
        );

        $result = $service->check('203.0.113.7');
        $this->assertFalse($result['success']);
        $this->assertTrue($result['incomplete']);
        $this->assertSame('tor', $service->check('203.0.113.7')['detection']);
    }

    public function testFailuresAreReportedAndNeverCountAsDetection(): void
    {
        $service = $this->service(
            new Response(401, [], json_encode(['error' => 'invalid API key'])),
            new Response(502, [], '<html>'),
            new ConnectException('timeout', new Request('GET', '/')),
        );

        $this->assertSame('invalid API key (HTTP 401)', $service->check('203.0.113.7')['error']);
        foreach ([1, 2] as $ignored) {
            $result = $service->check('203.0.113.7');
            $this->assertFalse($result['success']);
            $this->assertNull($result['detection']);
            $this->assertArrayNotHasKey('incomplete', $result);
        }
    }

    private function answer(array $flags): Response
    {
        return new Response(200, [], json_encode($flags + ['ip' => '203.0.113.7', 'is_vpn' => false, 'is_tor' => false, 'is_relay' => false]));
    }

    private function service(mixed ...$queue): VpnDetectionIoService
    {
        $stack = HandlerStack::create(new MockHandler($queue));
        $stack->push(Middleware::history($this->history));

        return new VpnDetectionIoService(new Client(['handler' => $stack, 'http_errors' => false]));
    }
}
