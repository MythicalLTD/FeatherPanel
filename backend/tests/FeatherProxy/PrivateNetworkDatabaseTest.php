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

namespace App\Tests\FeatherProxy;

use App\App;
use App\Chat\Database;
use App\TeamPermissions;
use App\Chat\NodeMeshKey;
use App\Chat\PrivateNetwork;
use PHPUnit\Framework\TestCase;
use App\Chat\PrivateNetworkProxy;
use App\Services\FeatherProxy\Ipam;
use App\Services\FeatherProxy\NetworkAccess;
use Symfony\Component\HttpFoundation\Request;
use App\Services\FeatherProxy\FeatherProxyService;
use App\Controllers\Wings\FeatherProxy\WingsFeatherProxyController;

/**
 * Private networks against the real schema: addressing, transfers, the push to agents, the pull
 * endpoint agents use, spell configuration membership and team access.
 */
class PrivateNetworkDatabaseTest extends TestCase
{
    private \PDO $pdo;

    private string $suffix;

    private int $realmId;

    private int $spellId;

    /** @var list<int> */
    private array $nodeIds = [];

    /** @var list<int> */
    private array $serverIds = [];

    /** @var list<int> */
    private array $userIds = [];

    /** @var list<int> */
    private array $networkIds = [];

    /** @var list<int> */
    private array $teamIds = [];

    /** @var list<array{node: array<string, mixed>, method: string, path: string, body: array<string, mixed>|null}> */
    private array $calls = [];

    /** @var array<int, string> node id => error to throw */
    private array $failures = [];

    protected function setUp(): void
    {
        parent::setUp();
        App::getInstance(false, true, true);
        $this->pdo = Database::getPdoConnection();
        $this->suffix = bin2hex(random_bytes(4));
        $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        $this->pdo->prepare('INSERT INTO featherpanel_realms (name) VALUES (:name)')->execute(['name' => 'fp-realm-' . $this->suffix]);
        $this->realmId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO featherpanel_spells (uuid, realm_id, author, name) VALUES (:uuid, :realm, :author, :name)')
            ->execute(['uuid' => $this->uuid(), 'realm' => $this->realmId, 'author' => 'test@example.com', 'name' => 'Paper ' . $this->suffix]);
        $this->spellId = (int) $this->pdo->lastInsertId();

        $this->calls = [];
        $this->failures = [];
        FeatherProxyService::setTransport(function (array $node, string $method, string $path, ?array $body): array {
            $this->calls[] = ['node' => $node, 'method' => $method, 'path' => $path, 'body' => $body];
            if (isset($this->failures[(int) $node['id']])) {
                throw new \RuntimeException($this->failures[(int) $node['id']]);
            }

            return $path === '/system' ? ['public_key' => $this->wgKey(), 'version' => '0.1.0', 'revision' => 0] : ['revision' => $body['revision'] ?? 0];
        });
    }

    protected function tearDown(): void
    {
        FeatherProxyService::setTransport(null);
        foreach ($this->networkIds as $id) {
            $this->pdo->prepare('DELETE FROM featherpanel_private_network_proxies WHERE network_id = :id')->execute(['id' => $id]);
            $this->pdo->prepare('DELETE FROM featherpanel_private_network_servers WHERE network_id = :id')->execute(['id' => $id]);
            $this->pdo->prepare('DELETE FROM featherpanel_private_network_slices WHERE network_id = :id')->execute(['id' => $id]);
            $this->pdo->prepare('DELETE FROM featherpanel_private_networks WHERE id = :id')->execute(['id' => $id]);
        }
        foreach ($this->teamIds as $id) {
            $this->pdo->prepare('DELETE FROM featherpanel_team_servers WHERE team_id = :id')->execute(['id' => $id]);
            $this->pdo->prepare('DELETE FROM featherpanel_team_members WHERE team_id = :id')->execute(['id' => $id]);
            $this->pdo->prepare('DELETE FROM featherpanel_team_roles WHERE team_id = :id')->execute(['id' => $id]);
            $this->pdo->prepare('DELETE FROM featherpanel_teams WHERE id = :id')->execute(['id' => $id]);
        }
        foreach ($this->serverIds as $id) {
            $this->pdo->prepare('DELETE FROM featherpanel_servers WHERE id = :id')->execute(['id' => $id]);
        }
        foreach ($this->nodeIds as $id) {
            $this->pdo->prepare('DELETE FROM featherpanel_node_mesh_keys WHERE node_id = :id')->execute(['id' => $id]);
            $this->pdo->prepare('DELETE FROM featherpanel_nodes WHERE id = :id')->execute(['id' => $id]);
        }
        foreach ($this->userIds as $id) {
            $this->pdo->prepare('DELETE FROM featherpanel_users WHERE id = :id')->execute(['id' => $id]);
        }
        $this->pdo->prepare('DELETE FROM featherpanel_spells WHERE id = :id')->execute(['id' => $this->spellId]);
        $this->pdo->prepare('DELETE FROM featherpanel_realms WHERE id = :id')->execute(['id' => $this->realmId]);
        $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        parent::tearDown();
    }

