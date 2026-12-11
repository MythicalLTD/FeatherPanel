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

namespace Tests\PanelExtras;

require_once __DIR__ . '/PanelFixture.php';

use App\Chat\User;
use App\Chat\Database;
use App\Helpers\PasswordHasher;
use PHPUnit\Framework\TestCase;

/**
 * Argon2id for new hashes, bcrypt keeps working and is upgraded after a successful login.
 */
final class PasswordHasherTest extends TestCase
{
    use PanelFixture;

    protected function setUp(): void
    {
        $this->bootPanel([]);
    }

    protected function tearDown(): void
    {
        $this->cleanupPanel();
    }

    public function testNewHashesUseArgon2idWhenAvailable(): void
    {
        $hash = PasswordHasher::hash('correct horse');
        if (defined('PASSWORD_ARGON2ID')) {
            $this->assertStringStartsWith('$argon2id$', $hash);
            $this->assertSame(PASSWORD_ARGON2ID, PasswordHasher::algorithm());
        } else {
            $this->assertSame(PASSWORD_DEFAULT, PasswordHasher::algorithm());
        }
        $this->assertTrue(PasswordHasher::verify('correct horse', $hash));
        $this->assertFalse(PasswordHasher::verify('wrong', $hash));
        $this->assertFalse(PasswordHasher::needsRehash($hash));
        $this->assertFalse(PasswordHasher::verify('x', null));
        $this->assertFalse(PasswordHasher::verify('x', ''));
        $this->assertFalse(PasswordHasher::verify('anything', PasswordHasher::timingDummyHash()));
    }

    public function testExistingBcryptHashesStillVerifyAndAreFlaggedForUpgrade(): void
    {
        $bcrypt = password_hash('legacy-pass', PASSWORD_BCRYPT);
        $this->assertTrue(PasswordHasher::verify('legacy-pass', $bcrypt));
        $this->assertFalse(PasswordHasher::verify('legacy-pas', $bcrypt));
        if (defined('PASSWORD_ARGON2ID')) {
            $this->assertTrue(PasswordHasher::needsRehash($bcrypt));
        }
    }

    public function testLoginUpgradesBcryptHashInPlace(): void
    {
        if (!defined('PASSWORD_ARGON2ID')) {
            $this->markTestSkipped('PHP was built without Argon2');
        }
        $bcrypt = password_hash('legacy-pass', PASSWORD_BCRYPT);
        $user = $this->makeUser('legacy', 1, 'legacy-pass', $bcrypt);
        $token = $user['remember_token'];

        $this->assertTrue(PasswordHasher::upgradeAfterLogin($user, 'legacy-pass'));
        $fresh = User::getUserById((int) $user['id']);
        $this->assertStringStartsWith('$argon2id$', $fresh['password']);
        $this->assertTrue(PasswordHasher::verify('legacy-pass', $fresh['password']));
        $this->assertFalse(PasswordHasher::verify('wrong', $fresh['password']));
        $this->assertSame($token, $fresh['remember_token'], 'sessions stay valid');

        // Already current: nothing to do.
        $this->assertFalse(PasswordHasher::upgradeAfterLogin($fresh, 'legacy-pass'));
        // A stale row (hash changed meanwhile) is never overwritten.
        $this->assertFalse(PasswordHasher::upgradeAfterLogin(['id' => $user['id'], 'password' => $bcrypt], 'legacy-pass'));
        $this->assertSame($fresh['password'], User::getUserById((int) $user['id'])['password']);
    }

    public function testNoHashColumnOverflow(): void
    {
        $stmt = Database::getPdoConnection()->query("SELECT CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'featherpanel_users' AND COLUMN_NAME = 'password'");
        $this->assertGreaterThanOrEqual(strlen(PasswordHasher::hash(str_repeat('p', 72))), (int) $stmt->fetchColumn());
    }
}
