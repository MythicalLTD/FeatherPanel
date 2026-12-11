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

namespace App\Tests;

use App\App;
use App\Chat\User;
use App\Chat\Database;
use PHPUnit\Framework\TestCase;
use App\Controllers\Admin\UsersController;
use App\Services\User\UserOverviewService;
use Symfony\Component\HttpFoundation\Request;

/**
 * Admin user detail: linked-resource overview (counts and non-secret display fields only).
 * Runs against the real schema with migrations applied.
 */
class UserOverviewTest extends TestCase
{
    private \PDO $pdo;

    private string $suffix;

    /** @var array<string, mixed> */
    private array $user;

    /** @var list<string> */
    private array $ldapUuids = [];

    protected function setUp(): void
    {
        parent::setUp();
        App::getInstance(false, true, true);
        $this->pdo = Database::getPdoConnection();
        $this->suffix = bin2hex(random_bytes(4));
        $this->user = $this->createUser();
    }

    protected function tearDown(): void
    {
        $id = (int) $this->user['id'];
        $uuid = (string) $this->user['uuid'];
        $this->pdo->prepare('DELETE FROM featherpanel_user_ssh_keys WHERE user_id = :id')->execute(['id' => $id]);
        $this->pdo->prepare('DELETE FROM featherpanel_user_sso_identities WHERE user_id = :id')->execute(['id' => $id]);
        $this->pdo->prepare('DELETE FROM featherpanel_user_sessions WHERE user_id = :id')->execute(['id' => $id]);
        $this->pdo->prepare('DELETE FROM featherpanel_mail_queue WHERE user_uuid = :uuid')->execute(['uuid' => $uuid]);
        $this->pdo->prepare('DELETE FROM featherpanel_activity WHERE user_uuid = :uuid')->execute(['uuid' => $uuid]);
        $this->pdo->prepare('DELETE FROM featherpanel_users WHERE id = :id')->execute(['id' => $id]);
        foreach ($this->ldapUuids as $ldapUuid) {
            $this->pdo->prepare('DELETE FROM featherpanel_ldap_providers WHERE uuid = :uuid')->execute(['uuid' => $ldapUuid]);
        }
        parent::tearDown();
    }

    public function testFreshUserHasZeroCountsForEveryResource(): void
    {
        $overview = UserOverviewService::build($this->user);

        $this->assertNotEmpty($overview['counts']);
        foreach ($overview['counts'] as $key => $value) {
            $this->assertSame(0, $value, $key . ' should start at zero');
        }
        $this->assertSame([], $overview['identities']);
        $this->assertNull($overview['providers']['oidc']);
        $this->assertNull($overview['providers']['ldap']);
    }

    public function testCountsFollowLinkedRowsAndIgnoreDeletedOnes(): void
    {
        $id = (int) $this->user['id'];
        $uuid = (string) $this->user['uuid'];

        $key = $this->pdo->prepare('INSERT INTO featherpanel_user_ssh_keys (user_id, name, fingerprint, public_key, deleted_at) VALUES (:id, :name, :fp, :pk, :deleted)');
        $key->execute(['id' => $id, 'name' => 'live', 'fp' => 'SHA256:live' . $this->suffix, 'pk' => 'ssh-ed25519 AAAA live', 'deleted' => null]);
        $key->execute(['id' => $id, 'name' => 'gone', 'fp' => 'SHA256:gone' . $this->suffix, 'pk' => 'ssh-ed25519 AAAA gone', 'deleted' => '2026-01-01 00:00:00']);

        $mail = $this->pdo->prepare('INSERT INTO featherpanel_mail_queue (user_uuid, subject, body, status, deleted) VALUES (:uuid, :subject, :body, :status, :deleted)');
        $mail->execute(['uuid' => $uuid, 'subject' => 'one', 'body' => 'b', 'status' => 'sent', 'deleted' => 'false']);
        $mail->execute(['uuid' => $uuid, 'subject' => 'two', 'body' => 'b', 'status' => 'pending', 'deleted' => 'true']);

        $this->pdo->prepare('INSERT INTO featherpanel_activity (user_uuid, name, context, ip_address) VALUES (:uuid, :name, :context, :ip)')
            ->execute(['uuid' => $uuid, 'name' => 'login', 'context' => 'test', 'ip' => '127.0.0.1']);

        $session = $this->pdo->prepare('INSERT INTO featherpanel_user_sessions (user_id, token_hash, account_token_hash, ip_address, user_agent, revoked_at) VALUES (:id, :token, :account, :ip, :agent, :revoked)');
        $session->execute(['id' => $id, 'token' => hash('sha256', 'a' . $this->suffix), 'account' => hash('sha256', 'b' . $this->suffix), 'ip' => '127.0.0.1', 'agent' => 'phpunit', 'revoked' => null]);
        $session->execute(['id' => $id, 'token' => hash('sha256', 'c' . $this->suffix), 'account' => hash('sha256', 'd' . $this->suffix), 'ip' => '127.0.0.1', 'agent' => 'phpunit', 'revoked' => '2026-01-01 00:00:00']);

        $counts = UserOverviewService::build($this->user)['counts'];

        $this->assertSame(1, $counts['ssh_keys']);
        $this->assertSame(1, $counts['mails']);
        $this->assertSame(1, $counts['activities']);
        $this->assertSame(1, $counts['sessions']);
        $this->assertSame(0, $counts['servers_owned']);
    }

