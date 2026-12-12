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

use App\App;
use App\Chat\Node;
use App\Chat\Spell;
use App\Chat\Database;
use App\Chat\NodeMeshKey;
use App\Chat\PrivateNetwork;
use App\Services\Wings\Wings;
use App\Chat\PrivateNetworkProxy;
use App\Chat\SpellConfigurationOverride;
use App\Services\Spells\SpellConfigurationResolver;

/**
 * Keeps FeatherProxy agents in line with the panel: bumps the topology revision, builds the
 * document and pushes it to every node of the mesh through FeatherWings.
 */
final class FeatherProxyService
{
    /** Path FeatherWings forwards to its local FeatherProxy agent. */
    public const WINGS_PREFIX = '/api/featherproxy';

    /** @var (callable(array<string, mixed>, string, string, array<string, mixed>|null): array<string, mixed>)|null */
    private static $transport;

    /**
     * Replace the HTTP call to Wings (tests).
     *
     * @param (callable(array<string, mixed>, string, string, array<string, mixed>|null): array<string, mixed>)|null $transport
     */
    public static function setTransport(?callable $transport): void
    {
        self::$transport = $transport;
    }

    public static function revision(): int
    {
        try {
            $stmt = Database::getPdoConnection()->query('SELECT revision FROM featherpanel_featherproxy_state WHERE id = 1');
            $value = $stmt ? $stmt->fetchColumn() : false;

            return $value === false ? 0 : (int) $value;
        } catch (\PDOException $e) {
            return 0;
        }
    }

