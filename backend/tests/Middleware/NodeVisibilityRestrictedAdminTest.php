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
use App\Chat\Role;
use App\Chat\Mount;
use App\Chat\Database;
use App\Chat\Allocation;
use App\Chat\ServerActivity;
use App\Chat\DatabaseInstance;
use PHPUnit\Framework\TestCase;
use App\Services\NodeVisibilityService;
use App\Controllers\Admin\MountsController;
use App\Middleware\NodeVisibilityMiddleware;
use Symfony\Component\HttpFoundation\Request;
use App\Controllers\Admin\DatabasesController;
use Symfony\Component\HttpFoundation\Response;
use App\Controllers\Admin\AllocationsController;
use App\Controllers\Admin\NodeVisibilityController;
use App\Controllers\Admin\InactiveCleanupController;

/**
 * Restricted administrators against real rows: one visible node, one hidden node.
 */
class NodeVisibilityRestrictedAdminTest extends TestCase
{
    private \PDO $pdo;

    private int $roleId;

    private string $actorUuid;

    /** @var array{uuid: string, role_id: int} */
    private array $actor;

    private int $visibleNode;

    private int $hiddenNode;

    private int $visibleServer;

    private int $hiddenServer;

    private int $visibleAllocation;

    private int $hiddenAllocation;

    /** @var list<int> */
    private array $databaseIds = [];

    /** @var list<int> */
    private array $mountIds = [];

    /** @var list<int> */
    private array $roleIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        App::getInstance(false, true, true);
        $this->pdo = Database::getPdoConnection();
        $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 0');

        $suffix = bin2hex(random_bytes(4));
        $roleId = Role::createRole([
            'name' => 'nv_restricted_' . $suffix,
            'display_name' => 'Node visibility restricted admin',
            'color' => '#123456',
        ]);
        $this->assertIsInt($roleId);
        $this->roleId = $roleId;
        $this->roleIds[] = $roleId;
        $this->actorUuid = $this->uuid();
        $this->actor = ['uuid' => $this->actorUuid, 'role_id' => $this->roleId];

        $this->visibleNode = $this->insertNode('nv-visible-' . $suffix);
        $this->hiddenNode = $this->insertNode('nv-hidden-' . $suffix);
        $this->visibleAllocation = $this->insertAllocation($this->visibleNode, 41001);
        $this->hiddenAllocation = $this->insertAllocation($this->hiddenNode, 41002);
        $this->visibleServer = $this->insertServer($this->visibleNode);
        $this->hiddenServer = $this->insertServer($this->hiddenNode);