    public function testMembersGetAnAddressFromTheirNodesSlice(): void
    {
        $nodeA = $this->insertNode('a');
        $nodeB = $this->insertNode('b');
        $network = $this->createNetwork('10.70.0.0/20', 24);
        $s1 = $this->server($this->insertServer($nodeA));
        $s2 = $this->server($this->insertServer($nodeA));
        $s3 = $this->server($this->insertServer($nodeB));

        [$m1, $e1] = PrivateNetwork::attach($network, $s1, 'lobby');
        [$m2] = PrivateNetwork::attach($network, $s2, null);
        [$m3] = PrivateNetwork::attach($network, $s3, 'db');
        $this->assertNull($e1);
        $this->assertSame('10.70.0.2', $m1['ip']);
        $this->assertSame('10.70.0.3', $m2['ip']);
        $this->assertSame('10.70.1.2', $m3['ip']);
        $this->assertSame([$nodeA => '10.70.0.0/24', $nodeB => '10.70.1.0/24'], PrivateNetwork::getSlices($network['id']));

        [$dup, $dupError] = PrivateNetwork::attach($network, $s2, 'lobby');
        $this->assertNull($dup);
        $this->assertNotNull($dupError, 'an alias is unique inside a network');

        // Attaching again keeps the address and only changes the alias.
        [$again] = PrivateNetwork::attach($network, $s2, 'backend');
        $this->assertSame('10.70.0.3', $again['ip']);
        $this->assertSame('backend', $again['alias']);

        // The node's slice is freed when its last member leaves.
        PrivateNetwork::detach($network['id'], (int) $s3['id']);
        $this->assertSame([$nodeA => '10.70.0.0/24'], PrivateNetwork::getSlices($network['id']));
        $this->assertSame(1, PrivateNetwork::countForServer((int) $s1['id']));
        $this->assertSame(0, PrivateNetwork::countForServer((int) $s3['id']));
    }

    public function testFullSliceAndFullSubnetAreReported(): void
    {
        $nodeA = $this->insertNode('a');
        $nodeB = $this->insertNode('b');
        $nodeC = $this->insertNode('c');
        // /28 split into two /29 slices: 5 members per node, 2 nodes.
        $network = $this->createNetwork('10.71.0.0/28', 29);
        for ($i = 0; $i < 5; ++$i) {
            [$row, $error] = PrivateNetwork::attach($network, $this->server($this->insertServer($nodeA)), null);
            $this->assertNull($error);
        }
        [$row, $error] = PrivateNetwork::attach($network, $this->server($this->insertServer($nodeA)), null);
        $this->assertNull($row);
        $this->assertSame('The network has no free address left on this node', $error);

        [, $error] = PrivateNetwork::attach($network, $this->server($this->insertServer($nodeB)), null);
        $this->assertNull($error);
        [$row, $error] = PrivateNetwork::attach($network, $this->server($this->insertServer($nodeC)), null);
        $this->assertNull($row);
        $this->assertSame('The network has no room left for another node', $error);
    }

    public function testReconcileMovesTransferredServersToTheirNewNode(): void
    {
        $nodeA = $this->insertNode('a');
        $nodeB = $this->insertNode('b');
        $network = $this->createNetwork('10.72.0.0/20', 24);
        $serverId = $this->insertServer($nodeA);
        [$before] = PrivateNetwork::attach($network, $this->server($serverId), 'mc', false, $this->userIds[0] ?? null);
        $this->assertSame('10.72.0.2', $before['ip']);

        $this->pdo->prepare('UPDATE featherpanel_servers SET node_id = :n WHERE id = :id')->execute(['n' => $nodeB, 'id' => $serverId]);
        $this->assertSame(1, PrivateNetwork::reconcile($network));

        $after = PrivateNetwork::getMembership($network['id'], $serverId);
        $this->assertSame('mc', $after['alias']);
        $slices = PrivateNetwork::getSlices($network['id']);
        $this->assertSame([$nodeB], array_keys($slices), 'the old node no longer holds a slice');
        $this->assertTrue(Ipam::contains($slices[$nodeB], $after['ip']));
        $this->assertFalse(Ipam::isReserved($slices[$nodeB], $after['ip']));
        $this->assertSame(0, PrivateNetwork::reconcile($network), 'a second pass changes nothing');
    }

