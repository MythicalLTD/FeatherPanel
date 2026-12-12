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
use App\Services\Storage\S3SigV4;

final class S3SigV4Test extends TestCase
{
    private function signer(): S3SigV4
    {
        return new S3SigV4('AKIDEXAMPLE', 'wJalrXUtnFEMI/K7MDENG+bPxRfiCYEXAMPLEKEY', 'eu-central-1');
    }

    public function testCanonicalQuerySortsAndEncodes(): void
    {
        $this->assertSame(
            'a=1&b=2&uploadId=abc%2Fdef%2B%3D%3D&z=9',
            S3SigV4::canonicalQuery([
                'z' => '9',
                'a' => '1',
                'uploadId' => 'abc/def+==',
                'b' => '2',
            ])
        );
        $this->assertSame('', S3SigV4::canonicalQuery([]));
    }

    public function testPresignClampsExpiresAndIncludesRequiredParams(): void
    {
        $t = gmmktime(12, 0, 0, 1, 15, 2026);
        $url = $this->signer()->presign('put', 'https://s3.example.com:9000/bucket/key', [], 0, $t);

        $this->assertStringContainsString('X-Amz-Expires=1', $url);
        $this->assertStringContainsString('X-Amz-Algorithm=AWS4-HMAC-SHA256', $url);
        $this->assertStringContainsString('X-Amz-SignedHeaders=host', $url);
        $this->assertStringContainsString('X-Amz-Credential=AKIDEXAMPLE%2F20260115%2Feu-central-1%2Fs3%2Faws4_request', $url);
        $this->assertStringContainsString('s3.example.com:9000', $url);
        $this->assertMatchesRegularExpression('/X-Amz-Signature=[0-9a-f]{64}$/', $url);

        $long = $this->signer()->presign('GET', 'https://s3.example.com/b/k', [], 9999999, $t);
        $this->assertStringContainsString('X-Amz-Expires=604800', $long);
    }

    public function testPresignOmitsDefaultHttpsPort(): void
    {
        $t = gmmktime(12, 0, 0, 1, 15, 2026);
        $url = $this->signer()->presign('GET', 'https://s3.example.com:443/bucket/key', [], 60, $t);
        $this->assertStringContainsString('https://s3.example.com/bucket/key?', $url);
        $this->assertStringNotContainsString(':443', parse_url($url, PHP_URL_HOST) . ':' . (parse_url($url, PHP_URL_PORT) ?? ''));
    }

    public function testSignHeadersAddsAuthorizationAndHashesPayload(): void
    {
        $t = gmmktime(12, 0, 0, 1, 15, 2026);
        $headers = $this->signer()->signHeaders(
            'POST',
            'https://s3.example.com/bucket/key',
            ['uploads' => ''],
            ['Content-Type' => 'application/xml'],
            '<xml/>',
            $t
        );

        $this->assertArrayHasKey('authorization', $headers);
        $this->assertStringStartsWith('AWS4-HMAC-SHA256 Credential=AKIDEXAMPLE/', $headers['authorization']);
        $this->assertSame(hash('sha256', '<xml/>'), $headers['x-amz-content-sha256']);
        $this->assertSame('20260115T120000Z', $headers['x-amz-date']);
        $this->assertArrayNotHasKey('host', $headers);
        $this->assertSame('application/xml', $headers['content-type']);
    }

    public function testPresignIsDeterministicForFixedNow(): void
    {
        $t = gmmktime(23, 7, 26, 10, 27, 2026);
        $a = $this->signer()->presign('PUT', 'https://s3.example.com/my-bucket/backups/srv%20uuid/b.tar.gz', [
            'partNumber' => '3',
            'uploadId' => 'abc/def+==',
        ], 3600, $t);
        $b = $this->signer()->presign('PUT', 'https://s3.example.com/my-bucket/backups/srv%20uuid/b.tar.gz', [
            'partNumber' => '3',
            'uploadId' => 'abc/def+==',
        ], 3600, $t);

        $this->assertSame($a, $b);
        $this->assertStringEndsWith('X-Amz-Signature=979b51a754509065a43157e62f0c8a82987148ee4813689b52b059f648c4c1c5', $a);
    }
}