    /**
     * Move the revision forward. It is at least the current time in milliseconds, so it still
     * goes up after the table is reset and agents keep accepting documents.
     */
    public static function bump(): int
    {
        try {
            $pdo = Database::getPdoConnection();
            $now = (int) floor(microtime(true) * 1000);
            $pdo->prepare('INSERT INTO featherpanel_featherproxy_state (id, revision) VALUES (1, :now)
                ON DUPLICATE KEY UPDATE revision = GREATEST(revision + 1, :now2)')->execute(['now' => $now, 'now2' => $now]);
        } catch (\PDOException $e) {
            App::getInstance(true)->getLogger()->error('Failed to bump FeatherProxy revision: ' . $e->getMessage());
        }

        return self::revision();
    }

    /**
     * The current topology document.
     *
     * @return array<string, mixed>
     */
    public static function topology(?int $revision = null): array
    {
        $networks = [];
        foreach (PrivateNetwork::all() as $network) {
            $networks[] = [
                'network' => $network,
                'slices' => PrivateNetwork::getSlices($network['id']),
                'members' => PrivateNetwork::getMembers($network['id']),
            ];
        }

        return TopologyBuilder::build($revision ?? self::revision(), NodeMeshKey::active(), $networks, PrivateNetworkProxy::all());
    }

    /**
     * Fix member addresses that no longer fit (server transfers), bump the revision and push the
     * document to every node of the mesh.
     *
     * @return array<int, array{node_id: int, ok: bool, error: string|null}>
     */
    public static function push(): array
    {
        foreach (PrivateNetwork::all() as $network) {
            PrivateNetwork::reconcile($network);
        }
        $revision = self::bump();
        $topology = self::topology($revision);
        $results = [];
        foreach (NodeMeshKey::active() as $key) {
            $nodeId = (int) $key['node_id'];
            $node = Node::getNodeById($nodeId);
            if ($node === null) {
                continue;
            }
            $error = null;
            try {
                self::call($node, 'PUT', '/topology', $topology);
            } catch (\Throwable $e) {
                $error = mb_substr($e->getMessage(), 0, 500);
                // A newer document already on the node is fine.
                if (str_contains($error, '409')) {
                    $error = null;
                }
            }
            NodeMeshKey::upsert($nodeId, $error === null
                ? ['applied_revision' => $revision, 'last_error' => null, 'last_seen_at' => gmdate('Y-m-d H:i:s')]
                : ['last_error' => $error]);
            $results[$nodeId] = ['node_id' => $nodeId, 'ok' => $error === null, 'error' => $error];
        }

        return $results;
    }

    /**
     * Push without letting a failure reach the caller. Used after changes made from the API.
     *
     * @return array<int, array{node_id: int, ok: bool, error: string|null}>
     */
    public static function pushQuietly(): array
    {
        try {
            return self::push();
        } catch (\Throwable $e) {
            App::getInstance(true)->getLogger()->warning('FeatherProxy push failed: ' . $e->getMessage());

            return [];
        }
    }

    /**
     * Ask a node's agent (through Wings) for its key and version and store them.
     *
     * @return array{ok: bool, error: string|null, system: array<string, mixed>|null, key_changed: bool}
     */
    public static function refreshNode(array $node): array
    {
        try {
            $system = self::call($node, 'GET', '/system');
        } catch (\Throwable $e) {
            NodeMeshKey::upsert((int) $node['id'], ['last_error' => mb_substr($e->getMessage(), 0, 500)]);

            return ['ok' => false, 'error' => $e->getMessage(), 'system' => null, 'key_changed' => false];
        }
        $key = (string) ($system['public_key'] ?? '');
        if (!Ipam::isWireGuardKey($key)) {
            return ['ok' => false, 'error' => 'The agent did not report a WireGuard public key', 'system' => $system, 'key_changed' => false];
        }
        $before = NodeMeshKey::getByNodeId((int) $node['id']);
        $changed = $before === null || $before['public_key'] !== $key;
        NodeMeshKey::upsert((int) $node['id'], [
            'public_key' => $key,
            'agent_version' => mb_substr((string) ($system['version'] ?? ''), 0, 64) ?: null,
            'applied_revision' => (int) ($system['revision'] ?? 0),
            'last_seen_at' => gmdate('Y-m-d H:i:s'),
            'last_error' => null,
        ]);

        return ['ok' => true, 'error' => null, 'system' => $system, 'key_changed' => $changed];
    }

    /**
     * Join or leave the networks whose spell configurations match the server. Returns true when
     * a membership changed.
     */
    public static function syncAutomatic(array $server, ?array $node = null, ?array $networks = null, ?array $configs = null): bool
    {
        $networks ??= PrivateNetwork::listAutomatic();
        if ($networks === []) {
            return false;
        }
        $node ??= Node::getNodeById((int) $server['node_id']);
        $configs ??= SpellConfigurationOverride::all();
        $byId = [];
        foreach ($configs as $config) {
            $byId[(int) $config['id']] = $config;
        }
        $context = SpellConfigurationResolver::context($server, $node);
        $changed = false;
        foreach ($networks as $network) {
            $matches = false;
            foreach ($network['spell_configuration_ids'] as $configId) {
                if (isset($byId[$configId]) && SpellConfigurationResolver::matches($byId[$configId], $context)) {
                    $matches = true;
                    break;
                }
            }
            $membership = PrivateNetwork::getMembership($network['id'], (int) $server['id']);
            if ($matches && $membership === null && PrivateNetwork::countForServer((int) $server['id']) < PrivateNetwork::MAX_PER_SERVER) {
                [$row] = PrivateNetwork::attach($network, $server, self::autoAlias($network, $server), true);
                $changed = $changed || $row !== null;
            } elseif (!$matches && $membership !== null && !empty($membership['automatic'])) {
                PrivateNetwork::detach($network['id'], (int) $server['id']);
                $changed = true;
            }
        }

        return $changed;
    }

    /**
     * Apply the spell configuration rules of one network to every server. Returns the number of
     * servers that joined or left.
     */
    public static function syncAutomaticNetwork(array $network): int
    {
        $changed = 0;
        $configs = SpellConfigurationOverride::all();
        try {
            $stmt = Database::getPdoConnection()->query('SELECT s.id, s.uuid, s.uuidShort, s.name, s.node_id, s.spell_id, s.realms_id, n.location_id
                FROM featherpanel_servers s INNER JOIN featherpanel_nodes n ON n.id = s.node_id');
            $servers = $stmt ? $stmt->fetchAll(\PDO::FETCH_ASSOC) : [];
        } catch (\PDOException $e) {
            App::getInstance(true)->getLogger()->error('Failed to list servers for private network sync: ' . $e->getMessage());

            return 0;
        }
        foreach ($servers as $server) {
            if (self::syncAutomatic($server, ['id' => $server['node_id'], 'location_id' => $server['location_id']], [$network], $configs)) {
                ++$changed;
            }
        }

        return $changed;
    }

    /** Alias for a server that joins automatically, or null when the template gives nothing usable. */
    public static function autoAlias(array $network, array $server): ?string
    {
        $template = (string) ($network['auto_alias'] ?? '');
        if ($template === '') {
            return null;
        }
        $spellName = '';
        if (str_contains($template, '{spell}') && !empty($server['spell_id'])) {
            $spell = Spell::getSpellById((int) $server['spell_id']);
            $spellName = (string) ($spell['name'] ?? '');
        }
        $alias = strtr($template, [
            '{short}' => strtolower((string) ($server['uuidShort'] ?? '')),
            '{spell}' => Ipam::toLabel($spellName, 30),
            '{name}' => Ipam::toLabel((string) ($server['name'] ?? ''), 40),
        ]);
        $alias = Ipam::toLabel($alias);
        if ($alias === '') {
            return null;
        }
        if (PrivateNetwork::aliasTaken((int) $network['id'], $alias, (int) $server['id'])) {
            $alias = Ipam::toLabel(substr($alias, 0, 54) . '-' . strtolower(substr((string) ($server['uuidShort'] ?? ''), 0, 8)));
            if ($alias === '' || PrivateNetwork::aliasTaken((int) $network['id'], $alias, (int) $server['id'])) {
                return null;
            }
        }

        return $alias;
    }

    /**
     * The agent configuration for a node: node id and how to pull from the panel.
     */
    public static function agentConfig(array $node, string $panelUrl): string
    {
        $token = ($node['daemon_token_id'] ?? '') . '.' . ($node['daemon_token'] ?? '');

        return 'node_id: ' . $node['uuid'] . "\n\n"
            . "api:\n  host: 127.0.0.1\n  port: 8443\n\n"
            . "wireguard:\n  mode: auto\n  listen_port: 51830\n\n"
            . "panel:\n  url: " . rtrim($panelUrl, '/') . "\n  token: \"" . $token . "\"\n  poll_interval: 60\n";
    }

    /**
     * Call the node's FeatherProxy agent through FeatherWings.
     *
     * @param array<string, mixed>|null $body
     *
     * @return array<string, mixed>
     */
    private static function call(array $node, string $method, string $path, ?array $body = null): array
    {
        if (self::$transport !== null) {
            return (self::$transport)($node, $method, $path, $body);
        }
        $connection = Wings::fromNode($node, 10)->getConnection();

        return $connection->request($method, self::WINGS_PREFIX . $path, $body ?? [], [], 0);
    }
}
