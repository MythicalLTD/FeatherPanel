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
use App\Services\Wings\WingsResponse;
use PHPUnit\Framework\Attributes\DataProvider;

class WingsResponseTest extends TestCase
{
    /**
     * @return iterable<string, array{int, bool}>
     */
    public static function statusSuccessCases(): iterable
    {
        yield '200' => [200, true];
        yield '201' => [201, true];
        yield '204' => [204, true];
        yield '299' => [299, true];
        yield '199' => [199, false];
        yield '300' => [300, false];
        yield '400' => [400, false];
        yield '500' => [500, false];
    }

    #[DataProvider('statusSuccessCases')]
    public function testIsSuccessfulDependsOnStatusCode(int $status, bool $ok): void
    {
        $response = new WingsResponse(['ok' => true], $status);
        $this->assertSame($ok, $response->isSuccessful());
        $this->assertSame($status, $response->getStatusCode());
    }

    public function testGetDataAndAccessorsForArrayPayload(): void
    {
        $data = ['state' => 'running', 'error' => 'boom', 'message' => 'ignored when error set'];
        $response = new WingsResponse($data, 500);

        $this->assertSame($data, $response->getData());
        $this->assertSame('running', $response->get('state'));
        $this->assertSame('fallback', $response->get('missing', 'fallback'));
        $this->assertTrue($response->has('state'));
        $this->assertFalse($response->has('missing'));
        $this->assertSame('boom', $response->getError());
        $this->assertSame($data, $response->toArray());
        $this->assertSame(json_encode($data), $response->getRawBody());
    }

    public function testGetErrorPrefersMessageWhenErrorMissing(): void
    {
        $response = new WingsResponse(['message' => 'node offline'], 503);
        $this->assertSame('node offline', $response->getError());
    }

    public function testStringPayloadHelpers(): void
    {
        $response = new WingsResponse('raw-file-bytes', 200);

        $this->assertSame('raw-file-bytes', $response->getData());
        $this->assertSame('raw-file-bytes', $response->getRawBody());
        $this->assertSame(['content' => 'raw-file-bytes'], $response->toArray());
        $this->assertSame('Unknown error', $response->getError());
        $this->assertNull($response->get('anything'));
        $this->assertFalse($response->has('anything'));
    }

    public function testDefaultStatusIs200(): void
    {
        $response = new WingsResponse([]);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue($response->isSuccessful());
        $this->assertSame('Unknown error', $response->getError());
    }
}
