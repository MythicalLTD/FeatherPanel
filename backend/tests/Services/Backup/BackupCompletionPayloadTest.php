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

namespace App\Tests\Services\Backup;

use PHPUnit\Framework\TestCase;
use App\Services\Backup\BackupCompletionPayload;
use PHPUnit\Framework\Attributes\DataProvider;

class BackupCompletionPayloadTest extends TestCase
{
    public function testParseSuccessfulPayload(): void
    {
        $before = gmdate('Y-m-d H:i:s');
        $data = BackupCompletionPayload::parse([
            'successful' => true,
            'checksum' => 'abc123',
            'checksum_type' => 'sha1',
            'size' => 4096,
        ]);
        $after = gmdate('Y-m-d H:i:s');

        $this->assertNotNull($data);
        $this->assertSame(1, $data['is_successful']);
        $this->assertSame(0, $data['is_locked']);
        $this->assertSame('abc123', $data['checksum']);
        $this->assertSame(4096, $data['bytes']);
        $this->assertGreaterThanOrEqual($before, $data['completed_at']);
        $this->assertLessThanOrEqual($after, $data['completed_at']);
        $this->assertArrayNotHasKey('checksum_type', $data);
    }

    public function testParseFailedPayloadOmitsChecksumAndBytes(): void
    {
        $data = BackupCompletionPayload::parse(['successful' => false]);

        $this->assertNotNull($data);
        $this->assertSame(0, $data['is_successful']);
        $this->assertSame(0, $data['is_locked']);
        $this->assertArrayHasKey('completed_at', $data);
        $this->assertArrayNotHasKey('checksum', $data);
        $this->assertArrayNotHasKey('bytes', $data);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidBodies(): iterable
    {
        yield 'missing successful' => [[]];
        yield 'successful not bool' => [['successful' => 1]];
        yield 'successful string' => [['successful' => 'true']];
        yield 'success missing checksum' => [['successful' => true, 'checksum_type' => 'sha1', 'size' => 1]];
        yield 'success non-string checksum' => [['successful' => true, 'checksum' => 1, 'checksum_type' => 'sha1', 'size' => 1]];
        yield 'success missing checksum_type' => [['successful' => true, 'checksum' => 'x', 'size' => 1]];
        yield 'success non-string checksum_type' => [['successful' => true, 'checksum' => 'x', 'checksum_type' => 1, 'size' => 1]];
        yield 'success missing size' => [['successful' => true, 'checksum' => 'x', 'checksum_type' => 'sha1']];
        yield 'success size as string' => [['successful' => true, 'checksum' => 'x', 'checksum_type' => 'sha1', 'size' => '10']];
        yield 'success negative size' => [['successful' => true, 'checksum' => 'x', 'checksum_type' => 'sha1', 'size' => -1]];
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('invalidBodies')]
    public function testParseReturnsNullForInvalidBodies(array $body): void
    {
        $this->assertNull(BackupCompletionPayload::parse($body));
    }

    public function testParseSuccessfulAcceptsZeroSize(): void
    {
        $data = BackupCompletionPayload::parse([
            'successful' => true,
            'checksum' => '',
            'checksum_type' => 'sha256',
            'size' => 0,
        ]);

        $this->assertNotNull($data);
        $this->assertSame(1, $data['is_successful']);
        $this->assertSame('', $data['checksum']);
        $this->assertSame(0, $data['bytes']);
    }
}
