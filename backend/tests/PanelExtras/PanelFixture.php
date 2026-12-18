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

use App\App;
use App\Chat\User;
use App\Chat\Database;
use App\Helpers\UUIDUtils;
use App\Helpers\PermissionHelper;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Real rows for the panel extras tests: users, a node, servers and roles, removed again in tearDown.
 */
trait PanelFixture
{
    /** @var array<string, array<string, mixed>> */
    protected array $users = [];
    /** @var array<string, int> */
    protected array $ids = [];
    /** @var list<int> */
    protected array $serverIds = [];
    /** @var list<int> */
    protected array $allocationIds = [];
    /** @var list<int> */
    protected array $roleIds = [];
    protected string $suffix = '';

    protected function bootPanel(array $migrations): void
    {
        $app = new App(false, false, true);
        $app->getDatabase();
        $pdo = Database::getPdoConnection();
        foreach ($migrations as $migration) {
            $pdo->exec((string) file_get_contents(__DIR__ . '/../../storage/migrations/' . $migration));
        }
        $this->suffix = bin2hex(random_bytes(4));
    }

    /**
     * @return array<string, mixed>
     */
    protected function makeUser(string $key, int $roleId = 1, string $password = 'Passw0rd!x', ?string $hash = null): array
    {
        $username = 'px' . $key . $this->suffix;
        User::createUser([
            'uuid' => UUIDUtils::generateV4(),
            'username' => $username,
            'first_name' => 'Panel',
            'last_name' => ucfirst($key),
            'email' => $username . '@example.com',
            'password' => $hash ?? password_hash($password, PASSWORD_BCRYPT),
            'role_id' => $roleId,
            'avatar' => 'https://cdn.mythical.systems/featherpanel/logo.png',
            'remember_token' => bin2hex(random_bytes(16)),
        ]);
        $user = User::getUserByUsername($username);
        $this->assertNotNull($user);
        $this->users[$key] = $user;

        return $user;
    }

    protected function reloadUser(string $key): array
    {
        $user = User::getUserById((int) $this->users[$key]['id']);
        $this->assertNotNull($user);
        PermissionHelper::forgetUser((string) $user['uuid']);
        $this->users[$key] = $user;

        return $user;
    }

    /**
     * @param list<string> $permissions
     */
    protected function makeRole(string $name, array $permissions): int
    {
        $pdo = Database::getPdoConnection();
        $pdo->prepare('INSERT INTO featherpanel_roles (name, display_name, color) VALUES (:n, :d, :c)')
            ->execute(['n' => 'px-' . $name . '-' . $this->suffix, 'd' => 'PX ' . $name, 'c' => '#123456']);
        $roleId = (int) $pdo->lastInsertId();
        foreach ($permissions as $permission) {
            $pdo->prepare('INSERT INTO featherpanel_permissions (role_id, permission) VALUES (:r, :p)')->execute(['r' => $roleId, 'p' => $permission]);
        }
        $this->roleIds[] = $roleId;

        return $roleId;
    }

    protected function makeNode(string $key = 'node', string $fqdn = '127.0.0.1', int $port = 8080): int
    {
        $pdo = Database::getPdoConnection();
        if (!isset($this->ids['location'])) {
            $pdo->prepare('INSERT INTO featherpanel_locations (name) VALUES (:n)')->execute(['n' => 'px-loc-' . $this->suffix]);
            $this->ids['location'] = (int) $pdo->lastInsertId();
            $pdo->prepare('INSERT INTO featherpanel_realms (name) VALUES (:n)')->execute(['n' => 'px-realm-' . $this->suffix]);
            $this->ids['realm'] = (int) $pdo->lastInsertId();
            $pdo->prepare('INSERT INTO featherpanel_spells (uuid, realm_id, author, name) VALUES (:u, :r, :a, :n)')
                ->execute(['u' => UUIDUtils::generateV4(), 'r' => $this->ids['realm'], 'a' => 'test@example.com', 'n' => 'px-spell']);
            $this->ids['spell'] = (int) $pdo->lastInsertId();
        }
        $pdo->prepare('INSERT INTO featherpanel_nodes (uuid, name, location_id, fqdn, scheme, daemonListen, daemon_token_id, daemon_token) VALUES (:u, :n, :l, :f, :s, :p, :ti, :t)')
            ->execute(['u' => UUIDUtils::generateV4(), 'n' => 'px-' . $key . '-' . $this->suffix, 'l' => $this->ids['location'], 'f' => $fqdn, 's' => 'http', 'p' => $port, 'ti' => bin2hex(random_bytes(8)), 't' => bin2hex(random_bytes(16))]);
        $this->ids[$key] = (int) $pdo->lastInsertId();

        return $this->ids[$key];
    }

