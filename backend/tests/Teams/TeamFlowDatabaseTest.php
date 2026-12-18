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
use App\Chat\WebSpace;
use App\Chat\TeamMember;
use App\TeamPermissions;
use App\Chat\TeamResource;
use App\Helpers\UUIDUtils;
use App\Helpers\VmGateway;
use App\Helpers\TeamAccess;
use App\SubuserPermissions;
use App\Helpers\ServerGateway;
use PHPUnit\Framework\TestCase;
use App\Helpers\WebSpaceGateway;
use App\Helpers\FeatherQuilldClient;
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
        FeatherQuilldClient::$sender = null;
        $pdo = Database::getPdoConnection();
        if (isset($this->ids['vds'])) {
            $pdo->prepare('DELETE FROM featherpanel_vm_instances WHERE id = :id')->execute(['id' => $this->ids['vds']]);
        }
        foreach (['webspace', 'webspace_op'] as $key) {
            if (isset($this->ids[$key])) {
                $pdo->prepare('DELETE FROM featherpanel_webspaces WHERE id = :id')->execute(['id' => $this->ids[$key]]);
            }
        }
        if (isset($this->ids['web_node'])) {
            $pdo->prepare('DELETE FROM featherpanel_web_nodes WHERE id = :id')->execute(['id' => $this->ids['web_node']]);
        }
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
        // Invites go by username only, so an e-mail address cannot be used to probe for accounts.
        $this->assertSame(400, $this->call($c->inviteMember($this->req('owner', ['identifier' => $this->users['operator']['email'], 'role_id' => $roles['Viewer']]), $uuid))[0]);
        $this->assertSame(201, $this->call($c->inviteMember($this->req('owner', ['identifier' => $this->users['operator']['username'], 'role_id' => $roles['Viewer']]), $uuid))[0]);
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

    public function testBatchInvitesExpiryResendAndActivityFilters(): void
    {
        $c = new TeamController();
        [$s, $b] = $this->call($c->store($this->req('owner', ['name' => 'Batch Team'])));
        $this->assertSame(201, $s);
        $uuid = $b['data']['team']['uuid'];
        $teamId = (int) Team::getByUuid($uuid)['id'];

        // Several usernames at once: duplicates collapse, each name gets its own result.
        [$s, $b] = $this->call($c->inviteMember($this->req('owner', ['usernames' => [
            $this->users['manager']['username'], strtoupper($this->users['manager']['username']),
            $this->users['operator']['username'], 'nobody-' . bin2hex(random_bytes(4)), $this->users['outsider']['email'],
        ]]), $uuid));
        $this->assertSame(201, $s);
        $this->assertSame(2, $b['data']['sent']);
        $this->assertSame([true, true, false, false], array_column($b['data']['results'], 'ok'));
        $this->assertSame(['TEAM_INVITE_USER_NOT_FOUND', 'TEAM_INVITE_USERNAME_ONLY'], array_values(array_filter(array_column($b['data']['results'], 'error_code'))));
        $this->assertSame(400, $this->call($c->inviteMember($this->req('owner', ['usernames' => array_map(static fn (int $i): string => 'user' . $i, range(1, 21))]), $uuid))[0]);

        // An expired invitation is hidden from the invitee, cannot be accepted, and can be sent again.
        $operator = TeamMember::getByTeamAndUser($teamId, (int) $this->users['operator']['id']);
        Database::getPdoConnection()->prepare('UPDATE featherpanel_team_members SET created_at = NOW() - INTERVAL 31 DAY WHERE id = :id')->execute(['id' => $operator['id']]);
        $this->assertTrue(TeamMember::inviteExpired((int) $operator['id']));
        $this->assertNotContains($uuid, array_column(TeamMember::invitesForUser((int) $this->users['operator']['id']), 'team_uuid'));
        [$s, $b] = $this->call($c->respondInvite($this->req('operator'), $uuid, true));
        $this->assertSame(410, $s);
        $this->assertSame('TEAM_INVITE_EXPIRED', $b['error_code'] ?? null);
        $listed = array_values(array_filter($this->call($c->show($this->req('owner'), $uuid))[1]['data']['members'], static fn (array $m): bool => $m['id'] === (int) $operator['id']));
        $this->assertTrue($listed[0]['invite_expired']);
        $this->assertSame(404, $this->call($c->resendInvite($this->req('owner'), $uuid, 999999999))[0]);
        $this->assertSame(200, $this->call($c->resendInvite($this->req('owner'), $uuid, (int) $operator['id']))[0]);
        $this->assertFalse(TeamMember::inviteExpired((int) $operator['id']));
        $this->assertSame(200, $this->call($c->respondInvite($this->req('operator'), $uuid, true))[0]);

        // Inviting again over an expired invite replaces it.
        $manager = TeamMember::getByTeamAndUser($teamId, (int) $this->users['manager']['id']);
        Database::getPdoConnection()->prepare('UPDATE featherpanel_team_members SET created_at = NOW() - INTERVAL 31 DAY WHERE id = :id')->execute(['id' => $manager['id']]);
        $this->assertSame(201, $this->call($c->inviteMember($this->req('owner', ['identifier' => $this->users['manager']['username']]), $uuid))[0]);
        $this->assertFalse(TeamMember::inviteExpired((int) TeamMember::getByTeamAndUser($teamId, (int) $this->users['manager']['id'])['id']));

        // Several servers at once.
        [$s, $b] = $this->call($c->attachServer($this->req('owner', ['servers' => [$this->short('shared'), $this->short('private'), $this->short('system')]]), $uuid));
        $this->assertSame(201, $s);
        $this->assertSame(2, $b['data']['added']);
        $this->assertSame([true, true, false], array_column($b['data']['results'], 'ok'));

        // Activity can be filtered by category and by member.
        $filtered = function (array $query) use ($c, $uuid): array {
            $request = $this->req('owner');
            $request->query->add($query);

            return array_unique(array_column($this->call($c->activity($request, $uuid))[1]['data']['activities'], 'event'));
        };
        $this->assertSame(['server.attached'], array_values($filtered(['category' => 'server'])));
        $this->assertSame(['member.joined'], array_values($filtered(['user' => $this->users['operator']['uuid']])));
        $this->assertContains('team.created', $filtered(['category' => 'bogus']));

        $this->assertSame(200, $this->call($c->destroy($this->req('owner'), $uuid))[0]);
    }

    public function testVdsAndWebSpacesSharedThroughTeams(): void
    {
        $pdo = Database::getPdoConnection();
        $pdo->exec((string) file_get_contents(__DIR__ . '/../../storage/migrations/2026-12-15.20.00-team-vds-webspaces.sql'));
        // Bare VDS and WebSpace rows owned by "owner"; their nodes do not matter here.
        $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
        $pdo->prepare('INSERT INTO featherpanel_vm_instances (vmid, vm_node_id, user_uuid, hostname) VALUES (:vmid, 999999, :uuid, :host)')
            ->execute(['vmid' => random_int(100000, 999999), 'uuid' => $this->users['owner']['uuid'], 'host' => 'team-vds']);
        $this->ids['vds'] = (int) $pdo->lastInsertId();
        $short = substr(bin2hex(random_bytes(4)), 0, 8);
        $pdo->prepare('INSERT INTO featherpanel_webspaces (uuid, uuidShort, name, web_node_id, webplate_id, owner_id) VALUES (:uuid, :short, :name, 999999, 1, :owner)')
            ->execute(['uuid' => UUIDUtils::generateV4(), 'short' => $short, 'name' => 'team-site', 'owner' => (int) $this->users['owner']['id']]);
        $this->ids['webspace'] = (int) $pdo->lastInsertId();
        $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
        $vds = $this->ids['vds'];

        $c = new TeamController();
        [$s, $b] = $this->call($c->store($this->req('owner', ['name' => 'Infra Team'])));
        $this->assertSame(201, $s);
        $uuid = $b['data']['team']['uuid'];
        $roles = [];
        foreach (TeamRole::listByTeam((int) Team::getByUuid($uuid)['id']) as $role) {
            $roles[$role['name']] = (int) $role['id'];
        }
        $this->assertSame(201, $this->call($c->inviteMember($this->req('owner', ['identifier' => $this->users['manager']['username'], 'role_id' => $roles['Manager']]), $uuid))[0]);
        $this->assertSame(201, $this->call($c->inviteMember($this->req('owner', ['identifier' => $this->users['operator']['username'], 'role_id' => $roles['Viewer']]), $uuid))[0]);
        $this->assertSame(200, $this->call($c->respondInvite($this->req('manager'), $uuid, true))[0]);
        $this->assertSame(200, $this->call($c->respondInvite($this->req('operator'), $uuid, true))[0]);

        // Offered to the owner, then shared; a manager cannot share what they do not own.
        [$s, $b] = $this->call($c->availableServers($this->req('owner'), $uuid));
        $this->assertSame(200, $s);
        $this->assertContains($vds, array_column($b['data']['vds'], 'id'));
        $this->assertContains($short, array_column($b['data']['webspaces'], 'uuidShort'));
        [$s, $b] = $this->call($c->attachResources($this->req('manager', ['vds' => [(string) $vds]]), $uuid, TeamResource::VDS));
        $this->assertSame('TEAM_RESOURCE_NOT_OWNED', $b['data']['results'][0]['error_code'] ?? null);
        $this->assertFalse(VmGateway::canUserAccessVmInstance((string) $this->users['operator']['uuid'], $vds));
        [$s, $b] = $this->call($c->attachResources($this->req('owner', ['vds' => [(string) $vds, '999999999']]), $uuid, TeamResource::VDS));
        $this->assertSame(201, $s);
        $this->assertSame([true, false], array_column($b['data']['results'], 'ok'));
        $this->assertSame(201, $this->call($c->attachResources($this->req('owner', ['webspaces' => [$short]]), $uuid, TeamResource::WEBSPACE))[0]);
        $this->assertSame(400, $this->call($c->attachResources($this->req('owner', ['webspaces' => []]), $uuid, TeamResource::WEBSPACE))[0]);

        // Members get the role's VDS and WebSpace permissions; outsiders get nothing.
        $op = (string) $this->users['operator']['uuid'];
        $mgr = (string) $this->users['manager']['uuid'];
        $this->assertTrue(VmGateway::canUserAccessVmInstance($op, $vds));
        $this->assertTrue(VmGateway::hasVmPermission($op, $vds, 'activity.read'));
        $this->assertFalse(VmGateway::hasVmPermission($op, $vds, 'power'));
        $this->assertTrue(VmGateway::hasVmPermission($mgr, $vds, 'power'));
        $this->assertFalse(VmGateway::canUserAccessVmInstance((string) $this->users['outsider']['uuid'], $vds));
        $space = WebSpace::getByUuidShort($short);
        $this->assertNotNull($space);
        $this->assertTrue(WebSpaceGateway::canUserAccessWebSpace($op, $short));
        $this->assertTrue(WebSpaceGateway::hasPermission($op, $space, 'file.read'));
        $this->assertFalse(WebSpaceGateway::hasPermission($op, $space, 'file.delete'));
        $this->assertTrue(WebSpaceGateway::hasPermission($mgr, $space, 'file.delete'));
        $this->assertFalse(WebSpaceGateway::canUserAccessWebSpace((string) $this->users['outsider']['uuid'], $short));
        $this->assertContains((int) $space['id'], array_keys(TeamAccess::webspaceGrantsForUser((int) $this->users['operator']['id'])));

        // The detail lists them; the activity log records them under their own categories.
        [$s, $b] = $this->call($c->show($this->req('operator'), $uuid));
        $this->assertSame([$vds], array_column($b['data']['vds'], 'id'));
        $this->assertFalse($b['data']['vds'][0]['can_detach']);
        $this->assertSame([$short], array_column($b['data']['webspaces'], 'uuidShort'));
        $request = $this->req('owner');
        $request->query->set('category', 'vds');
        $this->assertSame(['vds.attached'], array_values(array_unique(array_column($this->call($c->activity($request, $uuid))[1]['data']['activities'], 'event'))));

        // A member's own WebSpace leaves the team with them.
        $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
        $opShort = substr(bin2hex(random_bytes(4)), 0, 8);
        $pdo->prepare('INSERT INTO featherpanel_webspaces (uuid, uuidShort, name, web_node_id, webplate_id, owner_id) VALUES (:uuid, :short, :name, 999999, 1, :owner)')
            ->execute(['uuid' => UUIDUtils::generateV4(), 'short' => $opShort, 'name' => 'op-site', 'owner' => (int) $this->users['operator']['id']]);
        $this->ids['webspace_op'] = (int) $pdo->lastInsertId();
        $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
        $this->assertSame(403, $this->call($c->attachResources($this->req('operator', ['webspaces' => [$opShort]]), $uuid, TeamResource::WEBSPACE))[0], 'a viewer may not share');
        $this->assertSame(201, $this->call($c->inviteMember($this->req('owner', ['identifier' => $this->users['outsider']['username'], 'role_id' => $roles['Manager']]), $uuid))[0]);
        $this->assertSame(200, $this->call($c->respondInvite($this->req('outsider'), $uuid, true))[0]);
        $pdo->prepare('UPDATE featherpanel_webspaces SET owner_id = :o WHERE id = :id')->execute(['o' => (int) $this->users['outsider']['id'], 'id' => $this->ids['webspace_op']]);
        $this->assertSame(201, $this->call($c->attachResources($this->req('outsider', ['webspaces' => [$opShort]]), $uuid, TeamResource::WEBSPACE))[0]);
        $this->assertTrue(WebSpaceGateway::canUserAccessWebSpace($op, $opShort));
        $this->assertSame(200, $this->call($c->leave($this->req('outsider'), $uuid))[0]);
        $this->assertFalse(TeamResource::isAttached(TeamResource::WEBSPACE, (int) Team::getByUuid($uuid)['id'], $this->ids['webspace_op']));
        $this->assertFalse(WebSpaceGateway::canUserAccessWebSpace($op, $opShort));
        $this->assertTrue(TeamResource::isAttached(TeamResource::WEBSPACE, (int) Team::getByUuid($uuid)['id'], (int) $space['id']));

        // A viewer cannot remove them; a manager can, and access ends.
        $this->assertSame(403, $this->call($c->detachResource($this->req('operator'), $uuid, TeamResource::VDS, (string) $vds))[0]);
        $this->assertSame(200, $this->call($c->detachResource($this->req('manager'), $uuid, TeamResource::VDS, (string) $vds))[0]);
        $this->assertSame(200, $this->call($c->detachResource($this->req('manager'), $uuid, TeamResource::WEBSPACE, $short))[0]);
        $this->assertSame(404, $this->call($c->detachResource($this->req('manager'), $uuid, TeamResource::WEBSPACE, $short))[0]);
        $this->assertFalse(VmGateway::canUserAccessVmInstance($op, $vds));
        $this->assertFalse(WebSpaceGateway::canUserAccessWebSpace($op, $short));

        // A new owner ends every team share the old owner chose, and the team log says so.
        $this->assertSame(201, $this->call($c->attachResources($this->req('owner', ['vds' => [(string) $vds]]), $uuid, TeamResource::VDS))[0]);
        $this->assertTrue(VmGateway::canUserAccessVmInstance($op, $vds));
        $this->assertSame(1, TeamAccess::unshareFromAllTeams('vds', $vds, 'team-vds', (int) $this->users['owner']['id']));
        $this->assertSame(0, TeamAccess::unshareFromAllTeams('vds', $vds, 'team-vds', null));
        $this->assertFalse(VmGateway::canUserAccessVmInstance($op, $vds));
        $request = $this->req('owner');
        $request->query->set('category', 'vds');
        $latest = $this->call($c->activity($request, $uuid))[1]['data']['activities'][0];
        $this->assertSame('vds.detached', $latest['event']);
        $this->assertSame('owner_changed', $latest['metadata']['reason'] ?? null);

        $this->assertSame(200, $this->call($c->destroy($this->req('owner'), $uuid))[0]);
    }

    public function testLosingTeamAccessEndsWebSpaceDaemonSessions(): void
    {
        $pdo = Database::getPdoConnection();
        $pdo->exec((string) file_get_contents(__DIR__ . '/../../storage/migrations/2026-12-15.20.00-team-vds-webspaces.sql'));
        $pdo->prepare('INSERT INTO featherpanel_web_nodes (uuid, name, location_id, fqdn, daemon_token_id, daemon_token) VALUES (:u, :n, :l, :f, :ti, :t)')
            ->execute(['u' => UUIDUtils::generateV4(), 'n' => 'team-web-node', 'l' => $this->ids['location'], 'f' => '127.0.0.1', 'ti' => 'x', 't' => 'y']);
        $this->ids['web_node'] = (int) $pdo->lastInsertId();
        $short = substr(bin2hex(random_bytes(4)), 0, 8);
        $spaceUuid = UUIDUtils::generateV4();
        $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
        $pdo->prepare('INSERT INTO featherpanel_webspaces (uuid, uuidShort, name, web_node_id, webplate_id, owner_id) VALUES (:uuid, :short, :name, :node, 1, :owner)')
            ->execute(['uuid' => $spaceUuid, 'short' => $short, 'name' => 'team-site', 'node' => $this->ids['web_node'], 'owner' => (int) $this->users['owner']['id']]);
        $this->ids['webspace'] = (int) $pdo->lastInsertId();
        $pdo->exec('SET FOREIGN_KEY_CHECKS=1');

        $calls = [];
        FeatherQuilldClient::$sender = static function (array $node, string $method, string $path, ?array $body) use (&$calls): array {
            $calls[] = ['path' => $path, 'body' => $body];

            return ['ok' => true, 'status' => 200, 'body' => null, 'error' => null];
        };

        $c = new TeamController();
        [, $b] = $this->call($c->store($this->req('owner', ['name' => 'Web Team'])));
        $uuid = $b['data']['team']['uuid'];
        $teamId = (int) Team::getByUuid($uuid)['id'];
        foreach (['operator', 'manager'] as $who) {
            $this->assertSame(201, $this->call($c->inviteMember($this->req('owner', ['identifier' => $this->users[$who]['username']]), $uuid))[0]);
            $this->assertSame(200, $this->call($c->respondInvite($this->req($who), $uuid, true))[0]);
        }
        $this->assertSame(201, $this->call($c->attachResources($this->req('owner', ['webspaces' => [$short]]), $uuid, TeamResource::WEBSPACE))[0]);
        $this->assertSame([], $calls);
        $roles = [];
        foreach (TeamRole::listByTeam($teamId) as $role) {
            $roles[$role['name']] = $role;
        }
        $permsPushedTo = static function (array $calls, string $userUuid): ?array {
            foreach ($calls as $call) {
                if (str_ends_with($call['path'], '/ws/permissions') && ($call['body']['user'] ?? null) === $userUuid) {
                    return $call['body']['permissions'];
                }
            }

            return null;
        };

        // A new role reaches open consoles right away.
        $operatorMember = TeamMember::getByTeamAndUser($teamId, (int) $this->users['operator']['id']);
        $this->assertSame(200, $this->call($c->updateMember($this->req('owner', ['role_id' => (int) $roles['Manager']['id']]), $uuid, (int) $operatorMember['id']))[0]);
        $this->assertSame('/api/webspaces/' . $spaceUuid . '/ws/permissions', $calls[0]['path']);
        $this->assertContains('file.delete', $permsPushedTo($calls, (string) $this->users['operator']['uuid']));

        // Editing a role's WebSpace permissions updates everyone holding it; other edits do not call the daemon.
        $calls = [];
        $viewer = $roles['Viewer'];
        $viewerPerms = TeamPermissions::decode($viewer['permissions']);
        $this->assertSame(200, $this->call($c->updateRole($this->req('owner', ['name' => 'Viewer', 'priority' => (int) $viewer['priority'], 'permissions' => array_values(array_diff($viewerPerms, ['webspace.file.read']))]), $uuid, (int) $viewer['id']))[0]);
        $pushed = $permsPushedTo($calls, (string) $this->users['manager']['uuid']);
        $this->assertNotNull($pushed);
        $this->assertNotContains('file.read', $pushed);
        $this->assertNull($permsPushedTo($calls, (string) $this->users['operator']['uuid']));
        $calls = [];
        $this->assertSame(200, $this->call($c->updateRole($this->req('owner', ['name' => 'Viewers', 'priority' => (int) $viewer['priority'], 'permissions' => array_values(array_diff($viewerPerms, ['webspace.file.read']))]), $uuid, (int) $viewer['id']))[0]);
        $this->assertSame([], $calls);

        // Removed from the team: their sessions on the shared WebSpace end.
        $calls = [];
        $this->assertSame(200, $this->call($c->removeMember($this->req('owner'), $uuid, (int) $operatorMember['id']))[0]);
        $this->assertSame([['path' => '/api/deauthorize-user', 'body' => ['user' => $this->users['operator']['uuid'], 'webspaces' => [$spaceUuid]]]], $calls);

        // Unshared: the remaining member loses it, the owner keeps theirs.
        $calls = [];
        $this->assertSame(200, $this->call($c->detachResource($this->req('owner'), $uuid, TeamResource::WEBSPACE, $short))[0]);
        $this->assertSame([['path' => '/api/deauthorize-user', 'body' => ['user' => $this->users['manager']['uuid'], 'webspaces' => [$spaceUuid]]]], $calls);

        $this->assertSame(200, $this->call($c->destroy($this->req('owner'), $uuid))[0]);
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
