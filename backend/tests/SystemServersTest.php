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
use App\Chat\Role;
use App\Chat\User;
use App\Chat\Server;
use App\Permissions;
use App\Chat\Subuser;
use App\Chat\Database;
use App\Chat\VmSubuser;
use App\Chat\Permission;
use App\Chat\VmInstance;
use App\Helpers\VmGateway;
use App\Chat\SubuserInvite;
use App\Helpers\ServerGateway;
use PHPUnit\Framework\TestCase;
use App\Helpers\PermissionHelper;
use App\Services\NodeVisibilityService;
use App\Services\User\UserDeletionService;
use App\Controllers\Admin\ServersController;
use Symfony\Component\HttpFoundation\Request;
use App\Services\Notifications\WarningService;
use Symfony\Component\HttpFoundation\Response;
use App\Controllers\Admin\VmInstancesController;

/**
 * System servers and VDS: infrastructure owned by the panel instead of a user account.
 * Runs against the real schema (migrations applied), with one visible and one hidden node.
 */
class SystemServersTest extends TestCase
{
    private const MIGRATION = __DIR__ . '/../storage/migrations/2026-12-11.18.00-system-servers.sql';

    private \PDO $pdo;

    private string $suffix;

    private int $realmId;

    private int $spellId;

    private int $visibleNode;

    private int $hiddenNode;

    private int $vmNode;

    /** @var array<string, mixed> */
    private array $owner;

    /** @var array<string, mixed> */
    private array $stranger;

    /** @var array<string, mixed> */
    private array $staff;

    /** @var array<string, mixed> */
    private array $restrictedStaff;

    /** @var list<int> */
    private array $serverIds = [];

    /** @var list<int> */
    private array $vmIds = [];

    /** @var list<int> */
    private array $userIds = [];

    /** @var list<int> */
    private array $roleIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        App::getInstance(false, true, true);
        $this->pdo = Database::getPdoConnection();
        $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        $this->suffix = bin2hex(random_bytes(4));

        $this->pdo->prepare('INSERT INTO featherpanel_realms (name) VALUES (:name)')->execute(['name' => 'sys-realm-' . $this->suffix]);
        $this->realmId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO featherpanel_spells (uuid, realm_id, author, name) VALUES (:uuid, :realm, :author, :name)')
            ->execute(['uuid' => $this->uuid(), 'realm' => $this->realmId, 'author' => 'test@example.com', 'name' => 'sys-spell-' . $this->suffix]);
        $this->spellId = (int) $this->pdo->lastInsertId();

        $this->visibleNode = $this->insertNode('sys-visible-' . $this->suffix);
        $this->hiddenNode = $this->insertNode('sys-hidden-' . $this->suffix);
        $this->pdo->prepare('INSERT INTO featherpanel_vm_nodes (name, location_id, fqdn, port, user, token_id, secret) VALUES (:name, 1, :fqdn, 1, :user, :tid, :secret)')
            ->execute(['name' => 'sys-vm-' . $this->suffix, 'fqdn' => '127.0.0.1', 'user' => 'root@pam', 'tid' => 'tid', 'secret' => 'secret']);
        $this->vmNode = (int) $this->pdo->lastInsertId();

        $userRole = $this->createRole('sys_user', []);
        $staffRole = $this->createRole('sys_staff', [Permissions::ADMIN_SERVERS_VIEW, Permissions::ADMIN_SERVERS_EDIT, Permissions::ADMIN_VM_INSTANCES_VIEW, Permissions::ADMIN_VM_INSTANCES_EDIT]);
        $restrictedRole = $this->createRole('sys_restricted', [Permissions::ADMIN_SERVERS_VIEW, Permissions::ADMIN_SERVERS_EDIT]);
        NodeVisibilityService::savePolicy('role', (string) $restrictedRole, 'wings', true, [$this->visibleNode]);

