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

namespace App\Tests\Services\Moderation;

use App\App;
use App\Chat\User;
use App\Chat\Database;
use App\Helpers\UUIDUtils;
use App\Helpers\AccountBan;
use PHPUnit\Framework\TestCase;
use App\Helpers\ModerationReasonHelper;
use Symfony\Component\HttpFoundation\Request;
use App\Controllers\User\Auth\LoginController;
use App\Services\Moderation\ExpiredModerationService;

/**
 * Temporary bans against real rows: when they stop counting, when the row is cleared,
 * and who gets to read the reason.
 */
class TemporaryBanDatabaseTest extends TestCase
{
    private const PASSWORD = 'Passw0rd!x';

    private array $user;

    protected function setUp(): void
    {
        $app = new App(false, false, true);
        $app->getDatabase();
        $username = 'tempban' . bin2hex(random_bytes(4));
        User::createUser([
            'uuid' => UUIDUtils::generateV4(),
            'username' => $username,
            'first_name' => 'Temp',
            'last_name' => 'Ban',
            'email' => $username . '@example.com',
            'password' => password_hash(self::PASSWORD, PASSWORD_BCRYPT),
            'role_id' => 1,
            'avatar' => 'https://cdn.mythical.systems/featherpanel/logo.png',
            'remember_token' => bin2hex(random_bytes(16)),
        ]);
        $this->user = User::getUserByUsername($username);
    }

    protected function tearDown(): void
    {
        Database::getPdoConnection()->prepare('DELETE FROM featherpanel_users WHERE id = :id')->execute(['id' => (int) $this->user['id']]);
    }

    public function testOnlyExpiredBansAreLifted(): void
    {
        $this->ban(null);
        ExpiredModerationService::run();
        $this->assertTrue(AccountBan::isActive($this->fresh()), 'a ban without an end date stays');

        $this->ban(gmdate('Y-m-d H:i:s', time() + 3600));
        ExpiredModerationService::run();
        $this->assertTrue(AccountBan::isActive($this->fresh()), 'a running temporary ban stays');

        $this->ban(gmdate('Y-m-d H:i:s', time() - 5));
        $this->assertSame('true', $this->fresh()['banned']);
        $this->assertFalse(AccountBan::isActive($this->fresh()), 'an expired ban stops counting before the cron job runs');

        $this->assertGreaterThanOrEqual(1, ExpiredModerationService::run()['users']);
        $user = $this->fresh();
        $this->assertSame('false', $user['banned']);
        $this->assertNull($user['ban_reason']);
        $this->assertNull($user['ban_expires_at']);
    }

    public function testFlagOnlyUnbanDropsTheEndDate(): void
    {
        $this->ban(gmdate('Y-m-d H:i:s', time() + 3600));
        User::updateUser($this->user['uuid'], ['banned' => 'false']);
        $this->assertNull($this->fresh()['ban_expires_at']);
    }

    public function testReasonIsOnlyShownAfterTheRightPassword(): void
    {
        $this->ban(gmdate('Y-m-d H:i:s', time() + 3600));

        $wrong = $this->login('not-the-password');
        $this->assertSame('INVALID_CREDENTIALS', $wrong['error_code']);
        $this->assertStringNotContainsString('Spamming', json_encode($wrong));

        $right = $this->login(self::PASSWORD);
        $this->assertSame('USER_BANNED', $right['error_code']);
        $this->assertSame('Spamming tickets', $right['data']['reason']);
        $this->assertStringEndsWith('Z', $right['data']['expires_at']);
        $this->assertArrayNotHasKey('banned_by_uuid', $right['data']);
    }

    private function ban(?string $expiresAt): void
    {
        $this->assertTrue(User::updateUser($this->user['uuid'], ModerationReasonHelper::banAppliedFields('Spamming tickets', null, $expiresAt)));
    }

    private function fresh(): array
    {
        return User::getUserByUuid($this->user['uuid']);
    }

    private function login(string $password): array
    {
        $request = Request::create('/api/user/auth/login', 'PUT', content: json_encode([
            'username_or_email' => $this->user['username'],
            'password' => $password,
        ]));

        return json_decode((new LoginController())->put($request)->getContent(), true);
    }
}
