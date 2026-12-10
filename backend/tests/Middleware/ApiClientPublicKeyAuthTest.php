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

namespace App\Tests\Middleware;

use App\App;
use App\Chat\User;
use App\Chat\Database;
use App\Chat\ApiClient;
use App\Helpers\UUIDUtils;
use App\Config\ConfigInterface;
use PHPUnit\Framework\TestCase;
use App\Middleware\AuthMiddleware;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Public-key Bearer sign-in: kept for keys that existed before v1.5.8, off for new keys,
 * and off for every key once the admin sets api_clients_allow_public_key_auth=false.
 */
class ApiClientPublicKeyAuthTest extends TestCase
{
    private const MIGRATION = 'storage/migrations/2026-12-09.12.00-api-client-public-key-auth.sql';
    private const COPY_TABLE = 'featherpanel_apikeys_client_migration_test';
    private const COPY_MIGRATIONS = 'featherpanel_migrations_migration_test';

    private ?array $user = null;
    private ?string $previousMode = null;
    private bool $hadSetting = false;

    protected function tearDown(): void
    {
        if ($this->user === null && !$this->hadSetting && $this->previousMode === null) {
            return;
        }
        $pdo = Database::getPdoConnection();
        $pdo->exec('DROP TABLE IF EXISTS ' . self::COPY_TABLE);
        $pdo->exec('DROP TABLE IF EXISTS ' . self::COPY_MIGRATIONS);
        if ($this->user !== null) {
            $pdo->prepare('DELETE FROM featherpanel_apikeys_client WHERE user_uuid = :u')->execute(['u' => $this->user['uuid']]);
            $pdo->prepare('DELETE FROM featherpanel_users WHERE id = :id')->execute(['id' => (int) $this->user['id']]);
        }
        $config = App::getInstance(true)->getConfig();
        if ($this->hadSetting && $this->previousMode !== null) {
            $config->setSetting(ConfigInterface::API_CLIENTS_ALLOW_PUBLIC_KEY_AUTH, $this->previousMode);
        } else {
            $config->setSetting(ConfigInterface::API_CLIENTS_ALLOW_PUBLIC_KEY_AUTH, null);
        }
    }

    public function testModeNormalisation(): void
    {
        $this->assertSame('legacy', AuthMiddleware::normalizePublicKeyAuthMode(null));
        $this->assertSame('legacy', AuthMiddleware::normalizePublicKeyAuthMode(''));
        $this->assertSame('legacy', AuthMiddleware::normalizePublicKeyAuthMode('legacy'));
        // The old opt-in value no longer opens public-key sign-in for every key.
        $this->assertSame('legacy', AuthMiddleware::normalizePublicKeyAuthMode('true'));
        $this->assertSame('false', AuthMiddleware::normalizePublicKeyAuthMode('false'));
        $this->assertSame('false', AuthMiddleware::normalizePublicKeyAuthMode(' FALSE '));
    }

    public function testOnlyFlaggedKeysMaySignInWithThePublicKey(): void
    {
        $legacy = ['public_key_auth' => 1];
        $new = ['public_key_auth' => 0];

        $this->assertTrue(AuthMiddleware::publicKeyBearerAllowed($legacy, 'legacy'));
        $this->assertTrue(AuthMiddleware::publicKeyBearerAllowed(['public_key_auth' => '1'], 'legacy'));
        $this->assertFalse(AuthMiddleware::publicKeyBearerAllowed($legacy, 'false'));
        $this->assertFalse(AuthMiddleware::publicKeyBearerAllowed($new, 'legacy'));
        $this->assertFalse(AuthMiddleware::publicKeyBearerAllowed($new, 'false'));
        $this->assertFalse(AuthMiddleware::publicKeyBearerAllowed([], 'legacy'));
    }

    public function testBearerSignInAgainstRealKeys(): void
    {
        $this->bootDatabase();
        $legacy = $this->createClient('legacy-key');
        $new = $this->createClient('new-key', ['public_key_auth' => 1]);

        // New keys never get public-key sign-in, even when asked for it.
        $this->assertSame(0, (int) ApiClient::getApiClientById($new['id'])['public_key_auth']);

        // Simulate a key that existed when the migration ran.
        Database::getPdoConnection()->prepare('UPDATE featherpanel_apikeys_client SET public_key_auth = 1 WHERE id = :id')->execute(['id' => $legacy['id']]);

        $this->setMode('legacy');
        $ok = $this->call($legacy['public_key']);
        $this->assertSame(200, $ok->getStatusCode());
        $this->assertSame('true', $ok->headers->get('Deprecation'));
        $this->assertNotNull(ApiClient::getApiClientById($legacy['id'])['public_key_auth_last_used_at']);

        $this->assertSame(401, $this->call($new['public_key'])->getStatusCode());
        $this->assertSame(200, $this->call($new['private_key'])->getStatusCode());
        $this->assertNull($this->call($new['private_key'])->headers->get('Deprecation'));
        $this->assertSame(200, $this->call($legacy['private_key'])->getStatusCode());

        // The old "true" value behaves like legacy.
        $this->setMode('true');
        $this->assertSame(200, $this->call($legacy['public_key'])->getStatusCode());
        $this->assertSame(401, $this->call($new['public_key'])->getStatusCode());

        // Turned off panel-wide: only private keys work.
        $this->setMode('false');
        $off = $this->call($legacy['public_key']);
        $this->assertSame(401, $off->getStatusCode());
        $this->assertStringContainsString('PUBLIC_API_KEY_NOT_ALLOWED', (string) $off->getContent());
        $this->assertSame(200, $this->call($legacy['private_key'])->getStatusCode());

        // Turning it off per key ends it for that key.
        $this->setMode('legacy');
        $this->assertTrue(ApiClient::updateApiClient($legacy['id'], ['public_key_auth' => 0]));
        $this->assertSame(401, $this->call($legacy['public_key'])->getStatusCode());
    }