        $this->owner = $this->createUser('sysowner', $userRole);
        $this->stranger = $this->createUser('sysstranger', $userRole);
        $this->staff = $this->createUser('sysstaff', $staffRole);
        $this->restrictedStaff = $this->createUser('sysrestricted', $restrictedRole);
    }

    protected function tearDown(): void
    {
        foreach ($this->serverIds as $id) {
            $this->pdo->prepare('DELETE FROM featherpanel_server_subusers WHERE server_id = :id')->execute(['id' => $id]);
            $this->pdo->prepare('DELETE FROM featherpanel_server_subuser_invites WHERE server_id = :id')->execute(['id' => $id]);
            $this->pdo->prepare('DELETE FROM featherpanel_servers WHERE id = :id')->execute(['id' => $id]);
        }
        foreach ($this->vmIds as $id) {
            $this->pdo->prepare('DELETE FROM featherpanel_vm_subusers WHERE vm_instance_id = :id')->execute(['id' => $id]);
            $this->pdo->prepare('DELETE FROM featherpanel_vm_instances WHERE id = :id')->execute(['id' => $id]);
        }
        foreach ([$this->visibleNode, $this->hiddenNode] as $id) {
            $this->pdo->prepare('DELETE FROM featherpanel_allocations WHERE node_id = :id')->execute(['id' => $id]);
            $this->pdo->prepare('DELETE FROM featherpanel_nodes WHERE id = :id')->execute(['id' => $id]);
        }
        $this->pdo->prepare('DELETE FROM featherpanel_vm_nodes WHERE id = :id')->execute(['id' => $this->vmNode]);
        $this->pdo->prepare('DELETE FROM featherpanel_spells WHERE id = :id')->execute(['id' => $this->spellId]);
        $this->pdo->prepare('DELETE FROM featherpanel_realms WHERE id = :id')->execute(['id' => $this->realmId]);
        foreach ($this->userIds as $id) {
            $this->pdo->prepare('DELETE FROM featherpanel_users WHERE id = :id')->execute(['id' => $id]);
        }
        foreach ($this->roleIds as $roleId) {
            NodeVisibilityService::savePolicy('role', (string) $roleId, 'wings', false, []);
            $this->pdo->prepare('DELETE FROM featherpanel_permissions WHERE role_id = :id')->execute(['id' => $roleId]);
            Role::deleteRole($roleId);
        }
        PermissionHelper::resetRequestCache();
        $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        parent::tearDown();
    }

    public function testMigrationIsIdempotentAndKeepsExistingServersUserOwned(): void
    {
        $regular = $this->insertServer($this->visibleNode, (int) $this->owner['id']);

        $this->runMigration();
        $this->runMigration();

        $columns = $this->pdo->query("SELECT TABLE_NAME, COLUMN_NAME, IS_NULLABLE, COLUMN_DEFAULT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND ((TABLE_NAME = 'featherpanel_servers' AND COLUMN_NAME IN ('is_system', 'owner_id')) OR (TABLE_NAME = 'featherpanel_vm_instances' AND COLUMN_NAME = 'is_system'))")->fetchAll(\PDO::FETCH_ASSOC);
        $byKey = [];
        foreach ($columns as $column) {
            $byKey[$column['TABLE_NAME'] . '.' . $column['COLUMN_NAME']] = $column;
        }
        self::assertSame('YES', $byKey['featherpanel_servers.owner_id']['IS_NULLABLE'] ?? null);
        self::assertSame('NO', $byKey['featherpanel_servers.is_system']['IS_NULLABLE'] ?? null);
        self::assertSame('0', (string) ($byKey['featherpanel_servers.is_system']['COLUMN_DEFAULT'] ?? ''));
        self::assertSame('NO', $byKey['featherpanel_vm_instances.is_system']['IS_NULLABLE'] ?? null);

        $fk = (int) $this->pdo->query("SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'featherpanel_servers' AND COLUMN_NAME = 'owner_id' AND REFERENCED_TABLE_NAME = 'featherpanel_users'")->fetchColumn();
        self::assertSame(1, $fk, 'the owner foreign key stays in place');

        $row = Server::getServerById($regular);
        self::assertNotNull($row);
        self::assertSame(0, (int) $row['is_system']);
        self::assertSame((int) $this->owner['id'], (int) $row['owner_id']);
        self::assertFalse(Server::isSystem($row));
    }

    public function testSystemServerIsCreatedWithoutAnOwner(): void
    {
        $uuid = $this->uuid();
        $allocation = $this->insertAllocation($this->visibleNode, 42001);
        $id = Server::createServer([
            'uuid' => $uuid,
            'uuidShort' => substr(str_replace('-', '', $uuid), 0, 8),
            'node_id' => $this->visibleNode,
            'name' => 'sys-created-' . $this->suffix,
            'owner_id' => (int) $this->owner['id'],
            'is_system' => true,
            'memory' => 512,
            'swap' => 0,
            'disk' => 1024,
            'io' => 500,
            'cpu' => 100,
            'allocation_id' => $allocation,
            'realms_id' => $this->realmId,
            'spell_id' => $this->spellId,
            'startup' => 'run',
            'image' => 'image:latest',
        ]);
        self::assertIsInt($id);
        $this->serverIds[] = $id;
        $row = Server::getServerById($id);
        self::assertNotNull($row);
        self::assertNull($row['owner_id'], 'a system server never keeps an owner');
        self::assertTrue(Server::isSystem($row));

        // A regular server still needs a real owner.
        $uuid2 = $this->uuid();
        self::assertFalse(Server::createServer([
            'uuid' => $uuid2,
            'uuidShort' => substr(str_replace('-', '', $uuid2), 0, 8),
            'node_id' => $this->visibleNode,
            'name' => 'sys-no-owner-' . $this->suffix,
            'memory' => 512,
            'swap' => 0,
            'disk' => 1024,
            'io' => 500,
            'cpu' => 100,
            'allocation_id' => $this->insertAllocation($this->visibleNode, 42002),
            'realms_id' => $this->realmId,
            'spell_id' => $this->spellId,
            'startup' => 'run',
            'image' => 'image:latest',
        ]));
    }

    public function testRegularUsersCannotSeeOrAccessSystemServers(): void
    {
        $system = $this->insertServer($this->visibleNode, null, true);
        $server = Server::getServerById($system);
        self::assertNotNull($server);

        // Even a stale subuser row (inserted directly) gives a regular user no access.
        $this->pdo->prepare('INSERT INTO featherpanel_server_subusers (user_id, server_id, permissions) VALUES (:user, :server, :perms)')
            ->execute(['user' => $this->stranger['id'], 'server' => $system, 'perms' => '["*"]']);

        self::assertFalse(ServerGateway::canUserAccessServer((string) $this->owner['uuid'], (string) $server['uuid']));
        self::assertFalse(ServerGateway::canUserAccessServer((string) $this->stranger['uuid'], (string) $server['uuid']));
        self::assertTrue(ServerGateway::canUserAccessServer((string) $this->staff['uuid'], (string) $server['uuid']));

        $ownedIds = array_map('intval', array_column(Server::getServersByOwnerId((int) $this->owner['id']), 'id'));
        self::assertNotContains($system, $ownedIds);
        self::assertSame(0, UserDeletionService::getActiveServicesSummary($this->owner)['servers']);

        // New subusers and invite links are refused.
        self::assertFalse(Subuser::createSubuser(['user_id' => (int) $this->owner['id'], 'server_id' => $system, 'permissions' => '[]']));
        self::assertNull(SubuserInvite::create($system, (int) $this->staff['id'], ['control.console'], 3600, 1));
    }

    public function testAdminsCanListAndFilterSystemServersWithinTheirNodeScope(): void
    {
        $regular = $this->insertServer($this->visibleNode, (int) $this->owner['id']);
        $systemVisible = $this->insertServer($this->visibleNode, null, true);
        $systemHidden = $this->insertServer($this->hiddenNode, null, true);
        $controller = new ServersController();

        $ids = $this->listServerIds($controller, $this->staff, ['is_system' => 'true']);
        self::assertContains($systemVisible, $ids);
        self::assertContains($systemHidden, $ids);
        self::assertNotContains($regular, $ids);

        $ids = $this->listServerIds($controller, $this->staff, ['is_system' => 'false']);
        self::assertContains($regular, $ids);
        self::assertNotContains($systemVisible, $ids);

        $ids = $this->listServerIds($controller, $this->staff, []);
        self::assertContains($regular, $ids);
        self::assertContains($systemVisible, $ids);

        // Node visibility still applies to system servers.
        $ids = $this->listServerIds($controller, $this->restrictedStaff, ['is_system' => 'true']);
        self::assertContains($systemVisible, $ids);
        self::assertNotContains($systemHidden, $ids);
        self::assertSame(404, $controller->show($this->request('GET', '/x', $this->restrictedStaff), $systemHidden)->getStatusCode());

        $response = $controller->show($this->request('GET', '/x', $this->staff), $systemVisible);
        self::assertSame(200, $response->getStatusCode());
        $shown = $this->json($response)['data'] ?? [];
        self::assertSame(1, (int) ($shown['is_system'] ?? 0));
        self::assertNull($shown['owner'] ?? null);

        self::assertSame(400, $controller->index($this->request('GET', '/x', $this->staff, null, ['is_system' => 'maybe']))->getStatusCode());

        // The dashboard "all servers" tab for staff (everything not owned by the viewer) includes system servers.
        $others = array_map('intval', array_column(Server::searchServers(limit: 1000, excludeOwnerId: (int) $this->staff['id']), 'id'));
        self::assertContains($systemVisible, $others);
    }

    public function testAdminCanConvertServersBothWays(): void
    {
        $id = $this->insertServer($this->visibleNode, (int) $this->owner['id']);
        $this->pdo->prepare('INSERT INTO featherpanel_server_subusers (user_id, server_id, permissions) VALUES (:user, :server, :perms)')
            ->execute(['user' => $this->stranger['id'], 'server' => $id, 'perms' => '[]']);
        $controller = new ServersController();

        $response = $controller->update($this->request('PATCH', '/x', $this->staff, ['is_system' => true]), $id);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $row = Server::getServerById($id);
        self::assertNotNull($row);
        self::assertTrue(Server::isSystem($row));
        self::assertNull($row['owner_id']);
        self::assertSame([], Subuser::getSubusersByServerId($id), 'subusers are removed from a system server');

        // An owner sent alongside a system server is ignored rather than stored.
        $response = $controller->update($this->request('PATCH', '/x', $this->staff, ['name' => 'renamed-' . $this->suffix, 'owner_id' => (int) $this->owner['id']]), $id);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $row = Server::getServerById($id);
        self::assertNull($row['owner_id'] ?? null);
        self::assertSame('renamed-' . $this->suffix, $row['name'] ?? null);

        $response = $controller->update($this->request('PATCH', '/x', $this->staff, ['is_system' => false]), $id);
        self::assertSame(400, $response->getStatusCode());
        self::assertSame('OWNER_REQUIRED', $this->json($response)['error_code'] ?? null);

        $response = $controller->update($this->request('PATCH', '/x', $this->staff, ['is_system' => false, 'owner_id' => (int) $this->owner['id']]), $id);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $row = Server::getServerById($id);
        self::assertFalse(Server::isSystem($row));
        self::assertSame((int) $this->owner['id'], (int) ($row['owner_id'] ?? 0));

        // Restricted staff cannot touch a system server on a hidden node.
        $hidden = $this->insertServer($this->hiddenNode, null, true);
        self::assertSame(404, $controller->show($this->request('GET', '/x', $this->restrictedStaff), $hidden)->getStatusCode());
    }

    public function testCreateValidatesTheSystemFlagAndWarningsNeedAnOwner(): void
    {
        $controller = new ServersController();
        $response = $controller->create($this->request('PUT', '/x', $this->staff, ['is_system' => 'maybe', 'name' => 'x']));
        self::assertSame(400, $response->getStatusCode());
        self::assertSame('INVALID_DATA_TYPE', $this->json($response)['error_code'] ?? null);

        $response = $controller->create($this->request('PUT', '/x', $this->staff, ['name' => 'x']));
        self::assertSame(400, $response->getStatusCode());
        self::assertSame('MISSING_REQUIRED_FIELDS', $this->json($response)['error_code'] ?? null);

        $system = $this->insertServer($this->visibleNode, null, true);
        self::assertFalse(WarningService::send(['title' => 't', 'message_markdown' => 'm', 'server_id' => $system, 'send_email' => false]));
    }

    public function testDeletingAUserLeavesSystemServersAndVdsAlone(): void
    {
        $system = $this->insertServer($this->visibleNode, null, true);
        $systemVm = $this->createVm((string) $this->owner['uuid'], true);
        self::assertNull($systemVm['user_uuid'], 'a system VDS never keeps a user');

        $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        $this->pdo->prepare('DELETE FROM featherpanel_users WHERE id = :id')->execute(['id' => $this->owner['id']]);
        $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 0');

        $row = Server::getServerById($system);
        self::assertNotNull($row);
        self::assertTrue(Server::isSystem($row));
        $vm = VmInstance::getById((int) $systemVm['id']);
        self::assertNotNull($vm);
        self::assertTrue(VmInstance::isSystem($vm));
    }

    public function testSystemVdsAreHiddenFromUsersAndManagedByStaff(): void
    {
        $regularVm = $this->createVm((string) $this->owner['uuid'], false);
        $systemVm = $this->createVm(null, true);
        $systemId = (int) $systemVm['id'];

        self::assertFalse(VmGateway::canUserAccessVmInstance((string) $this->owner['uuid'], $systemId));
        self::assertFalse(VmGateway::hasVmPermission((string) $this->owner['uuid'], $systemId, 'power'));
        self::assertTrue(VmGateway::canUserAccessVmInstance((string) $this->staff['uuid'], $systemId));
        self::assertTrue(VmGateway::canUserAccessVmInstance((string) $this->owner['uuid'], (int) $regularVm['id']));
        self::assertNull(VmSubuser::create(['user_id' => (int) $this->stranger['id'], 'vm_instance_id' => $systemId, 'permissions' => ['power']]));

        $owned = array_map('intval', array_column(VmInstance::getByUserUuid((string) $this->owner['uuid'], 1, 100), 'id'));
        self::assertNotContains($systemId, $owned);

        $systemOnly = array_map('intval', array_column(VmInstance::getAll(1, 100, null, null, true), 'id'));
        self::assertContains($systemId, $systemOnly);
        self::assertNotContains((int) $regularVm['id'], $systemOnly);
        self::assertSame(count($systemOnly), min(100, VmInstance::countAll(null, null, true)));

        // Turning a regular VDS into a system one drops its user and subusers; turning it back keeps it unassigned.
        VmSubuser::create(['user_id' => (int) $this->stranger['id'], 'vm_instance_id' => (int) $regularVm['id'], 'permissions' => ['power']]);
        $controller = new VmInstancesController();
        $response = $controller->update($this->request('PATCH', '/x', $this->staff, ['is_system' => true, 'user_uuid' => $this->owner['uuid']]), (int) $regularVm['id']);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $converted = VmInstance::getById((int) $regularVm['id']);
        self::assertTrue(VmInstance::isSystem($converted));
        self::assertNull($converted['user_uuid'] ?? null);
        self::assertSame([], VmSubuser::getSubusersByVmInstance((int) $regularVm['id']));

        $response = $controller->update($this->request('PATCH', '/x', $this->staff, ['is_system' => false, 'user_uuid' => $this->owner['uuid']]), (int) $regularVm['id']);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $back = VmInstance::getById((int) $regularVm['id']);
        self::assertFalse(VmInstance::isSystem($back));
        self::assertSame($this->owner['uuid'], $back['user_uuid'] ?? null);

        $response = $controller->index($this->request('GET', '/x', $this->staff, null, ['is_system' => 'true', 'limit' => '100']));
        self::assertSame(200, $response->getStatusCode());
        $listed = array_map('intval', array_column($this->json($response)['data']['instances'] ?? [], 'id'));
        self::assertContains($systemId, $listed);
        self::assertNotContains((int) $regularVm['id'], $listed);
    }

    private function runMigration(): void
    {
        $sql = (string) file_get_contents(self::MIGRATION);
        $sql = (string) preg_replace('/^--.*$/m', '', $sql);
        foreach (preg_split('/;\s*\n/', $sql) ?: [] as $statement) {
            $statement = trim($statement);
            if ($statement !== '') {
                // EXECUTE of the guard returns a result set ("SELECT 1"); close it before the next statement.
                $stmt = $this->pdo->query($statement);
                if ($stmt !== false) {
                    $stmt->closeCursor();
                }
            }
        }
    }

    /**
     * @param array<string, mixed> $actor
     * @param array<string, string> $query
     *
     * @return list<int>
     */
    private function listServerIds(ServersController $controller, array $actor, array $query): array
    {
        $response = $controller->index($this->request('GET', '/api/admin/servers', $actor, null, $query + ['limit' => '100']));
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        return array_map('intval', array_column($this->json($response)['data']['servers'] ?? [], 'id'));
    }

    /**
     * @param array<string, mixed> $actor
     * @param array<string, mixed>|null $body
     * @param array<string, string> $query
     */
    private function request(string $method, string $uri, array $actor, ?array $body = null, array $query = []): Request
    {
        $request = Request::create($uri, $method, $query, [], [], [], $body === null ? null : (string) json_encode($body));
        $request->attributes->set('user', $actor);

        return $request;
    }

    /**
     * @return array<string, mixed>
     */
    private function json(Response $response): array
    {
        $decoded = json_decode((string) $response->getContent(), true);

        return is_array($decoded) ? $decoded : [];
    }

    private function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    /**
     * @param list<string> $permissions
     */
    private function createRole(string $name, array $permissions): int
    {
        $roleId = Role::createRole(['name' => $name . '_' . $this->suffix, 'display_name' => $name, 'color' => '#123456']);
        self::assertIsInt($roleId);
        $this->roleIds[] = $roleId;
        foreach ($permissions as $permission) {
            Permission::createPermission(['role_id' => $roleId, 'permission' => $permission]);
        }
        PermissionHelper::clearRolePermissionCache($roleId);
        PermissionHelper::resetRequestCache();

        return $roleId;
    }

    /**
     * @return array<string, mixed>
     */
    private function createUser(string $name, int $roleId): array
    {
        $uuid = $this->uuid();
        $this->pdo->prepare('INSERT INTO featherpanel_users (username, first_name, last_name, email, password, remember_token, uuid, role_id) VALUES (:username, :first, :last, :email, :password, :token, :uuid, :role)')
            ->execute([
                'username' => $name . $this->suffix,
                'first' => 'Sys',
                'last' => 'Test',
                'email' => $name . $this->suffix . '@example.com',
                'password' => 'x',
                'token' => bin2hex(random_bytes(16)),
                'uuid' => $uuid,
                'role' => $roleId,
            ]);
        $id = (int) $this->pdo->lastInsertId();
        $this->userIds[] = $id;
        $user = User::getUserById($id);
        self::assertNotNull($user);

        return $user;
    }

    private function insertNode(string $name): int
    {
        // Port 1 on localhost refuses at once, so Wings calls made during an update fail fast.
        $stmt = $this->pdo->prepare('INSERT INTO featherpanel_nodes (uuid, name, location_id, fqdn, daemonListen, daemon_token_id, daemon_token) VALUES (:uuid, :name, 1, :fqdn, 1, :tid, :token)');
        $stmt->execute(['uuid' => $this->uuid(), 'name' => $name, 'fqdn' => '127.0.0.1', 'tid' => bin2hex(random_bytes(8)), 'token' => 'token']);

        return (int) $this->pdo->lastInsertId();
    }

    private function insertAllocation(int $nodeId, int $port): int
    {
        $stmt = $this->pdo->prepare('INSERT INTO featherpanel_allocations (node_id, ip, port) VALUES (:node, :ip, :port)');
        $stmt->execute(['node' => $nodeId, 'ip' => '10.20.30.40', 'port' => $port]);

        return (int) $this->pdo->lastInsertId();
    }

    private function insertServer(int $nodeId, ?int $ownerId, bool $system = false): int
    {
        $uuid = $this->uuid();
        $stmt = $this->pdo->prepare('INSERT INTO featherpanel_servers (uuid, uuidShort, node_id, name, owner_id, is_system, memory, swap, disk, io, cpu, allocation_id, realms_id, spell_id, startup, image) VALUES (:uuid, :short, :node, :name, :owner, :system, 512, 0, 1024, 500, 100, :alloc, :realm, :spell, :startup, :image)');
        $stmt->execute([
            'uuid' => $uuid,
            'short' => substr(str_replace('-', '', $uuid), 0, 8),
            'node' => $nodeId,
            'name' => 'sys-server-' . substr($uuid, 0, 6),
            'owner' => $ownerId,
            'system' => $system ? 1 : 0,
            'alloc' => random_int(1000000, 2000000000),
            'realm' => $this->realmId,
            'spell' => $this->spellId,
            'startup' => 'run',
            'image' => 'image:latest',
        ]);
        $id = (int) $this->pdo->lastInsertId();
        $this->serverIds[] = $id;

        return $id;
    }

    /**
     * @return array<string, mixed>
     */
    private function createVm(?string $userUuid, bool $system): array
    {
        $vm = VmInstance::create([
            'vmid' => random_int(100000, 999999),
            'vm_node_id' => $this->vmNode,
            'user_uuid' => $userUuid,
            'is_system' => $system,
            'pve_node' => 'pve',
            'vm_type' => 'qemu',
            'hostname' => 'sys-vm-' . bin2hex(random_bytes(3)),
            'status' => 'stopped',
        ]);
        self::assertNotNull($vm);
        $this->vmIds[] = (int) $vm['id'];

        return $vm;
    }
}
