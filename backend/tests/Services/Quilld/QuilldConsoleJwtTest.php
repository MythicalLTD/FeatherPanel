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

namespace App\Tests\Services\Quilld;

use PHPUnit\Framework\TestCase;
use App\Services\Quilld\QuilldConsoleJwt;

/**
 * Pure JWT mint + socket URL builder — no App / network.
 */
class QuilldConsoleJwtTest extends TestCase
{
    private const TOKEN = 'daemon-secret-for-unit-tests';
    private const TOKEN_ID = 'token-id-abc';
    private const WEBSPACE = 'webspace-uuid-001';

    public function testCreateReturnsThreePartJwt(): void
    {
        $jwt = QuilldConsoleJwt::create(self::WEBSPACE, self::TOKEN_ID, self::TOKEN);
        $parts = explode('.', $jwt);
        $this->assertCount(3, $parts);
        $this->assertNotSame('', $parts[0]);
        $this->assertNotSame('', $parts[1]);
        $this->assertNotSame('', $parts[2]);
    }

    public function testCreateHeaderIncludesKidAndHs256(): void
    {
        $jwt = QuilldConsoleJwt::create(self::WEBSPACE, self::TOKEN_ID, self::TOKEN);
        $header = $this->decodePart(explode('.', $jwt)[0]);

        $this->assertSame('HS256', $header['alg']);
        $this->assertSame('JWT', $header['typ']);
        $this->assertSame(self::TOKEN_ID, $header['kid']);
    }

    public function testCreatePayloadClaims(): void
    {
        $before = time();
        $jwt = QuilldConsoleJwt::create(
            self::WEBSPACE,
            self::TOKEN_ID,
            self::TOKEN,
            120,
            ['console.output', 'console.send'],
            'user-uuid-9',
        );
        $after = time();
        $payload = $this->decodePart(explode('.', $jwt)[1]);

        $this->assertSame(self::WEBSPACE, $payload['sub']);
        $this->assertSame('websocket', $payload['scope']);
        $this->assertSame(['console.output', 'console.send'], $payload['permissions']);
        $this->assertSame('user-uuid-9', $payload['user']);
        $this->assertGreaterThanOrEqual($before, $payload['iat']);
        $this->assertLessThanOrEqual($after, $payload['iat']);
        $this->assertSame($payload['iat'] + 120, $payload['exp']);
    }

    public function testCreateDefaultsPermissionsToStarAndOmitsEmptyUser(): void
    {
        $jwt = QuilldConsoleJwt::create(self::WEBSPACE, self::TOKEN_ID, self::TOKEN, 60, [], '');
        $payload = $this->decodePart(explode('.', $jwt)[1]);

        $this->assertSame(['*'], $payload['permissions']);
        $this->assertArrayNotHasKey('user', $payload);
    }

    public function testCreateFiltersEmptyPermissionStrings(): void
    {
        $jwt = QuilldConsoleJwt::create(self::WEBSPACE, self::TOKEN_ID, self::TOKEN, 60, ['', 'console.output', '']);
        $payload = $this->decodePart(explode('.', $jwt)[1]);
        $this->assertSame(['console.output'], $payload['permissions']);
    }

    public function testCreateTtlAtLeastOneSecond(): void
    {
        $jwt = QuilldConsoleJwt::create(self::WEBSPACE, self::TOKEN_ID, self::TOKEN, 0);
        $payload = $this->decodePart(explode('.', $jwt)[1]);
        $this->assertSame($payload['iat'] + 1, $payload['exp']);
    }

    public function testSignatureVerifiesWithHmac(): void
    {
        $jwt = QuilldConsoleJwt::create(self::WEBSPACE, self::TOKEN_ID, self::TOKEN);
        [$header, $payload, $sig] = explode('.', $jwt);
        $expected = rtrim(strtr(base64_encode(hash_hmac('sha256', $header . '.' . $payload, self::TOKEN, true)), '+/', '-_'), '=');
        $this->assertSame($expected, $sig);
    }

    public function testBuildSocketUrlWithPort(): void
    {
        $url = QuilldConsoleJwt::buildSocketUrl([
            'scheme' => 'https',
            'fqdn' => 'node.example',
            'daemonListen' => 8443,
            'behind_proxy' => false,
        ], self::WEBSPACE);

        $this->assertSame('wss://node.example:8443/api/webspaces/' . self::WEBSPACE . '/ws', $url);
    }

    public function testBuildSocketUrlBehindProxyOmitsPort(): void
    {
        $url = QuilldConsoleJwt::buildSocketUrl([
            'scheme' => 'http',
            'fqdn' => 'proxy.example',
            'daemonListen' => 8080,
            'behind_proxy' => true,
        ], 'ws-2');

        $this->assertSame('ws://proxy.example/api/webspaces/ws-2/ws', $url);
    }

    public function testDefaultTtlConstant(): void
    {
        $this->assertSame(600, QuilldConsoleJwt::DEFAULT_TTL_SECONDS);
    }

    /**
     * @return array<string, mixed>
     */
    private function decodePart(string $part): array
    {
        $json = base64_decode(strtr($part, '-_', '+/'), true);
        $this->assertNotFalse($json);
        $data = json_decode($json, true);
        $this->assertIsArray($data);

        return $data;
    }
}
