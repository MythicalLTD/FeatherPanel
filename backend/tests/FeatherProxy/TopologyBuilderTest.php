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

use PHPUnit\Framework\TestCase;
use App\Services\FeatherProxy\TopologyBuilder;

class TopologyBuilderTest extends TestCase
{
    /** @var array<int, string> */
    private array $keys = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([1, 2, 3, 4] as $id) {
            $this->keys[$id] = base64_encode(random_bytes(32));
        }
    }

    public function testPeersKeepOnlyEnabledNodesWithAKey(): void
    {
        $doc = TopologyBuilder::build(7, [
            $this->key(1, ['endpoint' => '203.0.113.1:51830', 'relay' => true]),
            $this->key(2, ['via_node_id' => 1, 'keepalive' => 25]),
            $this->key(3, ['enabled' => false]),
            $this->key(4, ['public_key' => null]),
        ], []);

        $this->assertSame(7, $doc['revision']);
        $this->assertSame('100.96.0.0/16', $doc['mesh']['subnet']);
        $this->assertCount(2, $doc['peers']);
        [$relay, $behindNat] = $doc['peers'];
        $this->assertSame(['id' => 'node-1', 'public_key' => $this->keys[1], 'mesh_ip' => '100.96.0.1', 'endpoint' => '203.0.113.1:51830', 'relay' => true], $relay);
        $this->assertSame(['id' => 'node-2', 'public_key' => $this->keys[2], 'mesh_ip' => '100.96.0.2', 'via' => 'node-1', 'keepalive' => 25], $behindNat);
        $this->assertSame([], $doc['networks']);
        $this->assertSame([], $doc['proxies']);
    }

    public function testViaIsDroppedWhenTheRelayIsNotUsable(): void
    {
        $doc = TopologyBuilder::build(1, [
            $this->key(1, ['endpoint' => '203.0.113.1:51830']),
            $this->key(2, ['via_node_id' => 1]),
            $this->key(3, ['via_node_id' => 3]),
            $this->key(4, ['via_node_id' => 99]),
        ], []);

        foreach ($doc['peers'] as $peer) {
            $this->assertArrayNotHasKey('via', $peer, $peer['id']);
        }
    }

    public function testNetworksKeepValidMembersAndTheirSlices(): void
    {
        $network = [
            'id' => 5, 'slug' => 'lobby', 'name' => 'Lobby', 'subnet' => '10.64.0.0/20', 'policy' => 'deny',
            'rules' => [['from' => 'proxy', 'to' => '*', 'protocol' => 'tcp', 'ports' => '25565'], ['from' => '*', 'to' => 'db', 'protocol' => 'any', 'ports' => '']],
        ];
        $doc = TopologyBuilder::build(3, [$this->key(1), $this->key(2), $this->key(3, ['enabled' => false])], [[
            'network' => $network,
            'slices' => [1 => '10.64.0.0/24', 2 => '10.64.1.0/24', 3 => '10.64.2.0/24'],
            'members' => [
                $this->member(10, 1, '10.64.0.2', 'proxy'),
                $this->member(11, 2, '10.64.1.2', null),
                $this->member(12, 2, '10.64.0.9', 'wrong-slice'),
                $this->member(13, 2, '10.64.1.1', 'gateway'),
                $this->member(14, 3, '10.64.2.2', 'disabled-node'),
            ],
        ]], [
            ['id' => 1, 'node_id' => 1, 'network_id' => 5, 'server_id' => 11, 'protocol' => 'tcp', 'listen_ip' => '0.0.0.0', 'listen_port' => 25565, 'target_port' => 25577, 'proxy_protocol' => true],
            ['id' => 2, 'node_id' => 1, 'network_id' => 5, 'server_id' => 12, 'protocol' => 'udp', 'listen_ip' => '0.0.0.0', 'listen_port' => 19132, 'target_port' => 19132, 'proxy_protocol' => false],
            ['id' => 3, 'node_id' => 3, 'network_id' => 5, 'server_id' => 10, 'protocol' => 'tcp', 'listen_ip' => '0.0.0.0', 'listen_port' => 80, 'target_port' => 80, 'proxy_protocol' => false],
        ]);

        $this->assertCount(1, $doc['networks']);
        $net = $doc['networks'][0];
        $this->assertSame('lobby', $net['id']);
        $this->assertSame('deny', $net['policy']);
        $this->assertEquals((object) ['node-1' => '10.64.0.0/24', 'node-2' => '10.64.1.0/24'], $net['slices']);
        $this->assertSame([
            ['server_uuid' => 'server-10', 'node_id' => 'node-1', 'ip' => '10.64.0.2', 'alias' => 'proxy'],
            ['server_uuid' => 'server-11', 'node_id' => 'node-2', 'ip' => '10.64.1.2'],
        ], $net['members']);
        $this->assertSame([
            ['from' => 'proxy', 'to' => '*', 'protocol' => 'tcp', 'ports' => '25565'],
            ['from' => '*', 'to' => 'db', 'protocol' => 'any'],
        ], $net['rules']);

        // Only the proxy whose node and target are both in the mesh survives.
        $this->assertSame([[
            'id' => 'proxy-1', 'node_id' => 'node-1', 'protocol' => 'tcp', 'listen' => '0.0.0.0:25565', 'target' => '10.64.1.2:25577', 'proxy_protocol' => true,
        ]], $doc['proxies']);

        // Slices encode as a JSON object even when empty, as the agent expects.
        $this->assertStringContainsString('"slices":{"node-1":"10.64.0.0\/24","node-2":"10.64.1.0\/24"}', (string) json_encode($doc));
    }

    public function testNetworkWithoutUsableMembersIsLeftOut(): void
    {
        $doc = TopologyBuilder::build(1, [$this->key(1)], [[
            'network' => ['id' => 1, 'slug' => 'empty', 'name' => 'Empty', 'subnet' => '10.64.0.0/20', 'policy' => 'allow', 'rules' => []],
            'slices' => [],
            'members' => [],
        ]]);
        $this->assertSame([], $doc['networks']);
    }

    /** @param array<string, mixed> $overrides */
    private function key(int $nodeId, array $overrides = []): array
    {
        return array_merge([
            'node_id' => $nodeId,
            'node_uuid' => 'node-' . $nodeId,
            'enabled' => true,
            'public_key' => $this->keys[$nodeId],
            'mesh_ip' => '100.96.0.' . $nodeId,
            'endpoint' => null,
            'relay' => false,
            'via_node_id' => null,
            'keepalive' => 0,
        ], $overrides);
    }

    private function member(int $serverId, int $nodeId, string $ip, ?string $alias): array
    {
        return ['server_id' => $serverId, 'server_uuid' => 'server-' . $serverId, 'node_id' => $nodeId, 'ip' => $ip, 'alias' => $alias];
    }
}