    public function testPushSendsOneDocumentToEveryActiveNode(): void
    {
        $nodeA = $this->insertNode('a');
        $nodeB = $this->insertNode('b');
        $nodeOff = $this->insertNode('off');
        NodeMeshKey::upsert($nodeA, ['enabled' => true, 'public_key' => $this->wgKey(), 'endpoint' => '203.0.113.1:51830', 'relay' => true]);
        NodeMeshKey::upsert($nodeB, ['enabled' => true, 'public_key' => $this->wgKey(), 'via_node_id' => $nodeA, 'keepalive' => 25]);
        NodeMeshKey::upsert($nodeOff, ['enabled' => false, 'public_key' => $this->wgKey()]);
        $network = $this->createNetwork('10.73.0.0/20', 24, ['policy' => 'deny', 'rules' => [['from' => 'proxy', 'to' => '*', 'protocol' => 'tcp', 'ports' => '25565']]]);
        $s1 = $this->insertServer($nodeA);
        $s2 = $this->insertServer($nodeB);
        PrivateNetwork::attach($network, $this->server($s1), 'proxy');
        PrivateNetwork::attach($network, $this->server($s2), 'lobby');
        $proxyId = PrivateNetworkProxy::create(['node_id' => $nodeA, 'protocol' => 'tcp', 'listen_ip' => '0.0.0.0', 'listen_port' => 25565, 'network_id' => $network['id'], 'server_id' => $s2, 'target_port' => 25565, 'proxy_protocol' => true]);
        $this->assertNotFalse($proxyId);

        $this->failures[$nodeB] = 'connection refused';
        $before = FeatherProxyService::revision();
        $results = $this->pushOnlyOurNodes();
        $revision = FeatherProxyService::revision();
        $this->assertGreaterThan($before, $revision);

        $this->assertTrue($results[$nodeA]['ok']);
        $this->assertFalse($results[$nodeB]['ok']);
        $this->assertArrayNotHasKey($nodeOff, $results);
        $this->assertSame($revision, NodeMeshKey::getByNodeId($nodeA)['applied_revision']);
        $this->assertSame('connection refused', NodeMeshKey::getByNodeId($nodeB)['last_error']);

        $put = array_values(array_filter($this->calls, static fn ($c) => $c['method'] === 'PUT'));
        $this->assertCount(2, $put);
        $this->assertSame('/topology', $put[0]['path']);
        $doc = $put[0]['body'];
        $this->assertSame($revision, $doc['revision']);
        $peerIds = array_column($doc['peers'], 'id');
        $nodeAUuid = $this->nodeUuid($nodeA);
        $this->assertContains($nodeAUuid, $peerIds);
        $this->assertContains($this->nodeUuid($nodeB), $peerIds);
        $this->assertNotContains($this->nodeUuid($nodeOff), $peerIds);
        $ours = array_values(array_filter($doc['networks'], static fn ($n) => $n['subnet'] === '10.73.0.0/20'));
        $this->assertCount(1, $ours);
        $this->assertSame('deny', $ours[0]['policy']);
        $this->assertCount(2, $ours[0]['members']);
        $proxies = array_values(array_filter($doc['proxies'], static fn ($p) => $p['id'] === 'proxy-' . $proxyId));
        $this->assertSame([['id' => 'proxy-' . $proxyId, 'node_id' => $nodeAUuid, 'protocol' => 'tcp', 'listen' => '0.0.0.0:25565', 'target' => '10.73.1.2:25565', 'proxy_protocol' => true]], $proxies);

        // A newer document already on the node (409) is not an error.
        $this->failures[$nodeB] = 'Wings returned 409: revision is older than applied';
        $results = $this->pushOnlyOurNodes();
        $this->assertTrue($results[$nodeB]['ok']);
        $this->assertNull(NodeMeshKey::getByNodeId($nodeB)['last_error']);

        // The JSON is what the Go agent expects: slices is an object.
        $this->assertMatchesRegularExpression('/"slices":\{"[0-9a-f-]{36}":"10\.73\.[01]\.0\\\\\/24",/', (string) json_encode($doc));
        file_put_contents(sys_get_temp_dir() . '/featherproxy-topology.json', (string) json_encode($doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    public function testRefreshNodeStoresTheAgentKey(): void
    {
        $node = $this->insertNode('a');
        $result = FeatherProxyService::refreshNode($this->nodeRow($node));
        $this->assertTrue($result['ok']);
        $this->assertTrue($result['key_changed']);
        $key = NodeMeshKey::getByNodeId($node);
        $this->assertTrue(Ipam::isWireGuardKey($key['public_key']));
        $this->assertSame('0.1.0', $key['agent_version']);
        $this->assertSame(Ipam::meshIpForNode($node), $key['mesh_ip']);

        $this->failures[$node] = 'agent offline';
        $result = FeatherProxyService::refreshNode($this->nodeRow($node));
        $this->assertFalse($result['ok']);
        $this->assertSame('agent offline', NodeMeshKey::getByNodeId($node)['last_error']);
    }

    public function testAgentPullRegistersItsKeyAndAnswersNotModified(): void
    {
        $node = $this->insertNode('a');
        $controller = new WingsFeatherProxyController();
        $row = $this->nodeRow($node);

        $response = $controller->topology($this->agentRequest($row, []));
        $this->assertSame(404, $response->getStatusCode(), 'nothing is served before an admin enables the node');

        NodeMeshKey::upsert($node, ['enabled' => true]);
        $response = $controller->topology($this->agentRequest($row, ['node' => $this->uuid()]));
        $this->assertSame(400, $response->getStatusCode(), 'a node may not pull for another node');

        $key = $this->wgKey();
        $response = $controller->topology($this->agentRequest($row, ['node' => $row['uuid']], $key));
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($key, NodeMeshKey::getByNodeId($node)['public_key']);
        $body = json_decode((string) $response->getContent(), true);
        $doc = $body['data'] ?? $body;
        $revision = (int) $doc['revision'];
        $this->assertGreaterThan(0, $revision);
        $this->assertContains($row['uuid'], array_column($doc['peers'], 'id'));

        $response = $controller->topology($this->agentRequest($row, ['node' => $row['uuid'], 'revision' => (string) $revision], $key));
        $this->assertSame(304, $response->getStatusCode());
        $this->assertSame($revision, NodeMeshKey::getByNodeId($node)['applied_revision']);

        $response = $controller->topology(new Request());
        $this->assertSame(403, $response->getStatusCode());
    }

    public function testSpellConfigurationsJoinAndLeaveAutomatically(): void
    {
        $node = $this->insertNode('a');
        $network = $this->createNetwork('10.74.0.0/20', 24, ['spell_configuration_ids' => [9001], 'auto_alias' => '{spell}-{short}']);
        $serverId = $this->insertServer($node);
        $server = $this->server($serverId);
        $configs = [['id' => 9001, 'enabled' => true, 'spell_ids' => [$this->spellId]]];

        $this->assertTrue(FeatherProxyService::syncAutomatic($server, ['id' => $node, 'location_id' => 1], [$network], $configs));
        $membership = PrivateNetwork::getMembership($network['id'], $serverId);
        $this->assertTrue($membership['automatic']);
        $this->assertSame('paper-' . $this->suffix . '-' . strtolower($server['uuidShort']), $membership['alias']);
        $this->assertFalse(FeatherProxyService::syncAutomatic($server, ['id' => $node, 'location_id' => 1], [$network], $configs), 'nothing changes on a second run');

        // The rule no longer matches: the automatic member leaves.
        $configs[0]['spell_ids'] = [$this->spellId + 1];
        $this->assertTrue(FeatherProxyService::syncAutomatic($server, ['id' => $node, 'location_id' => 1], [$network], $configs));
        $this->assertNull(PrivateNetwork::getMembership($network['id'], $serverId));

        // A member added by hand stays even when no rule matches.
        PrivateNetwork::attach($network, $server, 'manual');
        $this->assertFalse(FeatherProxyService::syncAutomatic($server, ['id' => $node, 'location_id' => 1], [$network], $configs));
        $this->assertNotNull(PrivateNetwork::getMembership($network['id'], $serverId));
    }

    public function testAccessForOwnersTeamsAndJoinableNetworks(): void
    {
        $owner = $this->insertUser('owner');
        $manager = $this->insertUser('manager');
        $viewer = $this->insertUser('viewer');
        $stranger = $this->insertUser('stranger');
        $node = $this->insertNode('a');

        $teamId = $this->insertTeam($owner);
        $this->pdo->prepare('INSERT INTO featherpanel_team_members (team_id, user_id, custom_permissions, status) VALUES (:t, :u, :p, \'active\')')
            ->execute(['t' => $teamId, 'u' => $manager, 'p' => json_encode([TeamPermissions::NETWORKS_MANAGE])]);
        $this->pdo->prepare('INSERT INTO featherpanel_team_members (team_id, user_id, custom_permissions, status) VALUES (:t, :u, :p, \'active\')')
            ->execute(['t' => $teamId, 'u' => $viewer, 'p' => json_encode([])]);

        $personal = $this->createNetwork('10.75.0.0/20', 24, ['owner_id' => $owner]);
        $team = $this->createNetwork('10.75.16.0/20', 24, ['team_id' => $teamId]);
        $joinable = $this->createNetwork('10.75.32.0/20', 24, ['user_joinable' => true]);
        $closed = $this->createNetwork('10.75.48.0/20', 24);

        $this->assertTrue(NetworkAccess::canManage($owner, $personal));
        $this->assertFalse(NetworkAccess::canManage($stranger, $personal));
        $this->assertTrue(NetworkAccess::canManage($owner, $team), 'the team owner holds every team permission');
        $this->assertTrue(NetworkAccess::canManage($manager, $team));
        $this->assertFalse(NetworkAccess::canManage($viewer, $team));
        $this->assertFalse(NetworkAccess::canManage($owner, $joinable), 'admin networks are managed in the admin area');

        $teamServer = $this->server($this->insertServer($node, $owner));
        $otherServer = $this->server($this->insertServer($node, $manager));
        $this->pdo->prepare('INSERT INTO featherpanel_team_servers (team_id, server_id) VALUES (:t, :s)')->execute(['t' => $teamId, 's' => $teamServer['id']]);

        $this->assertTrue(NetworkAccess::canAttach($manager, $team, $teamServer));
        $this->assertFalse(NetworkAccess::canAttach($manager, $team, $otherServer), 'only servers shared with the team');
        $this->assertTrue(NetworkAccess::canAttach($stranger, $joinable, $otherServer));
        $this->assertFalse(NetworkAccess::canAttach($stranger, $closed, $otherServer));

        $available = array_column(NetworkAccess::availableForServer($manager, $teamServer), 'id');
        $this->assertContains($team['id'], $available);
        $this->assertContains($joinable['id'], $available);
        $this->assertNotContains($personal['id'], $available);
        $this->assertNotContains($closed['id'], $available);
    }

    public function testValidation(): void
    {
        [$data, $error] = PrivateNetwork::validate(['name' => 'My Lobby', 'subnet' => '10.80.1.1/20', 'rules' => [['from' => 'proxy', 'to' => '*', 'protocol' => 'TCP', 'ports' => '25565-25570']]]);
        $this->assertNull($error);
        $this->assertSame('my-lobby', $data['slug']);
        $this->assertSame('10.80.0.0/20', $data['subnet']);
        $this->assertSame([['from' => 'proxy', 'to' => '*', 'protocol' => 'tcp', 'ports' => '25565-25570']], $data['rules']);

        foreach ([
            ['name' => ''],
            ['name' => 'x', 'slug' => 'internal'],
            ['name' => 'x', 'policy' => 'maybe'],
            ['name' => 'x', 'rules' => [['ports' => '70000']]],
            ['name' => 'x', 'rules' => [['ports' => '30-20']]],
            ['name' => 'x', 'rules' => [['protocol' => 'icmp']]],
            ['name' => 'x', 'rules' => [['from' => 'Not A Label']]],
            ['name' => 'x', 'auto_alias' => 'UPPER'],
            ['name' => 'x', 'spell_configuration_ids' => ['a']],
        ] as $input) {
            [, $error] = PrivateNetwork::validate($input);
            $this->assertNotNull($error, json_encode($input));
        }

        [, $error] = PrivateNetworkProxy::validate(['node_id' => 1, 'protocol' => 'tcp', 'listen_port' => 0, 'network_id' => 1, 'server_id' => 1, 'target_port' => 1]);
        $this->assertNotNull($error);
    }

    /**
     * Push, keeping only the results for this test's nodes (other rows may exist in a shared DB).
     *
     * @return array<int, array{node_id: int, ok: bool, error: string|null}>
     */
    private function pushOnlyOurNodes(): array
    {
        $this->calls = [];

        return array_intersect_key(FeatherProxyService::push(), array_flip($this->nodeIds));
    }

    /**
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed>
     */
    private function createNetwork(string $subnet, int $slicePrefix, array $extra = []): array
    {
        $name = 'net-' . bin2hex(random_bytes(3));
        $id = PrivateNetwork::create(array_merge(['slug' => $name, 'name' => $name, 'subnet' => $subnet, 'slice_prefix' => $slicePrefix], $extra));
        $this->assertNotFalse($id);
        $this->networkIds[] = $id;
        $network = PrivateNetwork::getById($id);
        $this->assertNotNull($network);

        return $network;
    }

    private function insertNode(string $name): int
    {
        $stmt = $this->pdo->prepare('INSERT INTO featherpanel_nodes (uuid, name, location_id, fqdn, daemonListen, daemon_token_id, daemon_token) VALUES (:uuid, :name, 1, :fqdn, 1, :tid, :token)');
        $stmt->execute(['uuid' => $this->uuid(), 'name' => 'fp-' . $name . '-' . $this->suffix, 'fqdn' => '127.0.0.1', 'tid' => bin2hex(random_bytes(8)), 'token' => 'token']);
        $id = (int) $this->pdo->lastInsertId();
        $this->nodeIds[] = $id;

        return $id;
    }

    /** @return array<string, mixed> */
    private function nodeRow(int $id): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM featherpanel_nodes WHERE id = :id');
        $stmt->execute(['id' => $id]);

        return $stmt->fetch(\PDO::FETCH_ASSOC);
    }

    private function nodeUuid(int $id): string
    {
        return (string) $this->nodeRow($id)['uuid'];
    }

    private function insertServer(int $nodeId, ?int $ownerId = null): int
    {
        $uuid = $this->uuid();
        $stmt = $this->pdo->prepare('INSERT INTO featherpanel_servers (uuid, uuidShort, node_id, name, owner_id, memory, swap, disk, io, cpu, allocation_id, realms_id, spell_id, startup, image) VALUES (:uuid, :short, :node, :name, :owner, 512, 0, 1024, 500, 100, :alloc, :realm, :spell, :startup, :image)');
        $stmt->execute([
            'uuid' => $uuid,
            'short' => substr(str_replace('-', '', $uuid), 0, 8),
            'node' => $nodeId,
            'name' => 'fp-server-' . substr($uuid, 0, 6),
            'owner' => $ownerId ?? 0,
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

    /** @return array<string, mixed> */
    private function server(int $id): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM featherpanel_servers WHERE id = :id');
        $stmt->execute(['id' => $id]);

        return $stmt->fetch(\PDO::FETCH_ASSOC);
    }

    private function insertUser(string $name): int
    {
        $this->pdo->prepare('INSERT INTO featherpanel_users (username, first_name, last_name, email, password, remember_token, uuid, role_id) VALUES (:username, :first, :last, :email, :password, :token, :uuid, 1)')
            ->execute([
                'username' => 'fp' . $name . $this->suffix,
                'first' => 'Fp',
                'last' => 'Test',
                'email' => 'fp' . $name . $this->suffix . '@example.com',
                'password' => 'x',
                'token' => bin2hex(random_bytes(16)),
                'uuid' => $this->uuid(),
            ]);
        $id = (int) $this->pdo->lastInsertId();
        $this->userIds[] = $id;

        return $id;
    }

    private function insertTeam(int $ownerId): int
    {
        $this->pdo->prepare('INSERT INTO featherpanel_teams (uuid, name, owner_id) VALUES (:uuid, :name, :owner)')
            ->execute(['uuid' => $this->uuid(), 'name' => 'fp-team-' . $this->suffix, 'owner' => $ownerId]);
        $id = (int) $this->pdo->lastInsertId();
        $this->teamIds[] = $id;

        return $id;
    }

    /** @param array<string, string> $query */
    private function agentRequest(array $node, array $query, ?string $publicKey = null): Request
    {
        $request = new Request($query);
        $request->attributes->set('wings_node', $node);
        if ($publicKey !== null) {
            $request->headers->set('X-FeatherProxy-Public-Key', $publicKey);
        }

        return $request;
    }

    private function wgKey(): string
    {
        return base64_encode(random_bytes(32));
    }

    private function uuid(): string
    {
        $data = random_bytes(16);
        $data[6] = chr((ord($data[6]) & 0x0F) | 0x40);
        $data[8] = chr((ord($data[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }
}