    public function testScopeWildcardStaysInsideItsBucket(): void
    {
        $this->bootDatabase();
        $check = new \ReflectionMethod(AuthMiddleware::class, 'apiClientScopeDenied');
        $middleware = new AuthMiddleware();
        $serverOnly = ['admin' => [], 'user' => [], 'server' => ['*']];

        $admin = $check->invoke($middleware, Request::create('/api/admin/users', 'GET'), $serverOnly);
        $this->assertNotNull($admin);
        $this->assertSame(403, $admin->getStatusCode());
        $this->assertNull($check->invoke($middleware, Request::create('/api/user/servers/abc/files', 'GET'), $serverOnly));

        $adminAll = ['admin' => ['*'], 'user' => [], 'server' => []];
        $this->assertNull($check->invoke($middleware, Request::create('/api/admin/users', 'GET'), $adminAll));
    }

    public function testScopedAdminKeyOnlyReachesRoutesItsScopesCover(): void
    {
        $this->bootDatabase();
        $check = new \ReflectionMethod(AuthMiddleware::class, 'apiClientScopeDenied');
        $middleware = new AuthMiddleware();
        $serversRead = ['admin' => ['servers.read'], 'user' => [], 'server' => []];

        $route = static function (string $path, string $permission): Request {
            $request = Request::create($path, 'GET');
            $request->attributes->set('permission', $permission);

            return $request;
        };

        $this->assertNull($check->invoke($middleware, $route('/api/admin/servers', \App\Permissions::ADMIN_SERVERS_VIEW), $serversRead));

        $plugins = $check->invoke($middleware, $route('/api/admin/plugins', \App\Permissions::ADMIN_PLUGINS_INSTALL), $serversRead);
        $this->assertNotNull($plugins);
        $this->assertSame(403, $plugins->getStatusCode());

        // A user bucket with a narrow scope does not open the native /api/user routes.
        $userNarrow = ['admin' => [], 'user' => ['servers.read'], 'server' => []];
        $session = $check->invoke($middleware, Request::create('/api/user/session', 'PATCH'), $userNarrow);
        $this->assertNotNull($session);
        $this->assertSame(403, $session->getStatusCode());
    }

    public function testMigrationFlagsExistingKeysOnceAndIsIdempotent(): void
    {
        $this->bootDatabase();
        $pdo = Database::getPdoConnection();
        $pdo->exec('DROP TABLE IF EXISTS ' . self::COPY_TABLE);
        $pdo->exec('CREATE TABLE ' . self::COPY_TABLE . ' LIKE featherpanel_apikeys_client');
        $pdo->exec('ALTER TABLE ' . self::COPY_TABLE . ' DROP COLUMN public_key_auth_last_used_at, DROP COLUMN public_key_auth');
        $pdo->exec('DROP TABLE IF EXISTS ' . self::COPY_MIGRATIONS);
        $pdo->exec('CREATE TABLE ' . self::COPY_MIGRATIONS . ' LIKE featherpanel_migrations');

        $insert = fn (string $name) => $pdo->exec(
            'INSERT INTO ' . self::COPY_TABLE . " (user_uuid, name, public_key, private_key, private_key_hash) VALUES ('" . UUIDUtils::generateV4() . "', '" . $name . "', '" . bin2hex(random_bytes(16)) . "', 'x', '" . hash('sha256', $name . random_int(0, PHP_INT_MAX)) . "')"
        );
        $insert('before');

        $this->runMigration();
        $this->assertSame(['before' => 1], $this->copyFlags());

        // Rows added later keep the default, and a second run changes nothing.
        $insert('after');
        $this->runMigration();
        $this->runMigration();
        $this->assertSame(['after' => 0, 'before' => 1], $this->copyFlags());
    }