        NodeVisibilityService::savePolicy('role', (string) $this->roleId, 'wings', true, [$this->visibleNode]);
    }

    protected function tearDown(): void
    {
        foreach ($this->mountIds as $id) {
            $this->pdo->prepare('DELETE FROM featherpanel_mountables WHERE mount_id = :id')->execute(['id' => $id]);
            Mount::deleteMountById($id);
        }
        foreach ($this->databaseIds as $id) {
            DatabaseInstance::hardDeleteDatabase($id);
        }
        $nodes = [$this->visibleNode, $this->hiddenNode];
        $servers = [$this->visibleServer, $this->hiddenServer];
        foreach ($servers as $id) {
            $this->pdo->prepare('DELETE FROM featherpanel_server_activities WHERE server_id = :id')->execute(['id' => $id]);
            $this->pdo->prepare('DELETE FROM featherpanel_servers WHERE id = :id')->execute(['id' => $id]);
        }
        foreach ($nodes as $id) {
            $this->pdo->prepare('DELETE FROM featherpanel_allocations WHERE node_id = :id')->execute(['id' => $id]);
            $this->pdo->prepare('DELETE FROM featherpanel_nodes WHERE id = :id')->execute(['id' => $id]);
        }
        foreach ($this->roleIds as $roleId) {
            NodeVisibilityService::savePolicy('role', (string) $roleId, 'wings', false, []);
            NodeVisibilityService::savePolicy('role', (string) $roleId, 'web', false, []);
            Role::deleteRole($roleId);
        }
        $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        parent::tearDown();
    }

    public function testMiddlewareReadsServerIdForAllocationRoutes(): void
    {
        $middleware = new NodeVisibilityMiddleware();
        $next = static fn (Request $request): Response => new Response('passed');

        $hiddenPath = '/api/admin/servers/' . $this->hiddenServer . '/allocations/' . $this->hiddenAllocation;
        foreach ([$hiddenPath, $hiddenPath . '/primary'] as $path) {
            $request = Request::create($path, 'DELETE');
            $request->attributes->set('user', $this->actor);
            $request->attributes->set('serverId', (string) $this->hiddenServer);
            $request->attributes->set('allocationId', (string) $this->hiddenAllocation);
            $response = $middleware->handle($request, $next);
            self::assertSame(404, $response->getStatusCode(), $path);
            self::assertSame('SERVER_NOT_FOUND', $this->json($response)['error_code'] ?? null);
        }

        $visiblePath = '/api/admin/servers/' . $this->visibleServer . '/allocations/' . $this->visibleAllocation;
        $request = Request::create($visiblePath, 'DELETE');
        $request->attributes->set('user', $this->actor);
        $request->attributes->set('serverId', (string) $this->visibleServer);
        self::assertSame(200, $middleware->handle($request, $next)->getStatusCode());

        // The router decodes the path before matching, so an encoded spelling must not skip the check.
        $request = Request::create('/api/admin/%6eodes/' . $this->hiddenNode . '/setup-command', 'GET');
        $request->attributes->set('user', $this->actor);
        $request->attributes->set('id', (string) $this->hiddenNode);
        self::assertSame(404, $middleware->handle($request, $next)->getStatusCode());

        $request = Request::create('/api/admin/servers/' . $this->hiddenServer . '/allocations', 'GET');
        $request->attributes->set('user', $this->actor);
        $request->attributes->set('id', (string) $this->hiddenServer);
        self::assertSame(404, $middleware->handle($request, $next)->getStatusCode());
    }

    public function testAllocationListsOnlyContainVisibleNodes(): void
    {
        $controller = new AllocationsController();
        foreach (['index', 'getAvailable'] as $method) {
            $response = $controller->{$method}($this->request('GET', '/api/admin/allocations', null, ['limit' => '100']));
            self::assertSame(200, $response->getStatusCode());
            $ids = array_map('intval', array_column($this->json($response)['data']['allocations'], 'id'));
            self::assertContains($this->visibleAllocation, $ids, $method);
            self::assertNotContains($this->hiddenAllocation, $ids, $method);
        }

        $response = $controller->index($this->request('GET', '/api/admin/allocations', null, ['node_id' => (string) $this->hiddenNode]));
        self::assertSame(404, $response->getStatusCode());
        $response = $controller->getAvailable($this->request('GET', '/api/admin/allocations/available', null, ['node_id' => (string) $this->hiddenNode]));
        self::assertSame(404, $response->getStatusCode());
    }

    public function testAllocationActionsOnHiddenNodesAreRejected(): void
    {
        $controller = new AllocationsController();
        $id = $this->hiddenAllocation;

        self::assertSame(404, $controller->show($this->request('GET', '/x'), $id)->getStatusCode());
        self::assertSame(404, $controller->update($this->request('PATCH', '/x', ['notes' => 'x']), $id)->getStatusCode());
        self::assertSame(404, $controller->delete($this->request('DELETE', '/x'), $id)->getStatusCode());
        self::assertSame(404, $controller->assignToServer($this->request('POST', '/x', ['server_id' => $this->visibleServer]), $id)->getStatusCode());
        self::assertSame(404, $controller->unassignFromServer($this->request('POST', '/x'), $id)->getStatusCode());
        self::assertSame(404, $controller->create($this->request('PUT', '/x', ['node_id' => $this->hiddenNode, 'ip' => '10.0.0.9', 'port' => 41100]))->getStatusCode());
        self::assertSame(404, $controller->bulkUpdateAddress($this->request('PATCH', '/x', ['node_id' => $this->hiddenNode, 'from_ip' => '10.0.0.1']))->getStatusCode());
        self::assertSame(404, $controller->deleteUnused($this->request('POST', '/x', ['node_id' => $this->hiddenNode]))->getStatusCode());

        // A bulk delete that names any hidden allocation is refused as a whole.
        $response = $controller->bulkDelete($this->request('POST', '/x', ['ids' => [$this->visibleAllocation, $this->hiddenAllocation]]));
        self::assertSame(404, $response->getStatusCode());
        self::assertNotNull(Allocation::getById($this->visibleAllocation));
        self::assertNotNull(Allocation::getById($this->hiddenAllocation));

        // Assigning a visible allocation to a hidden server is refused too.
        $response = $controller->assignToServer($this->request('POST', '/x', ['server_id' => $this->hiddenServer]), $this->visibleAllocation);
        self::assertSame(404, $response->getStatusCode());
        self::assertNull(Allocation::getById($this->visibleAllocation)['server_id']);
    }

    public function testVisibleAllocationsStayManageable(): void
    {
        $controller = new AllocationsController();
        self::assertSame(200, $controller->show($this->request('GET', '/x'), $this->visibleAllocation)->getStatusCode());
        self::assertSame(200, $controller->update($this->request('PATCH', '/x', ['notes' => 'ok']), $this->visibleAllocation)->getStatusCode());
    }

    public function testDeleteUnusedWithoutNodeOnlyTouchesVisibleNodes(): void
    {
        $response = (new AllocationsController())->deleteUnused($this->request('POST', '/x', []));
        self::assertSame(200, $response->getStatusCode());
        self::assertNull(Allocation::getById($this->visibleAllocation));
        self::assertNotNull(Allocation::getById($this->hiddenAllocation));
    }

    public function testDatabaseHostsFollowTheNodeScope(): void
    {
        $visibleHost = $this->insertDatabaseHost('visible', $this->visibleNode);
        $hiddenHost = $this->insertDatabaseHost('hidden', $this->hiddenNode);
        $sharedHost = $this->insertDatabaseHost('shared', null);
        $controller = new DatabasesController();

        $response = $controller->index($this->request('GET', '/x', null, ['limit' => '100']));
        $ids = array_map('intval', array_column($this->json($response)['data']['databases'], 'id'));
        self::assertContains($visibleHost, $ids);
        self::assertContains($sharedHost, $ids);
        self::assertNotContains($hiddenHost, $ids);

        self::assertSame(404, $controller->getByNode($this->request('GET', '/x'), $this->hiddenNode)->getStatusCode());
        self::assertSame(200, $controller->getByNode($this->request('GET', '/x'), $this->visibleNode)->getStatusCode());
        self::assertSame(404, $controller->index($this->request('GET', '/x', null, ['node_id' => (string) $this->hiddenNode]))->getStatusCode());
        self::assertSame(404, $controller->show($this->request('GET', '/x'), $hiddenHost)->getStatusCode());
        self::assertSame(404, $controller->update($this->request('PATCH', '/x', ['name' => 'renamed']), $hiddenHost)->getStatusCode());
        self::assertSame(404, $controller->delete($this->request('DELETE', '/x'), $hiddenHost)->getStatusCode());
        self::assertSame(404, $controller->healthCheck($this->request('POST', '/x'), $hiddenHost)->getStatusCode());
        self::assertNotNull(DatabaseInstance::getDatabaseById($hiddenHost));

        // Shared hosts can be read but not changed, and nothing can be moved out of scope.
        self::assertSame(200, $controller->show($this->request('GET', '/x'), $sharedHost)->getStatusCode());
        self::assertSame(403, $controller->update($this->request('PATCH', '/x', ['name' => 'renamed']), $sharedHost)->getStatusCode());
        self::assertSame(403, $controller->delete($this->request('DELETE', '/x'), $sharedHost)->getStatusCode());
        self::assertSame(403, $controller->update($this->request('PATCH', '/x', ['node_id' => $this->hiddenNode]), $visibleHost)->getStatusCode());
        self::assertSame(403, $controller->update($this->request('PATCH', '/x', ['node_id' => null]), $visibleHost)->getStatusCode());
        self::assertSame(403, $controller->create($this->request('PUT', '/x', $this->hostPayload('created-shared')))->getStatusCode());
        self::assertSame(403, $controller->create($this->request('PUT', '/x', $this->hostPayload('created-hidden') + ['node_id' => $this->hiddenNode]))->getStatusCode());
    }

    public function testDatabaseHostsBoundToAHiddenWebNodeAreNotReachable(): void
    {
        NodeVisibilityService::savePolicy('role', (string) $this->roleId, 'web', true, [99992]);
        $host = $this->insertDatabaseHost('webbound', $this->visibleNode);
        $this->pdo->prepare('UPDATE featherpanel_databases SET web_node_id = 99991 WHERE id = :id')->execute(['id' => $host]);
        $controller = new DatabasesController();

        $response = $controller->getByNode($this->request('GET', '/x'), $this->visibleNode);
        $ids = array_map('intval', array_column($this->json($response)['data']['databases'], 'id'));
        self::assertNotContains($host, $ids);
        self::assertSame(404, $controller->show($this->request('GET', '/x'), $host)->getStatusCode());
        self::assertSame(404, $controller->update($this->request('PATCH', '/x', ['name' => 'renamed']), $host)->getStatusCode());
    }

    public function testWebRestrictedAdminCannotChangeSharedHosts(): void
    {
        NodeVisibilityService::savePolicy('role', (string) $this->roleId, 'wings', false, []);
        NodeVisibilityService::savePolicy('role', (string) $this->roleId, 'web', true, [99992]);
        $shared = $this->insertDatabaseHost('shared-web', null);
        $controller = new DatabasesController();

        self::assertSame(200, $controller->show($this->request('GET', '/x'), $shared)->getStatusCode());
        self::assertSame(403, $controller->update($this->request('PATCH', '/x', ['name' => 'renamed']), $shared)->getStatusCode());
        self::assertSame(403, $controller->delete($this->request('DELETE', '/x'), $shared)->getStatusCode());
    }

    public function testServerActivitiesAreFilteredByNode(): void
    {
        $this->insertActivity($this->visibleServer, $this->visibleNode);
        $this->insertActivity($this->hiddenServer, $this->hiddenNode);

        $result = ServerActivity::getActivitiesWithPagination(1, 100, '', null, null, null, null, [], [$this->visibleNode]);
        $nodes = array_unique(array_map('intval', array_column($result['data'], 'node_id')));
        self::assertContains($this->visibleNode, $nodes);
        self::assertNotContains($this->hiddenNode, $nodes);

        $result = ServerActivity::getActivitiesWithPagination(1, 100, '', null, null, null, null, [], []);
        self::assertSame([], $result['data']);
    }

    public function testInactiveCleanupRunIsRefusedForRestrictedAdmins(): void
    {
        $response = (new InactiveCleanupController())->run($this->request('POST', '/x', ['token' => 'abc']));
        self::assertSame(403, $response->getStatusCode());
        self::assertSame(404, (new InactiveCleanupController())->serverStatus($this->request('GET', '/x'), $this->hiddenServer)->getStatusCode());
        self::assertSame(404, (new InactiveCleanupController())->setExempt($this->request('PUT', '/x', ['exempt' => true]), $this->hiddenServer)->getStatusCode());
    }

    public function testMountLinksKeepHiddenNodesAndServers(): void
    {
        $mountId = Mount::createMount(['name' => 'nv-mount-' . bin2hex(random_bytes(3)), 'source' => '/srv/nv-test', 'target' => '/mnt/nv-test']);
        self::assertIsInt($mountId);
        $this->mountIds[] = $mountId;
        Mount::replaceLinksFromMount($mountId, Mount::MOUNTABLE_NODE, [$this->visibleNode, $this->hiddenNode]);
        Mount::replaceLinksFromMount($mountId, Mount::MOUNTABLE_SERVER, [$this->visibleServer, $this->hiddenServer]);

        $controller = new MountsController();
        $shown = $this->json($controller->show($this->request('GET', '/x'), $mountId))['data']['mount'];
        self::assertSame([$this->visibleNode], array_map('intval', $shown['node_ids']));
        self::assertSame([$this->visibleServer], array_map('intval', $shown['server_ids']));

        // Saving the visible part leaves the hidden links in place.
        self::assertSame(200, $controller->setNodes($this->request('PUT', '/x', ['node_ids' => [$this->visibleNode]]), $mountId)->getStatusCode());
        self::assertEqualsCanonicalizing(
            [$this->visibleNode, $this->hiddenNode],
            Mount::getMountableIds($mountId, Mount::MOUNTABLE_NODE)
        );
        // setServers() adds a permission check on top of replaceLinks(); the scope logic lives in the latter.
        $replaceLinks = new \ReflectionMethod(MountsController::class, 'replaceLinks');
        self::assertSame(200, $replaceLinks->invoke($controller, $this->request('PUT', '/x', ['server_ids' => []]), $mountId, Mount::MOUNTABLE_SERVER, 'server_ids')->getStatusCode());
        self::assertSame([$this->hiddenServer], array_map('intval', Mount::getMountableIds($mountId, Mount::MOUNTABLE_SERVER)));

        // Emptying the node links would make the mount apply to every node, including hidden ones.
        Mount::replaceLinksFromMount($mountId, Mount::MOUNTABLE_NODE, [$this->visibleNode]);
        self::assertSame(403, $controller->setNodes($this->request('PUT', '/x', ['node_ids' => []]), $mountId)->getStatusCode());
        self::assertSame([$this->visibleNode], array_map('intval', Mount::getMountableIds($mountId, Mount::MOUNTABLE_NODE)));
        Mount::replaceLinksFromMount($mountId, Mount::MOUNTABLE_NODE, [$this->visibleNode, $this->hiddenNode]);

        // Linking a hidden node or server is refused.
        self::assertSame(400, $controller->setNodes($this->request('PUT', '/x', ['node_ids' => [$this->hiddenNode]]), $mountId)->getStatusCode());
        self::assertSame(400, $replaceLinks->invoke($controller, $this->request('PUT', '/x', ['server_ids' => [$this->hiddenServer]]), $mountId, Mount::MOUNTABLE_SERVER, 'server_ids')->getStatusCode());
    }

    public function testRestrictedAdminKeepsTargetNodesOutsideTheirScope(): void
    {
        $extraNode = $this->insertNode('nv-extra-' . bin2hex(random_bytes(3)));
        $target = Role::createRole([
            'name' => 'nv_target_' . bin2hex(random_bytes(4)),
            'display_name' => 'Node visibility target role',
            'color' => '#654321',
        ]);
        self::assertIsInt($target);
        $this->roleIds[] = $target;

        try {
            // The actor sees only the visible node and one extra node.
            NodeVisibilityService::savePolicy('role', (string) $this->roleId, 'wings', true, [$this->visibleNode, $extraNode]);
            NodeVisibilityService::savePolicy('role', (string) $target, 'wings', true, [$extraNode, $this->hiddenNode]);

            $request = $this->request('PUT', '/x', ['enabled' => true, 'node_ids' => [$this->visibleNode]]);
            $response = (new NodeVisibilityController())->update($request, 'wings', 'role', (string) $target);
            self::assertSame(200, $response->getStatusCode());

            $saved = NodeVisibilityService::getPolicy('role', (string) $target, 'wings');
            self::assertTrue($saved['enabled']);
            self::assertEqualsCanonicalizing([$this->visibleNode, $this->hiddenNode], $saved['node_ids']);
            // The response does not disclose the node outside the actor's scope.
            self::assertSame([$this->visibleNode], array_map('intval', $this->json($response)['data']['policy']['node_ids']));

            // Assigning a node outside the actor's own scope is still refused.
            $request = $this->request('PUT', '/x', ['enabled' => true, 'node_ids' => [$this->hiddenNode]]);
            $response = (new NodeVisibilityController())->update($request, 'wings', 'role', (string) $target);
            self::assertSame(403, $response->getStatusCode());
        } finally {
            $this->pdo->prepare('DELETE FROM featherpanel_nodes WHERE id = :id')->execute(['id' => $extraNode]);
        }
    }

    public function testKeepOutOfScopeIdsHelper(): void
    {
        self::assertEqualsCanonicalizing(
            [$this->visibleNode, 9001],
            NodeVisibilityService::keepOutOfScopeIds($this->actor, 'wings', [9001, $this->visibleNode], [$this->visibleNode])
        );
        NodeVisibilityService::savePolicy('role', (string) $this->roleId, 'wings', false, []);
        self::assertSame([5], NodeVisibilityService::keepOutOfScopeIds($this->actor, 'wings', [9001], [5]));
        self::assertTrue(NodeVisibilityService::canManageScoped($this->actor, 'wings', null));
    }

    public function testScopedHelpersTreatSharedResourcesAsReadOnly(): void
    {
        self::assertTrue(NodeVisibilityService::canViewScoped($this->actor, 'wings', null));
        self::assertTrue(NodeVisibilityService::canViewScoped($this->actor, 'wings', $this->visibleNode));
        self::assertFalse(NodeVisibilityService::canViewScoped($this->actor, 'wings', $this->hiddenNode));
        self::assertFalse(NodeVisibilityService::canManageScoped($this->actor, 'wings', null));
        self::assertTrue(NodeVisibilityService::canManageScoped($this->actor, 'wings', $this->visibleNode));
        self::assertFalse(NodeVisibilityService::canManageScoped($this->actor, 'wings', $this->hiddenNode));
    }

    /**
     * @param array<string, mixed>|null $body
     * @param array<string, string> $query
     */
    private function request(string $method, string $uri, ?array $body = null, array $query = []): Request
    {
        $request = Request::create($uri, $method, $query, [], [], [], $body === null ? null : (string) json_encode($body));
        $request->attributes->set('user', $this->actor);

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

    private function insertNode(string $name): int
    {
        $stmt = $this->pdo->prepare('INSERT INTO featherpanel_nodes (uuid, name, location_id, fqdn, daemon_token_id, daemon_token) VALUES (:uuid, :name, 1, :fqdn, :tid, :token)');
        $stmt->execute(['uuid' => $this->uuid(), 'name' => $name, 'fqdn' => $name . '.test', 'tid' => bin2hex(random_bytes(8)), 'token' => 'token']);

        return (int) $this->pdo->lastInsertId();
    }

    private function insertAllocation(int $nodeId, int $port): int
    {
        $stmt = $this->pdo->prepare('INSERT INTO featherpanel_allocations (node_id, ip, port) VALUES (:node, :ip, :port)');
        $stmt->execute(['node' => $nodeId, 'ip' => '10.20.30.40', 'port' => $port]);

        return (int) $this->pdo->lastInsertId();
    }

    private function insertServer(int $nodeId): int
    {
        $uuid = $this->uuid();
        $stmt = $this->pdo->prepare('INSERT INTO featherpanel_servers (uuid, uuidShort, node_id, name, owner_id, memory, swap, disk, io, cpu, allocation_id, realms_id, spell_id, startup, image) VALUES (:uuid, :short, :node, :name, 1, 512, 0, 1024, 500, 100, :alloc, 1, 1, :startup, :image)');
        $stmt->execute(['uuid' => $uuid, 'short' => substr($uuid, 0, 8), 'node' => $nodeId, 'alloc' => random_int(1000000, 2000000000), 'name' => 'nv-server-' . substr($uuid, 0, 6), 'startup' => 'run', 'image' => 'image:latest']);

        return (int) $this->pdo->lastInsertId();
    }

    private function insertActivity(int $serverId, int $nodeId): void
    {
        $stmt = $this->pdo->prepare('INSERT INTO featherpanel_server_activities (server_id, node_id, event) VALUES (:server, :node, :event)');
        $stmt->execute(['server' => $serverId, 'node' => $nodeId, 'event' => 'nv:test']);
    }

    /**
     * @return array<string, mixed>
     */
    private function hostPayload(string $name): array
    {
        return [
            'name' => $name . '-' . bin2hex(random_bytes(3)),
            'database_type' => 'mysql',
            'database_port' => 3306,
            'database_username' => 'user',
            'database_password' => 'secret',
            'database_host' => '127.0.0.1',
        ];
    }

    private function insertDatabaseHost(string $name, ?int $nodeId): int
    {
        $payload = $this->hostPayload($name);
        if ($nodeId !== null) {
            $payload['node_id'] = $nodeId;
        }
        $id = DatabaseInstance::createDatabase($payload);
        self::assertIsInt($id);
        $this->databaseIds[] = $id;

        return $id;
    }
}
