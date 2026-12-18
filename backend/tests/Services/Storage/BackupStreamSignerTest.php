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
use App\Services\Storage\StorageException;
use App\Services\Storage\BackupStreamSigner;

final class BackupStreamSignerTest extends TestCase
{
    private mixed $previousEnv;
    private bool $hadEnv;
    private mixed $previousArray;

    protected function setUp(): void
    {
        $this->previousEnv = getenv('DATABASE_ENCRYPTION_KEY');
        $this->hadEnv = array_key_exists('DATABASE_ENCRYPTION_KEY', $_ENV);
        $this->previousArray = $this->hadEnv ? $_ENV['DATABASE_ENCRYPTION_KEY'] : null;
        $key = 'test-backup-stream-signing-key';
        putenv('DATABASE_ENCRYPTION_KEY=' . $key);
        $_ENV['DATABASE_ENCRYPTION_KEY'] = $key;
        $_SERVER['DATABASE_ENCRYPTION_KEY'] = $key;
    }

    protected function tearDown(): void
    {
        if ($this->previousEnv === false) {
            putenv('DATABASE_ENCRYPTION_KEY');
        } else {
            putenv('DATABASE_ENCRYPTION_KEY=' . $this->previousEnv);
        }
        if ($this->hadEnv) {
            $_ENV['DATABASE_ENCRYPTION_KEY'] = $this->previousArray;
        } else {
            unset($_ENV['DATABASE_ENCRYPTION_KEY']);
        }
        if (isset($_SERVER['DATABASE_ENCRYPTION_KEY'])) {
            if ($this->previousEnv === false) {
                unset($_SERVER['DATABASE_ENCRYPTION_KEY']);
            } else {
                $_SERVER['DATABASE_ENCRYPTION_KEY'] = $this->previousEnv;
            }
        }
    }

    public function testVerifyAcceptsValidSignature(): void
    {
        $uuid = 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee';
        $expires = time() + 600;
        $sig = hash_hmac('sha256', 'backup-stream|' . $uuid . '|' . $expires, 'test-backup-stream-signing-key');

        $this->assertTrue(BackupStreamSigner::verify($uuid, $expires, $sig));
        $this->assertTrue(BackupStreamSigner::verify($uuid, (string) $expires, $sig));
    }

    public function testVerifyRejectsExpiredWrongOrMalformed(): void
    {
        $uuid = 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee';
        $expires = time() + 600;
        $sig = hash_hmac('sha256', 'backup-stream|' . $uuid . '|' . $expires, 'test-backup-stream-signing-key');

        $this->assertFalse(BackupStreamSigner::verify($uuid, time() - 1, $sig));
        $this->assertFalse(BackupStreamSigner::verify($uuid, $expires, 'deadbeef'));
        $this->assertFalse(BackupStreamSigner::verify($uuid, $expires, null));
        $this->assertFalse(BackupStreamSigner::verify($uuid, 'not-a-number', $sig));
        $this->assertFalse(BackupStreamSigner::verify('other-uuid', $expires, $sig));
    }

    public function testVerifyRelayUsesSeparatePayload(): void
    {
        $uuid = '11111111-2222-3333-4444-555555555555';
        $expires = time() + 3600;
        $relaySig = hash_hmac('sha256', 'backup-stream|relay|' . $uuid . '|' . $expires, 'test-backup-stream-signing-key');
        $downloadSig = hash_hmac('sha256', 'backup-stream|' . $uuid . '|' . $expires, 'test-backup-stream-signing-key');

        $this->assertTrue(BackupStreamSigner::verifyRelay($uuid, $expires, $relaySig));
        $this->assertFalse(BackupStreamSigner::verifyRelay($uuid, $expires, $downloadSig));
        $this->assertFalse(BackupStreamSigner::verify($uuid, $expires, $relaySig));
        $this->assertFalse(BackupStreamSigner::verifyRelay($uuid, time() - 5, $relaySig));
    }

    public function testMissingEncryptionKeyThrows(): void
    {
        putenv('DATABASE_ENCRYPTION_KEY');
        unset($_ENV['DATABASE_ENCRYPTION_KEY'], $_SERVER['DATABASE_ENCRYPTION_KEY']);

        $this->expectException(StorageException::class);
        $this->expectExceptionMessage('The panel has no encryption key');

        BackupStreamSigner::verify('uuid', time() + 60, 'anything');
    }
}