    public function testMigrationFinishesTheBackfillAfterAPartialRun(): void
    {
        $this->bootDatabase();
        $pdo = Database::getPdoConnection();
        $pdo->exec('DROP TABLE IF EXISTS ' . self::COPY_TABLE);
        $pdo->exec('CREATE TABLE ' . self::COPY_TABLE . ' LIKE featherpanel_apikeys_client');
        $pdo->exec('ALTER TABLE ' . self::COPY_TABLE . ' DROP COLUMN public_key_auth_last_used_at, DROP COLUMN public_key_auth');
        $pdo->exec('DROP TABLE IF EXISTS ' . self::COPY_MIGRATIONS);
        $pdo->exec('CREATE TABLE ' . self::COPY_MIGRATIONS . ' LIKE featherpanel_migrations');

        $insert = fn (string $name) => $pdo->exec(
            'INSERT INTO ' . self::COPY_TABLE . " (user_uuid, name, public_key, private_key, private_key_hash) VALUES ('" . UUIDUtils::generateV4() . "', '" . $name . "', '" . bin2hex(random_bytes(16)) . "', 'x', '" . hash('sha256', $name . random_int(0, PHP_INT_MAX)) . "')"
        );
        $insert('before');

        // Stop right after the columns are added, before the backfill.
        $sql = file_get_contents(dirname(__DIR__, 2) . '/' . self::MIGRATION);
        $cut = strpos($sql, 'SET @fp_phase');
        $this->assertNotFalse($cut);
        $this->runSql(substr($sql, 0, $cut));
        $insert('between');
        $this->assertSame(['before' => 0, 'between' => 0], $this->copyFlags());

        $this->runMigration();
        $this->assertSame(['before' => 1, 'between' => 0], $this->copyFlags());

        // An owner turns it off, and later runs keep it off.
        $pdo->exec('UPDATE ' . self::COPY_TABLE . " SET public_key_auth = 0 WHERE name = 'before'");
        $this->runMigration();
        $this->assertSame(['before' => 0, 'between' => 0], $this->copyFlags());

        // Columns from the earlier version of the file, without a phase marker.
        $pdo->exec('DELETE FROM ' . self::COPY_MIGRATIONS . " WHERE script LIKE 'phase:api-client-public-key-auth:%'");
        $this->runMigration();
        $this->assertSame(['before' => 1, 'between' => 1], $this->copyFlags());
    }

    private function bootDatabase(): void
    {
        $app = new App(false, false, true);
        $app->getDatabase();
        $current = $app->getConfig()->getSetting(ConfigInterface::API_CLIENTS_ALLOW_PUBLIC_KEY_AUTH, '__unset__');
        $this->hadSetting = $current !== '__unset__';
        $this->previousMode = $this->hadSetting ? $current : null;

        $username = 'pkauth' . bin2hex(random_bytes(4));
        User::createUser([
            'uuid' => UUIDUtils::generateV4(),
            'username' => $username,
            'first_name' => 'Key',
            'last_name' => 'Auth',
            'email' => $username . '@example.com',
            'password' => password_hash('Passw0rd!x', PASSWORD_BCRYPT),
            'role_id' => 1,
            'avatar' => 'https://cdn.mythical.systems/featherpanel/logo.png',
            'remember_token' => bin2hex(random_bytes(16)),
        ]);
        $this->user = User::getUserByUsername($username);
        $this->assertNotNull($this->user);
    }

    /**
     * @return array{id: int, public_key: string, private_key: string}
     */
    private function createClient(string $name, array $extra = []): array
    {
        $public = 'fp_' . bin2hex(random_bytes(16));
        $private = 'fp_' . bin2hex(random_bytes(24));
        $id = ApiClient::createApiClient(array_merge([
            'user_uuid' => $this->user['uuid'],
            'name' => $name,
            'public_key' => $public,
            'private_key' => $private,
        ], $extra));
        $this->assertNotFalse($id);

        return ['id' => (int) $id, 'public_key' => $public, 'private_key' => $private];
    }

    private function setMode(string $mode): void
    {
        App::getInstance(true)->getConfig()->setSetting(ConfigInterface::API_CLIENTS_ALLOW_PUBLIC_KEY_AUTH, $mode);
    }

    private function call(string $token): Response
    {
        unset($_COOKIE['remember_token']);
        $request = Request::create('/api/user/session', 'GET');
        $request->headers->set('Authorization', 'Bearer ' . $token);

        return (new AuthMiddleware())->handle($request, fn () => new Response('ok', 200));
    }

    private function runMigration(): void
    {
        $sql = file_get_contents(dirname(__DIR__, 2) . '/' . self::MIGRATION);
        $this->assertIsString($sql);
        $this->runSql($sql);
    }

    private function runSql(string $sql): void
    {
        $sql = str_replace('featherpanel_apikeys_client', self::COPY_TABLE, $sql);
        $sql = str_replace('featherpanel_migrations', self::COPY_MIGRATIONS, $sql);
        $stmt = Database::getPdoConnection()->query($sql);
        while ($stmt !== false && $stmt->nextRowset()) {
        }
    }

    /**
     * @return array<string, int>
     */
    private function copyFlags(): array
    {
        $rows = Database::getPdoConnection()->query('SELECT name, public_key_auth FROM ' . self::COPY_TABLE . ' ORDER BY name')->fetchAll(\PDO::FETCH_KEY_PAIR);

        return array_map('intval', $rows);
    }
}