    public function testIdentitiesAndProviderNamesAreResolved(): void
    {
        $id = (int) $this->user['id'];
        $this->pdo->prepare('INSERT INTO featherpanel_user_sso_identities (user_id, provider, subject, email) VALUES (:id, :provider, :subject, :email)')
            ->execute(['id' => $id, 'provider' => 'github', 'subject' => 'subject-' . $this->suffix, 'email' => 'linked@example.com']);

        $ldapUuid = $this->uuid();
        $this->ldapUuids[] = $ldapUuid;
        $this->pdo->prepare('INSERT INTO featherpanel_ldap_providers (uuid, name, host, base_dn, bind_dn, bind_password) VALUES (:uuid, :name, :host, :base, :bind, :password)')
            ->execute(['uuid' => $ldapUuid, 'name' => 'Office directory', 'host' => 'ldap.example.com', 'base' => 'dc=example,dc=com', 'bind' => 'cn=reader', 'password' => 'secret-bind-password']);

        $user = $this->user;
        $user['ldap_provider_uuid'] = $ldapUuid;
        $overview = UserOverviewService::build($user);

        $this->assertCount(1, $overview['identities']);
        $this->assertSame('github', $overview['identities'][0]['provider']);
        $this->assertSame('linked@example.com', $overview['identities'][0]['email']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', (string) $overview['identities'][0]['created_at']);
        $this->assertArrayNotHasKey('subject', $overview['identities'][0]);
        $this->assertSame(['uuid' => $ldapUuid, 'name' => 'Office directory'], $overview['providers']['ldap']);
        $this->assertStringNotContainsString('secret-bind-password', json_encode($overview));
    }

    public function testShowReturnsOverviewWithoutSecretFields(): void
    {
        $request = Request::create('/api/admin/users/' . $this->user['uuid'], 'GET');
        $response = (new UsersController())->show($request, (string) $this->user['uuid']);
        $payload = json_decode((string) $response->getContent(), true);

        $this->assertTrue($payload['success']);
        $user = $payload['data']['user'];
        $this->assertArrayHasKey('overview', $user);
        $this->assertArrayHasKey('servers_owned', $user['overview']['counts']);
        $this->assertSame($this->user['uuid'], $user['uuid']);

        foreach (['password', 'remember_token', 'two_fa_key', 'mail_verify', 'email_login_code', 'email_login_expires', 'account_deletion_otp', 'account_deletion_otp_expires', 'discord_oauth2_access_token', 'two_fa_last_timestep'] as $secret) {
            $this->assertArrayNotHasKey($secret, $user, $secret . ' must not be returned');
        }
    }

    public function testShowByExternalIdReturnsOverview(): void
    {
        $external = 'ovw-' . $this->suffix;
        $this->pdo->prepare('UPDATE featherpanel_users SET external_id = :ext WHERE id = :id')->execute(['ext' => $external, 'id' => $this->user['id']]);

        $request = Request::create('/api/admin/users/external/' . $external, 'GET');
        $response = (new UsersController())->showByExternalId($request, $external);
        $payload = json_decode((string) $response->getContent(), true);

        $this->assertTrue($payload['success']);
        $this->assertArrayHasKey('overview', $payload['data']['user']);
        $this->assertArrayNotHasKey('password', $payload['data']['user']);
    }

    /**
     * @return array<string, mixed>
     */
    private function createUser(): array
    {
        $this->pdo->prepare('INSERT INTO featherpanel_users (username, first_name, last_name, email, password, remember_token, uuid, role_id) VALUES (:username, :first, :last, :email, :password, :token, :uuid, 1)')
            ->execute([
                'username' => 'ovw' . $this->suffix,
                'first' => 'Over',
                'last' => 'View',
                'email' => 'ovw' . $this->suffix . '@example.com',
                'password' => 'x',
                'token' => bin2hex(random_bytes(16)),
                'uuid' => $this->uuid(),
            ]);
        $user = User::getUserById((int) $this->pdo->lastInsertId());
        self::assertNotNull($user);

        return $user;
    }

    private function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