    /**
     * @return array<string, mixed>
     */
    protected function makeServer(string $key, string $ownerKey, ?int $nodeId = null): array
    {
        $pdo = Database::getPdoConnection();
        $nodeId ??= $this->ids['node'] ?? $this->makeNode();
        $pdo->prepare('INSERT INTO featherpanel_allocations (node_id, ip, port) VALUES (:n, :ip, :p)')
            ->execute(['n' => $nodeId, 'ip' => '127.0.0.1', 'p' => random_int(20000, 60000)]);
        $alloc = (int) $pdo->lastInsertId();
        $this->allocationIds[] = $alloc;
        $pdo->prepare('INSERT INTO featherpanel_servers (uuid, uuidShort, node_id, name, owner_id, memory, swap, disk, io, cpu, allocation_id, realms_id, spell_id, startup, image)
            VALUES (:u, :s, :n, :name, :o, 1024, 0, 1024, 500, 100, :a, :r, :sp, :st, :i)')
            ->execute([
                'u' => UUIDUtils::generateV4(),
                's' => bin2hex(random_bytes(4)),
                'n' => $nodeId,
                'name' => 'px-' . $key,
                'o' => (int) $this->users[$ownerKey]['id'],
                'a' => $alloc,
                'r' => $this->ids['realm'],
                'sp' => $this->ids['spell'],
                'st' => 'run',
                'i' => 'img',
            ]);
        $id = (int) $pdo->lastInsertId();
        $this->serverIds[] = $id;
        $stmt = $pdo->prepare('SELECT * FROM featherpanel_servers WHERE id = :id');
        $stmt->execute(['id' => $id]);

        return $stmt->fetch(\PDO::FETCH_ASSOC);
    }

    protected function cleanupPanel(): void
    {
        $pdo = Database::getPdoConnection();
        foreach ($this->serverIds as $id) {
            $pdo->prepare('DELETE FROM featherpanel_servers WHERE id = :id')->execute(['id' => $id]);
        }
        foreach ($this->allocationIds as $id) {
            $pdo->prepare('DELETE FROM featherpanel_allocations WHERE id = :id')->execute(['id' => $id]);
        }
        foreach ($this->ids as $key => $id) {
            if (str_starts_with($key, 'node')) {
                $pdo->prepare('DELETE FROM featherpanel_nodes WHERE id = :id')->execute(['id' => $id]);
            }
        }
        foreach (['spell' => 'featherpanel_spells', 'realm' => 'featherpanel_realms', 'location' => 'featherpanel_locations'] as $key => $table) {
            if (isset($this->ids[$key])) {
                $pdo->prepare('DELETE FROM ' . $table . ' WHERE id = :id')->execute(['id' => $this->ids[$key]]);
            }
        }
        foreach ($this->users as $user) {
            $pdo->prepare('DELETE FROM featherpanel_users WHERE id = :id')->execute(['id' => (int) $user['id']]);
        }
        foreach ($this->roleIds as $id) {
            $pdo->prepare('DELETE FROM featherpanel_permissions WHERE role_id = :id')->execute(['id' => $id]);
            $pdo->prepare('DELETE FROM featherpanel_roles WHERE id = :id')->execute(['id' => $id]);
        }
    }

    protected function req(string $who, array $body = [], array $query = []): Request
    {
        $request = new Request($query, [], [], [], [], [], $body !== [] ? (string) json_encode($body) : '');
        $request->attributes->set('user', $this->users[$who]);

        return $request;
    }

    /**
     * @return array{int, array<string, mixed>}
     */
    protected function call(Response $response): array
    {
        return [$response->getStatusCode(), json_decode((string) $response->getContent(), true) ?: []];
    }
}
