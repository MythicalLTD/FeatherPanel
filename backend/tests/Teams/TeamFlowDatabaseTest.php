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

namespace Tests\Teams;

use App\App;
use App\Chat\Team;
use App\Chat\User;
use App\Chat\Database;
use App\Chat\TeamRole;
use App\Chat\TeamMember;
use App\TeamPermissions;
use App\Helpers\UUIDUtils;
use App\Helpers\TeamAccess;
use App\SubuserPermissions;
use App\Helpers\ServerGateway;
use PHPUnit\Framework\TestCase;
use App\Helpers\SubuserPermissionChecker;
use Symfony\Component\HttpFoundation\Request;
use App\Controllers\User\Teams\TeamController;
use Symfony\Component\HttpFoundation\Response;
use App\Services\Servers\UserServerAccessRevoker;

/**
 * Teams against real rows: invitations, hierarchy, server access through a team and cleanup.
 */
final class TeamFlowDatabaseTest extends TestCase
{
    /** @var array<string, array<string, mixed>> */
    private array $users = [];
    /** @var array<string, int> */
    private array $ids = [];
    /** @var list<array{string, list<string>}> */
    private array $revoked = [];

    protected function setUp(): void
    {
        $app = new App(false, false, true);
        $app->getDatabase();
        $pdo = Database::getPdoConnection();
        $migration = (string) file_get_contents(__DIR__ . '/../../storage/migrations/2026-12-11.22.00-teams.sql');
        $pdo->exec($migration);

        $suffix = bin2hex(random_bytes(4));
        foreach (['owner', 'manager', 'operator', 'outsider'] as $name) {
            $username = 'team' . $name . $suffix;
            User::createUser([
                'uuid' => UUIDUtils::generateV4(),
                'username' => $username,
                'first_name' => 'Team',
                'last_name' => ucfirst($name),
                'email' => $username . '@example.com',
                'password' => password_hash('Passw0rd!x', PASSWORD_BCRYPT),
                'role_id' => 1,
                'avatar' => 'https://cdn.mythical.systems/featherpanel/logo.png',
                'remember_token' => bin2hex(random_bytes(16)),
            ]);
            $user = User::getUserByUsername($username);
            $this->assertNotNull($user);
            $this->users[$name] = $user;
        }

        $pdo->prepare('INSERT INTO featherpanel_locations (name) VALUES (:n)')->execute(['n' => 'team-loc-' . $suffix]);
        $this->ids['location'] = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO featherpanel_nodes (uuid, name, location_id, fqdn, daemon_token_id, daemon_token) VALUES (:u, :n, :l, :f, :ti, :t)')
            ->execute(['u' => UUIDUtils::generateV4(), 'n' => 'team-node-' . $suffix, 'l' => $this->ids['location'], 'f' => '127.0.0.1', 'ti' => 'x', 't' => 'y']);
        $this->ids['node'] = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO featherpanel_realms (name) VALUES (:n)')->execute(['n' => 'team-realm-' . $suffix]);
        $this->ids['realm'] = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO featherpanel_spells (uuid, realm_id, author, name) VALUES (:u, :r, :a, :n)')
            ->execute(['u' => UUIDUtils::generateV4(), 'r' => $this->ids['realm'], 'a' => 'test@example.com', 'n' => 'team-spell']);
        $this->ids['spell'] = (int) $pdo->lastInsertId();
        foreach (['shared' => 'owner', 'private' => 'owner', 'system' => null] as $key => $ownerKey) {
            $pdo->prepare('INSERT INTO featherpanel_allocations (node_id, ip, port) VALUES (:n, :ip, :p)')
                ->execute(['n' => $this->ids['node'], 'ip' => '127.0.0.1', 'p' => random_int(20000, 60000)]);
            $alloc = (int) $pdo->lastInsertId();
            $this->ids['alloc_' . $key] = $alloc;
            $pdo->prepare('INSERT INTO featherpanel_servers (uuid, uuidShort, node_id, name, owner_id, is_system, memory, swap, disk, io, cpu, allocation_id, realms_id, spell_id, startup, image)
                VALUES (:u, :s, :n, :name, :o, :sys, 1024, 0, 1024, 500, 100, :a, :r, :sp, :st, :i)')
                ->execute([
                    'u' => UUIDUtils::generateV4(),
                    's' => substr(bin2hex(random_bytes(4)), 0, 8),
                    'n' => $this->ids['node'],
                    'name' => 'team-' . $key,
                    'o' => $ownerKey !== null ? (int) $this->users[$ownerKey]['id'] : null,
                    'sys' => $ownerKey === null ? 1 : 0,
                    'a' => $alloc,
                    'r' => $this->ids['realm'],
                    'sp' => $this->ids['spell'],
                    'st' => 'run',
                    'i' => 'img',
                ]);
            $this->ids['server_' . $key] = (int) $pdo->lastInsertId();
        }

        $this->revoked = [];
        UserServerAccessRevoker::$sender = function (array $node, string $userUuid, array $serverUuids): void {
            $this->revoked[] = [$userUuid, $serverUuids];
        };
    }

    protected function tearDown(): void
    {
        UserServerAccessRevoker::$sender = null;
        $pdo = Database::getPdoConnection();
        foreach ($this->users as $user) {
            $pdo->prepare('DELETE FROM featherpanel_teams WHERE owner_id = :id')->execute(['id' => (int) $user['id']]);
        }
        foreach (['shared', 'private', 'system'] as $key) {
            if (isset($this->ids['server_' . $key])) {
                $pdo->prepare('DELETE FROM featherpanel_servers WHERE id = :id')->execute(['id' => $this->ids['server_' . $key]]);
            }
            if (isset($this->ids['alloc_' . $key])) {
                $pdo->prepare('DELETE FROM featherpanel_allocations WHERE id = :id')->execute(['id' => $this->ids['alloc_' . $key]]);
            }
        }
        foreach (['spell' => 'featherpanel_spells', 'realm' => 'featherpanel_realms', 'node' => 'featherpanel_nodes', 'location' => 'featherpanel_locations'] as $key => $table) {
            if (isset($this->ids[$key])) {
                $pdo->prepare('DELETE FROM ' . $table . ' WHERE id = :id')->execute(['id' => $this->ids[$key]]);
            }
        }
        foreach ($this->users as $user) {
            $pdo->prepare('DELETE FROM featherpanel_users WHERE id = :id')->execute(['id' => (int) $user['id']]);
        }
    }

    public function testMigrationCanRunAgain(): void
    {
        Database::getPdoConnection()->exec((string) file_get_contents(__DIR__ . '/../../storage/migrations/2026-12-11.22.00-teams.sql'));
        foreach (['featherpanel_teams', 'featherpanel_team_roles', 'featherpanel_team_members', 'featherpanel_team_servers', 'featherpanel_team_activities'] as $table) {
            $this->assertTrue(Database::tableExists($table), $table);
        }
    }

    public function testTeamFlowWithHierarchyAndServerAccess(): void
    {
        $c = new TeamController();
        [$s, $b] = $this->call($c->store($this->req('owner', ['name' => 'Ops Team', 'description' => 'Shared servers'])));
        $this->assertSame(201, $s);
        $uuid = $b['data']['team']['uuid'];
        $team = Team::getByUuid($uuid);
        $this->assertNotNull($team);
        $roles = [];
        foreach (TeamRole::listByTeam((int) $team['id']) as $role) {
            $roles[$role['name']] = (int) $role['id'];
        }
        $this->assertSame(['Manager', 'Operator', 'Viewer'], array_keys($roles));

        // Invite by username and by email; nobody gets access before accepting.
        $this->assertSame(201, $this->call($c->inviteMember($this->req('owner', ['identifier' => $this->users['manager']['username'], 'role_id' => $roles['Manager']]), $uuid))[0]);
        $this->assertSame(201, $this->call($c->inviteMember($this->req('owner', ['identifier' => $this->users['operator']['email'], 'role_id' => $roles['Viewer']]), $uuid))[0]);
        $this->assertSame(201, $this->call($c->attachServer($this->req('owner', ['server' => $this->short('shared')]), $uuid))[0]);
        $this->assertFalse($this->canAccess('operator', 'shared'), 'pending invite gives no access');
        $this->assertSame(404, $this->call($c->show($this->req('operator'), $uuid))[0]);

        $this->assertSame(200, $this->call($c->respondInvite($this->req('manager'), $uuid, true))[0]);
        $this->assertSame(200, $this->call($c->respondInvite($this->req('operator'), $uuid, true))[0]);

        // Server access follows the team role.
        $this->assertTrue($this->canAccess('operator', 'shared'));
        $this->assertTrue($this->can('operator', 'shared', SubuserPermissions::FILE_READ));
        $this->assertFalse($this->can('operator', 'shared', SubuserPermissions::CONTROL_START));
        $this->assertTrue($this->can('manager', 'shared', SubuserPermissions::DATABASE_VIEW_PASSWORD));
        $this->assertFalse(SubuserPermissionChecker::hasFullAccess((int) $this->users['manager']['id'], $this->ids['server_shared']));
        $this->assertFalse($this->canAccess('operator', 'private'), 'servers not shared stay private');
        $this->assertFalse($this->canAccess('outsider', 'shared'));
        $this->assertArrayHasKey($this->ids['server_shared'], TeamAccess::serverGrantsForUser((int) $this->users['operator']['id']));

        // Hierarchy: the manager cannot reach or exceed his own rank, nor grant what he lacks.
        $members = $this->members($uuid);
        [$s, $b] = $this->call($c->updateMember($this->req('manager', ['role_id' => $roles['Manager']]), $uuid, $members['operator']));
        $this->assertSame([403, 'TEAM_HIERARCHY_DENIED'], [$s, $b['error_code']]);
        [$s, $b] = $this->call($c->updateMember($this->req('manager', ['custom_permissions' => [TeamPermissions::SETTINGS_UPDATE]]), $uuid, $members['operator']));
        $this->assertSame([403, 'TEAM_PERMISSION_NOT_GRANTABLE'], [$s, $b['error_code']]);
        [$s, $b] = $this->call($c->createRole($this->req('manager', ['name' => 'Peer', 'priority' => 30, 'permissions' => []]), $uuid));
        $this->assertSame([403, 'TEAM_HIERARCHY_DENIED'], [$s, $b['error_code']]);
        [$s, $b] = $this->call($c->removeMember($this->req('operator'), $uuid, $members['manager']));
        $this->assertSame(403, $s);
        [$s, $b] = $this->call($c->attachServer($this->req('manager', ['server' => $this->short('private')]), $uuid));
        $this->assertSame([403, 'TEAM_SERVER_NOT_OWNED'], [$s, $b['error_code']]);
        [$s, $b] = $this->call($c->attachServer($this->req('owner', ['server' => $this->short('system')]), $uuid));
        $this->assertSame([404, 'TEAM_SERVER_NOT_FOUND'], [$s, $b['error_code']]);

        // Allowed: promote the operator to Operator; the change takes effect at once.
        $this->assertSame(200, $this->call($c->updateMember($this->req('manager', ['role_id' => $roles['Operator']]), $uuid, $members['operator']))[0]);
        $this->assertTrue($this->can('operator', 'shared', SubuserPermissions::CONTROL_START));
        $this->assertNotSame([], $this->revoked, 'role changes end open daemon sessions');

        // Removing the member drops access and ends sessions on team servers.
        $this->revoked = [];
        $this->assertSame(200, $this->call($c->removeMember($this->req('manager'), $uuid, $members['operator']))[0]);
        $this->assertFalse($this->canAccess('operator', 'shared'));
        $this->assertSame((string) $this->users['operator']['uuid'], $this->revoked[0][0] ?? null);

        // Activity log recorded the lifecycle.
        [$s, $b] = $this->call($c->activity($this->req('manager'), $uuid));
        $this->assertSame(200, $s);
        $events = array_column($b['data']['activities'], 'event');
        foreach (['team.created', 'member.invited', 'member.joined', 'server.attached', 'member.updated', 'member.removed'] as $event) {
            $this->assertContains($event, $events);
        }

        // Owner-only actions and cascade on delete.
        $this->assertSame(403, $this->call($c->destroy($this->req('manager'), $uuid))[0]);
        $this->assertSame(200, $this->call($c->destroy($this->req('owner'), $uuid))[0]);
        $this->assertNull(Team::getByUuid($uuid));
        $this->assertFalse($this->canAccess('manager', 'shared'));
        $this->assertNull(TeamMember::getByTeamAndUser((int) $team['id'], (int) $this->users['manager']['id']));
        $this->assertTrue($this->canAccess('owner', 'shared'), 'personal ownership is untouched');
    }

    private function req(string $who, array $body = []): Request
    {
        $request = new Request([], [], [], [], [], [], $body !== [] ? (string) json_encode($body) : '');
        $request->attributes->set('user', $this->users[$who]);

        return $request;
    }

    /**
     * @return array{int, array<string, mixed>}
     */
    private function call(Response $response): array
    {
        return [$response->getStatusCode(), json_decode((string) $response->getContent(), true) ?: []];
    }

    private function short(string $key): string
    {
        $stmt = Database::getPdoConnection()->prepare('SELECT uuidShort FROM featherpanel_servers WHERE id = :id');
        $stmt->execute(['id' => $this->ids['server_' . $key]]);

        return (string) $stmt->fetchColumn();
    }

    private function canAccess(string $who, string $server): bool
    {
        $stmt = Database::getPdoConnection()->prepare('SELECT * FROM featherpanel_servers WHERE id = :id');
        $stmt->execute(['id' => $this->ids['server_' . $server]]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return ServerGateway::canUserAccessServer((string) $this->users[$who]['uuid'], (string) $row['uuid'], $this->users[$who], $row);
    }

    private function can(string $who, string $server, string $permission): bool
    {
        return SubuserPermissionChecker::hasPermission((int) $this->users[$who]['id'], $this->ids['server_' . $server], $permission);
    }

    /**
     * @return array<string, int>
     */
    private function members(string $uuid): array
    {
        $team = Team::getByUuid($uuid);
        $out = [];
        foreach (TeamMember::listByTeam((int) $team['id']) as $row) {
            foreach ($this->users as $name => $user) {
                if ((int) $user['id'] === (int) $row['user_id']) {
                    $out[$name] = (int) $row['id'];
                }
            }
        }

        return $out;
    }
}
