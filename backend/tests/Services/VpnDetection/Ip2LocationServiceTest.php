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
use App\Services\VpnDetection\Ip2LocationService;

class Ip2LocationServiceTest extends TestCase
{
    private array $history = [];

    public static function answers(): array
    {
        return [
            'clean' => [['is_proxy' => false], null],
            'proxy without details' => [['is_proxy' => true], 'proxy'],
            'vpn' => [['is_proxy' => true, 'proxy' => ['is_vpn' => true]], 'vpn'],
            'tor' => [['is_proxy' => true, 'proxy' => ['is_tor' => true]], 'tor'],
            'residential proxy' => [['is_proxy' => true, 'proxy' => ['is_residential_proxy' => true]], 'proxy'],
            'data center only' => [['is_proxy' => true, 'proxy' => ['is_vpn' => false, 'is_data_center' => true]], null],
            'enterprise network only' => [['is_proxy' => true, 'proxy' => ['is_enterprise_private_network' => true]], null],
        ];
    }

    #[DataProvider('answers')]
    public function testDetections(array $answer, ?string $expected): void
    {
        $result = $this->service($this->json(200, $answer))->check('203.0.113.7');

        $this->assertSame(['success' => true, 'detection' => $expected, 'error' => null], $result);
    }

    public function testKeyIsOnlySentAsBearerToken(): void
    {
        $service = $this->service($this->json(200, ['is_proxy' => false]), $this->json(200, ['is_proxy' => false]));
        $service->check('2001:4860:4860::8888');
        $service->check('203.0.113.7', 'my-key');

        $first = $this->history[0]['request'];
        parse_str($first->getUri()->getQuery(), $query);
        $this->assertSame('https', $first->getUri()->getScheme());
        $this->assertSame('api.ip2location.io', $first->getUri()->getHost());
        $this->assertSame('2001:4860:4860::8888', $query['ip']);
        $this->assertFalse($first->hasHeader('Authorization'));

        $second = $this->history[1]['request'];
        $this->assertSame('Bearer my-key', $second->getHeaderLine('Authorization'));
        $this->assertStringNotContainsString('my-key', (string) $second->getUri());
    }

    public function testFailuresAreReportedAndNeverCountAsDetection(): void
    {
        $service = $this->service(
            $this->json(401, ['error' => ['error_code' => 10000, 'error_message' => 'Invalid API key.']]),
            new Response(502, [], '<html>'),
            $this->json(200, ['ip' => '203.0.113.7']),
            new ConnectException('timeout, sent my-key', new Request('GET', '/')),
        );

        $this->assertSame('Invalid API key. (HTTP 401)', $service->check('203.0.113.7')['error']);
        foreach ([1, 2, 3] as $ignored) {
            $result = $service->check('203.0.113.7', 'my-key');
            $this->assertFalse($result['success']);
            $this->assertNull($result['detection']);
            $this->assertStringNotContainsString('my-key', (string) $result['error']);
        }
    }

    private function json(int $status, array $body): Response
    {
        return new Response($status, [], json_encode($body));
    }

    private function service(mixed ...$queue): Ip2LocationService
    {
        $stack = HandlerStack::create(new MockHandler($queue));
        $stack->push(Middleware::history($this->history));

        return new Ip2LocationService(new Client(['handler' => $stack, 'http_errors' => false]));
    }
}
