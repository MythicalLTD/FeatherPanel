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

namespace App\Tests\Services\Storage\Providers;

use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use App\Services\Storage\Providers\ProviderHttp;

/**
 * Pure mock URL rewrite + JSON/error describe helpers (no live HTTP).
 */
class ProviderHttpPureTest extends TestCase
{
    private mixed $previousMock;
    private bool $hadMockEnv;
    private mixed $previousMockArray;

    protected function setUp(): void
    {
        $this->previousMock = getenv(ProviderHttp::MOCK_ENV);
        $this->hadMockEnv = array_key_exists(ProviderHttp::MOCK_ENV, $_ENV);
        $this->previousMockArray = $this->hadMockEnv ? $_ENV[ProviderHttp::MOCK_ENV] : null;
        putenv(ProviderHttp::MOCK_ENV);
        unset($_ENV[ProviderHttp::MOCK_ENV], $_SERVER[ProviderHttp::MOCK_ENV]);
        ProviderHttp::$client = null;
    }

    protected function tearDown(): void
    {
        ProviderHttp::$client = null;
        if ($this->previousMock === false) {
            putenv(ProviderHttp::MOCK_ENV);
        } else {
            putenv(ProviderHttp::MOCK_ENV . '=' . $this->previousMock);
        }
        if ($this->hadMockEnv) {
            $_ENV[ProviderHttp::MOCK_ENV] = $this->previousMockArray;
        } else {
            unset($_ENV[ProviderHttp::MOCK_ENV]);
        }
        unset($_SERVER[ProviderHttp::MOCK_ENV]);
    }

    public function testUrlPassthroughWithoutMock(): void
    {
        $url = 'https://www.googleapis.com/drive/v3/files?q=1';
        $this->assertSame($url, ProviderHttp::url($url));
        $this->assertSame('not-a-url', ProviderHttp::url('not-a-url'));
    }

    public function testUrlRewritesToMockHostPath(): void
    {
        putenv(ProviderHttp::MOCK_ENV . '=http://127.0.0.1:9300/');
        $_ENV[ProviderHttp::MOCK_ENV] = 'http://127.0.0.1:9300/';

        $this->assertSame(
            'http://127.0.0.1:9300/www.googleapis.com/drive/v3/files?q=1',
            ProviderHttp::url('https://www.googleapis.com/drive/v3/files?q=1')
        );
        $this->assertSame(
            'http://127.0.0.1:9300/api.dropboxapi.com/',
            ProviderHttp::url('https://api.dropboxapi.com')
        );
    }

    public function testJsonDecodesObjectOrReturnsEmpty(): void
    {
        $this->assertSame(['a' => 1], ProviderHttp::json(new Response(200, [], '{"a":1}')));
        $this->assertSame([], ProviderHttp::json(new Response(200, [], 'not-json')));
        $this->assertSame([], ProviderHttp::json(new Response(200, [], '"string"')));
        $this->assertSame([], ProviderHttp::json(new Response(200, [], '')));
    }

    public function testDescribePrefersProviderErrorFields(): void
    {
        $this->assertSame(
            'HTTP 400: bad token',
            ProviderHttp::describe(new Response(400, [], '{"error_description":"bad token"}'))
        );
        $this->assertSame(
            'HTTP 403: denied',
            ProviderHttp::describe(new Response(403, [], '{"error":{"message":"denied"}}'))
        );
        $this->assertSame(
            'HTTP 409: conflict',
            ProviderHttp::describe(new Response(409, [], '{"error_summary":"conflict"}'))
        );
        $this->assertSame(
            'HTTP 401: invalid_grant',
            ProviderHttp::describe(new Response(401, [], '{"error":"invalid_grant"}'))
        );
        $this->assertSame('HTTP 500', ProviderHttp::describe(new Response(500, [], '{}')));
    }
}
