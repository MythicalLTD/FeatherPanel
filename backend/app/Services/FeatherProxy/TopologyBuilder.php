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

namespace App\Services\FeatherProxy;

/**
 * Builds the topology document FeatherProxy agents apply. It only works on the data it is given,
 * so it can be tested without a database.
 *
 * Every node gets the same document: the list of peers (every node in the mesh), the networks
 * that have at least one member on a node of the mesh, with the slice of each node and the
 * members, and the L4 proxies (each agent only opens the ones carrying its own node id).
 */
final class TopologyBuilder
{
    /**
     * @param list<array<string, mixed>> $meshKeys active node mesh keys (NodeMeshKey::active())
     * @param list<array{network: array<string, mixed>, slices: array<int, string>, members: list<array<string, mixed>>}> $networks
     * @param list<array<string, mixed>> $proxies PrivateNetworkProxy::all()
     *
     * @return array<string, mixed>
     */
    public static function build(int $revision, array $meshKeys, array $networks, array $proxies = []): array
    {
        $nodeUuid = [];
        $byNode = [];
        foreach ($meshKeys as $key) {
            if (empty($key['enabled']) || empty($key['public_key']) || empty($key['node_uuid'])) {
                continue;
            }
            $nodeUuid[(int) $key['node_id']] = (string) $key['node_uuid'];
            $byNode[(int) $key['node_id']] = $key;
        }

        $peers = [];
        foreach ($byNode as $nodeId => $key) {
            $peer = [
                'id' => $nodeUuid[$nodeId],
                'public_key' => (string) $key['public_key'],
                'mesh_ip' => (string) $key['mesh_ip'],
            ];
            if (!empty($key['endpoint'])) {
                $peer['endpoint'] = (string) $key['endpoint'];
            }
            if (!empty($key['relay'])) {
                $peer['relay'] = true;
            }
            $via = $key['via_node_id'] ?? null;
            // A relay must be a direct peer that is marked relay; anything else is dropped so one
            // bad setting cannot make every agent refuse the document.
            $relayKey = $via !== null && (int) $via !== $nodeId ? ($byNode[(int) $via] ?? null) : null;
            if ($relayKey !== null && !empty($relayKey['relay']) && empty($relayKey['via_node_id'])) {
                $peer['via'] = $nodeUuid[(int) $via];
            }
            if ((int) ($key['keepalive'] ?? 0) > 0) {
                $peer['keepalive'] = min(3600, (int) $key['keepalive']);
            }
            $peers[] = $peer;
        }

        $out = [];
        $memberIps = [];
        foreach ($networks as $entry) {
            $network = $entry['network'];
            $slices = [];
            foreach ($entry['slices'] as $nodeId => $slice) {
                if (isset($nodeUuid[(int) $nodeId])) {
                    $slices[$nodeUuid[(int) $nodeId]] = $slice;
                }
            }
            $members = [];
            foreach ($entry['members'] as $member) {
                $nodeId = (int) $member['node_id'];
                $slice = $entry['slices'][$nodeId] ?? null;
                if (!isset($nodeUuid[$nodeId]) || $slice === null || !Ipam::contains($slice, (string) $member['ip']) || Ipam::isReserved($slice, (string) $member['ip'])) {
                    continue;
                }
                $m = [
                    'server_uuid' => (string) $member['server_uuid'],
                    'node_id' => $nodeUuid[$nodeId],
                    'ip' => (string) $member['ip'],
                ];
                if (!empty($member['alias'])) {
                    $m['alias'] = (string) $member['alias'];
                }
                $members[] = $m;
                $memberIps[(int) $network['id']][(int) $member['server_id']] = (string) $member['ip'];
            }
            if ($members === []) {
                continue;
            }
            $usedSlices = array_unique(array_column($members, 'node_id'));
            $slices = array_intersect_key($slices, array_flip($usedSlices));
            ksort($slices);
            $doc = [
                'id' => (string) $network['slug'],
                'name' => (string) $network['name'],
                'subnet' => (string) $network['subnet'],
                'slices' => (object) $slices,
                'policy' => (string) ($network['policy'] ?? 'allow'),
                'members' => $members,
            ];
            $rules = array_values(array_map(static function (array $r): array {
                $rule = ['from' => $r['from'], 'to' => $r['to'], 'protocol' => $r['protocol'] ?: 'any'];
                if (($r['ports'] ?? '') !== '') {
                    $rule['ports'] = (string) $r['ports'];
                }

                return $rule;
            }, $network['rules'] ?? []));
            if ($rules !== []) {
                $doc['rules'] = $rules;
            }
            $out[] = $doc;
        }

        $proxyDocs = [];
        foreach ($proxies as $proxy) {
            $nodeId = (int) $proxy['node_id'];
            $ip = $memberIps[(int) $proxy['network_id']][(int) $proxy['server_id']] ?? null;
            if (!isset($nodeUuid[$nodeId]) || $ip === null) {
                continue;
            }
            $doc = [
                'id' => 'proxy-' . (int) $proxy['id'],
                'node_id' => $nodeUuid[$nodeId],
                'protocol' => (string) $proxy['protocol'],
                'listen' => $proxy['listen_ip'] . ':' . (int) $proxy['listen_port'],
                'target' => $ip . ':' . (int) $proxy['target_port'],
            ];
            if (!empty($proxy['proxy_protocol'])) {
                $doc['proxy_protocol'] = true;
            }
            $proxyDocs[] = $doc;
        }

        return [
            'revision' => $revision,
            'mesh' => ['subnet' => Ipam::MESH_SUBNET],
            'peers' => $peers,
            'networks' => $out,
            'proxies' => $proxyDocs,
        ];
    }
}
