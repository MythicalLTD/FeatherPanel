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

namespace App\Chat;

use App\App;
use App\Helpers\UUIDUtils;
use App\Services\FeatherProxy\Ipam;

/**
 * Private networks (FeatherProxy): the networks themselves, the per-node slices of their subnet
 * and the servers attached to them.
 */
class PrivateNetwork
{
    public const POLICIES = ['allow', 'deny'];

    public const MAX_RULES = 100;

    public const MAX_PER_SERVER = 8;

    private static string $table = 'featherpanel_private_networks';

    private static string $slicesTable = 'featherpanel_private_network_slices';

    private static string $serversTable = 'featherpanel_private_network_servers';

    public static function getTableName(): string
    {
        return self::$table;
    }

    /**
     * Validate network fields. With $partial only the given fields are checked.
     *
     * @param array<string, mixed> $data
     *
     * @return array{0: array<string, mixed>|null, 1: string|null}
     */
    public static function validate(array $data, bool $partial = false): array
    {
        $out = [];
        if (!$partial || array_key_exists('name', $data)) {
            $name = trim((string) ($data['name'] ?? ''));
            if ($name === '' || mb_strlen($name) > 100) {
                return [null, 'Name is required and must be at most 100 characters'];
            }
            $out['name'] = $name;
        }
        if (array_key_exists('slug', $data) || (!$partial && isset($out['name']))) {
            $slug = trim((string) ($data['slug'] ?? ''));
            if ($slug === '') {
                $slug = Ipam::toLabel($out['name'] ?? '', 40);
            }
            if (!Ipam::isLabel($slug) || $slug === 'internal') {
                return [null, 'Slug must be a DNS label: lowercase letters, digits and dashes'];
            }
            $out['slug'] = $slug;
        }
        if (array_key_exists('description', $data)) {
            $description = $data['description'] === null ? null : trim((string) $data['description']);
            if ($description !== null && mb_strlen($description) > 500) {
                return [null, 'Description must be at most 500 characters'];
            }
            $out['description'] = $description === '' ? null : $description;
        }
        if (array_key_exists('subnet', $data) && $data['subnet'] !== null && $data['subnet'] !== '') {
            $subnet = Ipam::normalize((string) $data['subnet']);
            if ($subnet === null) {
                return [null, 'Subnet must be an IPv4 prefix such as 10.64.0.0/20'];
            }
            $out['subnet'] = $subnet;
        }
        if (array_key_exists('slice_prefix', $data)) {
            if (!is_numeric($data['slice_prefix'])) {
                return [null, 'Slice prefix must be a number'];
            }
            $out['slice_prefix'] = (int) $data['slice_prefix'];
        }
        if (array_key_exists('policy', $data)) {
            $policy = (string) $data['policy'];
            if (!in_array($policy, self::POLICIES, true)) {
                return [null, 'Policy must be allow or deny'];
            }
            $out['policy'] = $policy;
        }
        if (array_key_exists('rules', $data)) {
            [$rules, $error] = self::validateRules($data['rules']);
            if ($error !== null) {
                return [null, $error];
            }
            $out['rules'] = $rules;
        }
        if (array_key_exists('user_joinable', $data)) {
            $out['user_joinable'] = (bool) $data['user_joinable'];
        }
        if (array_key_exists('spell_configuration_ids', $data)) {
            $ids = $data['spell_configuration_ids'];
            if ($ids !== null && !is_array($ids)) {
                return [null, 'spell_configuration_ids must be a list of IDs'];
            }
            $clean = [];
            foreach ($ids ?? [] as $id) {
                if (!is_numeric($id) || (int) $id < 1) {
                    return [null, 'spell_configuration_ids must be a list of IDs'];
                }
                $clean[] = (int) $id;
            }
            $out['spell_configuration_ids'] = array_values(array_unique($clean));
        }
        if (array_key_exists('auto_alias', $data)) {
            $alias = trim((string) ($data['auto_alias'] ?? ''));
            if ($alias !== '' && !preg_match('/^[a-z0-9{}\-]{1,63}$/', $alias)) {
                return [null, 'Alias template may use lowercase letters, digits, dashes and {short}, {spell}, {name}'];
            }
            $out['auto_alias'] = $alias === '' ? null : $alias;
        }

        return [$out, null];
    }

    /**
     * @return array{0: list<array{from: string, to: string, protocol: string, ports: string}>, 1: string|null}
     */
    public static function validateRules(mixed $rules): array
    {
        if ($rules === null) {
            return [[], null];
        }
        if (!is_array($rules) || count($rules) > self::MAX_RULES) {
            return [[], 'Rules must be a list of at most ' . self::MAX_RULES . ' entries'];
        }
        $out = [];
        foreach (array_values($rules) as $i => $rule) {
            if (!is_array($rule)) {
                return [[], 'Rule ' . ($i + 1) . ' is not valid'];
            }
            $from = strtolower(trim((string) ($rule['from'] ?? '*')));
            $to = strtolower(trim((string) ($rule['to'] ?? '*')));
            foreach ([$from, $to] as $side) {
                if ($side !== '*' && !Ipam::isLabel($side) && !preg_match('/^[0-9a-f-]{8,36}$/', $side)) {
                    return [[], 'Rule ' . ($i + 1) . ': from and to must be *, an alias or a server UUID'];
                }
            }
            $protocol = strtolower(trim((string) ($rule['protocol'] ?? 'any')));
            if (!in_array($protocol, ['tcp', 'udp', 'any'], true)) {
                return [[], 'Rule ' . ($i + 1) . ': protocol must be tcp, udp or any'];
            }
            $ports = trim((string) ($rule['ports'] ?? ''));
            if ($ports !== '') {
                if (!preg_match('/^(\d{1,5})(?:-(\d{1,5}))?$/', $ports, $m)) {
                    return [[], 'Rule ' . ($i + 1) . ': ports must be a port or a range such as 27015-27020'];
                }
                $lo = (int) $m[1];
                $hi = isset($m[2]) ? (int) $m[2] : $lo;
                if ($lo < 1 || $hi > 65535 || $lo > $hi) {
                    return [[], 'Rule ' . ($i + 1) . ': ports out of range'];
                }
            }
            $out[] = ['from' => $from, 'to' => $to, 'protocol' => $protocol, 'ports' => $ports];
        }

        return [$out, null];
    }

    public static function getById(int $id): ?array
    {
        return self::fetchOne('SELECT * FROM ' . self::$table . ' WHERE id = :v LIMIT 1', $id);
    }

    public static function getByUuid(string $uuid): ?array
    {
        return self::fetchOne('SELECT * FROM ' . self::$table . ' WHERE uuid = :v LIMIT 1', $uuid);
    }

    public static function getBySlug(string $slug): ?array
    {
        return self::fetchOne('SELECT * FROM ' . self::$table . ' WHERE slug = :v LIMIT 1', $slug);
    }

    /** @return list<array<string, mixed>> */
    public static function all(): array
    {
        try {
            $stmt = Database::getPdoConnection()->query('SELECT * FROM ' . self::$table . ' ORDER BY id ASC');

            return array_map([self::class, 'format'], $stmt ? $stmt->fetchAll(\PDO::FETCH_ASSOC) : []);
        } catch (\PDOException $e) {
            App::getInstance(true)->getLogger()->error('Failed to list private networks: ' . $e->getMessage());

            return [];
        }
    }

    /**
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public static function search(int $page, int $limit, string $search = ''): array
    {
        try {
            $pdo = Database::getPdoConnection();
            $where = '';
            $params = [];
            if ($search !== '') {
                $where = ' WHERE n.name LIKE :s OR n.slug LIKE :s OR n.subnet LIKE :s';
                $params['s'] = '%' . $search . '%';
            }
            $count = $pdo->prepare('SELECT COUNT(*) FROM ' . self::$table . ' n' . $where);
            $count->execute($params);
            $stmt = $pdo->prepare('SELECT n.*, (SELECT COUNT(*) FROM ' . self::$serversTable . ' m WHERE m.network_id = n.id) AS member_count,
                u.username AS owner_username, t.name AS team_name
                FROM ' . self::$table . ' n
                LEFT JOIN featherpanel_users u ON u.id = n.owner_id
                LEFT JOIN featherpanel_teams t ON t.id = n.team_id' . $where . '
                ORDER BY n.id DESC LIMIT :limit OFFSET :offset');
            foreach ($params as $k => $v) {
                $stmt->bindValue($k, $v);
            }
            $stmt->bindValue('limit', $limit, \PDO::PARAM_INT);
            $stmt->bindValue('offset', ($page - 1) * $limit, \PDO::PARAM_INT);
            $stmt->execute();

            return ['items' => array_map([self::class, 'format'], $stmt->fetchAll(\PDO::FETCH_ASSOC)), 'total' => (int) $count->fetchColumn()];
        } catch (\PDOException $e) {
            App::getInstance(true)->getLogger()->error('Failed to search private networks: ' . $e->getMessage());

            return ['items' => [], 'total' => 0];
        }
    }

    /**
     * Networks a user owns or reaches through one of the given teams.
     *
     * @param list<int> $teamIds
     *
     * @return list<array<string, mixed>>
     */
    public static function listForUser(int $userId, array $teamIds): array
    {
        try {
            $sql = 'SELECT n.*, (SELECT COUNT(*) FROM ' . self::$serversTable . ' m WHERE m.network_id = n.id) AS member_count, t.name AS team_name
                FROM ' . self::$table . ' n LEFT JOIN featherpanel_teams t ON t.id = n.team_id WHERE n.owner_id = ?';
            $params = [$userId];
            if ($teamIds !== []) {
                $sql .= ' OR n.team_id IN (' . implode(',', array_fill(0, count($teamIds), '?')) . ')';
                $params = array_merge($params, array_values($teamIds));
            }
            $stmt = Database::getPdoConnection()->prepare($sql . ' ORDER BY n.name ASC');
            $stmt->execute($params);

            return array_map([self::class, 'format'], $stmt->fetchAll(\PDO::FETCH_ASSOC));
        } catch (\PDOException $e) {
            App::getInstance(true)->getLogger()->error('Failed to list private networks for user: ' . $e->getMessage());

            return [];
        }
    }

    /** @return list<array<string, mixed>> admin networks open to every server owner */
    public static function listJoinable(): array
    {
        return array_values(array_filter(self::all(), static fn (array $n) => $n['owner_id'] === null && $n['team_id'] === null && $n['user_joinable']));
    }

    /** @return list<array<string, mixed>> networks that add servers through spell configurations */
    public static function listAutomatic(): array
    {
        return array_values(array_filter(self::all(), static fn (array $n) => $n['spell_configuration_ids'] !== []));
    }

    /** @return list<string> */
    public static function allSubnets(?int $exceptId = null): array
    {
        $out = [];
        foreach (self::all() as $n) {
            if ($n['id'] !== $exceptId) {
                $out[] = $n['subnet'];
            }
        }

        return $out;
    }

    /** First network whose subnet overlaps the given one. */
    public static function findOverlapping(string $subnet, ?int $exceptId = null): ?array
    {
        foreach (self::all() as $n) {
            if ($n['id'] !== $exceptId && Ipam::overlaps($n['subnet'], $subnet)) {
                return $n;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $fields validated fields plus subnet, owner_id and team_id
     */
    public static function create(array $fields): int | false
    {
        try {
            $pdo = Database::getPdoConnection();
            $stmt = $pdo->prepare('INSERT INTO ' . self::$table . ' (uuid, slug, name, description, subnet, slice_prefix, policy, rules, owner_id, team_id, user_joinable, spell_configuration_ids, auto_alias)
                VALUES (:uuid, :slug, :name, :description, :subnet, :slice_prefix, :policy, :rules, :owner_id, :team_id, :user_joinable, :spell_configuration_ids, :auto_alias)');
            $stmt->execute([
                'uuid' => UUIDUtils::generateV4(),
                'slug' => $fields['slug'],
                'name' => $fields['name'],
                'description' => $fields['description'] ?? null,
                'subnet' => $fields['subnet'],
                'slice_prefix' => (int) ($fields['slice_prefix'] ?? Ipam::DEFAULT_SLICE_PREFIX),
                'policy' => $fields['policy'] ?? 'allow',
                'rules' => json_encode($fields['rules'] ?? []),
                'owner_id' => $fields['owner_id'] ?? null,
                'team_id' => $fields['team_id'] ?? null,
                'user_joinable' => (int) ($fields['user_joinable'] ?? false),
                'spell_configuration_ids' => json_encode($fields['spell_configuration_ids'] ?? []),
                'auto_alias' => $fields['auto_alias'] ?? null,
            ]);

            return (int) $pdo->lastInsertId();
        } catch (\PDOException $e) {
            App::getInstance(true)->getLogger()->error('Failed to create private network: ' . $e->getMessage());

            return false;
        }
    }

    /** @param array<string, mixed> $fields validated fields */
    public static function update(int $id, array $fields): bool
    {
        $allowed = ['slug', 'name', 'description', 'subnet', 'slice_prefix', 'policy', 'rules', 'user_joinable', 'spell_configuration_ids', 'auto_alias', 'owner_id', 'team_id'];
        $fields = array_intersect_key($fields, array_flip($allowed));
        if ($fields === []) {
            return true;
        }
        foreach (['rules', 'spell_configuration_ids'] as $json) {
            if (array_key_exists($json, $fields)) {
                $fields[$json] = json_encode($fields[$json]);
            }
        }
        if (array_key_exists('user_joinable', $fields)) {
            $fields['user_joinable'] = (int) $fields['user_joinable'];
        }
        try {
            $set = implode(', ', array_map(static fn ($c) => $c . ' = :' . $c, array_keys($fields)));
            $stmt = Database::getPdoConnection()->prepare('UPDATE ' . self::$table . ' SET ' . $set . ' WHERE id = :id');

            return $stmt->execute(array_merge($fields, ['id' => $id]));
        } catch (\PDOException $e) {
            App::getInstance(true)->getLogger()->error('Failed to update private network: ' . $e->getMessage());

            return false;
        }
    }

    public static function delete(int $id): bool
    {
        try {
            $stmt = Database::getPdoConnection()->prepare('DELETE FROM ' . self::$table . ' WHERE id = :id');

            return $stmt->execute(['id' => $id]);
        } catch (\PDOException $e) {
            App::getInstance(true)->getLogger()->error('Failed to delete private network: ' . $e->getMessage());

            return false;
        }
    }

    /** @return array<int, string> node id => slice */
    public static function getSlices(int $networkId): array
    {
        try {
            $stmt = Database::getPdoConnection()->prepare('SELECT node_id, slice FROM ' . self::$slicesTable . ' WHERE network_id = :id ORDER BY node_id');
            $stmt->execute(['id' => $networkId]);
            $out = [];
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                $out[(int) $row['node_id']] = (string) $row['slice'];
            }

            return $out;
        } catch (\PDOException $e) {
            App::getInstance(true)->getLogger()->error('Failed to load network slices: ' . $e->getMessage());

            return [];
        }
    }

    /**
     * Members with the server details the API and the topology need.
     *
     * @return list<array<string, mixed>>
     */
    public static function getMembers(int $networkId): array
    {
        try {
            $stmt = Database::getPdoConnection()->prepare('SELECT m.*, s.uuid AS server_uuid, s.uuidShort AS server_uuid_short, s.name AS server_name,
                    s.node_id, s.owner_id AS server_owner_id, n.uuid AS node_uuid, n.name AS node_name
                FROM ' . self::$serversTable . ' m
                INNER JOIN featherpanel_servers s ON s.id = m.server_id
                INNER JOIN featherpanel_nodes n ON n.id = s.node_id
                WHERE m.network_id = :id ORDER BY m.id ASC');
            $stmt->execute(['id' => $networkId]);

            return array_map([self::class, 'formatMember'], $stmt->fetchAll(\PDO::FETCH_ASSOC));
        } catch (\PDOException $e) {
            App::getInstance(true)->getLogger()->error('Failed to load network members: ' . $e->getMessage());

            return [];
        }
    }

    /** @return list<array<string, mixed>> memberships of a server, with the network */
    public static function networksForServer(int $serverId): array
    {
        try {
            $stmt = Database::getPdoConnection()->prepare('SELECT m.alias, m.ip, m.automatic, m.created_at AS joined_at, n.*
                FROM ' . self::$serversTable . ' m INNER JOIN ' . self::$table . ' n ON n.id = m.network_id
                WHERE m.server_id = :id ORDER BY n.name ASC');
            $stmt->execute(['id' => $serverId]);
            $out = [];
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                $network = self::format($row);
                $network['membership'] = [
                    'alias' => $row['alias'] !== null ? (string) $row['alias'] : null,
                    'ip' => (string) $row['ip'],
                    'automatic' => (bool) $row['automatic'],
                    'joined_at' => $row['joined_at'] ?? null,
                ];
                $out[] = $network;
            }

            return $out;
        } catch (\PDOException $e) {
            App::getInstance(true)->getLogger()->error('Failed to load networks of server: ' . $e->getMessage());

            return [];
        }
    }

    public static function getMembership(int $networkId, int $serverId): ?array
    {
        try {
            $stmt = Database::getPdoConnection()->prepare('SELECT * FROM ' . self::$serversTable . ' WHERE network_id = :n AND server_id = :s LIMIT 1');
            $stmt->execute(['n' => $networkId, 's' => $serverId]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
            if (!$row) {
                return null;
            }

            return [
                'id' => (int) $row['id'],
                'network_id' => (int) $row['network_id'],
                'server_id' => (int) $row['server_id'],
                'alias' => $row['alias'] !== null ? (string) $row['alias'] : null,
                'ip' => (string) $row['ip'],
                'automatic' => (bool) $row['automatic'],
                'added_by' => $row['added_by'] !== null ? (int) $row['added_by'] : null,
                'created_at' => $row['created_at'] ?? null,
            ];
        } catch (\PDOException $e) {
            return null;
        }
    }

    public static function countForServer(int $serverId): int
    {
        try {
            $stmt = Database::getPdoConnection()->prepare('SELECT COUNT(*) FROM ' . self::$serversTable . ' WHERE server_id = :s');
            $stmt->execute(['s' => $serverId]);

            return (int) $stmt->fetchColumn();
        } catch (\PDOException $e) {
            return 0;
        }
    }

    public static function aliasTaken(int $networkId, string $alias, ?int $exceptServerId = null): bool
    {
        try {
            $stmt = Database::getPdoConnection()->prepare('SELECT server_id FROM ' . self::$serversTable . ' WHERE network_id = :n AND alias = :a LIMIT 1');
            $stmt->execute(['n' => $networkId, 'a' => $alias]);
            $id = $stmt->fetchColumn();

            return $id !== false && (int) $id !== $exceptServerId;
        } catch (\PDOException $e) {
            return true;
        }
    }

    /**
     * Attach a server: makes sure its node has a slice and gives it the first free address there.
     * Returns the membership row, or an error message.
     *
     * @param array<string, mixed> $network
     * @param array<string, mixed> $server
     *
     * @return array{0: array<string, mixed>|null, 1: string|null}
     */
    public static function attach(array $network, array $server, ?string $alias, bool $automatic = false, ?int $addedBy = null): array
    {
        $networkId = (int) $network['id'];
        $serverId = (int) $server['id'];
        $nodeId = (int) $server['node_id'];
        if ($alias !== null && $alias !== '' && self::aliasTaken($networkId, $alias, $serverId)) {
            return [null, 'This alias is already used in the network'];
        }
        $existing = self::getMembership($networkId, $serverId);
        if ($existing !== null) {
            if (!$automatic && ($existing['alias'] ?? null) !== ($alias ?: null)) {
                self::setAlias($networkId, $serverId, $alias ?: null);
            }

            return [self::getMembership($networkId, $serverId), null];
        }
        $pdo = Database::getPdoConnection();
        for ($attempt = 0; $attempt < 3; ++$attempt) {
            try {
                $pdo->beginTransaction();
                $slice = self::ensureSlice($network, $nodeId);
                if ($slice === null) {
                    $pdo->rollBack();

                    return [null, 'The network has no room left for another node'];
                }
                $ip = Ipam::nextAddress($slice, self::addressesInSlice($networkId, $slice));
                if ($ip === null) {
                    $pdo->rollBack();

                    return [null, 'The network has no free address left on this node'];
                }
                $stmt = $pdo->prepare('INSERT INTO ' . self::$serversTable . ' (network_id, server_id, alias, ip, automatic, added_by) VALUES (:n, :s, :a, :ip, :auto, :by)');
                $stmt->execute(['n' => $networkId, 's' => $serverId, 'a' => $alias ?: null, 'ip' => $ip, 'auto' => (int) $automatic, 'by' => $addedBy]);
                $pdo->commit();

                return [self::getMembership($networkId, $serverId), null];
            } catch (\PDOException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                if (($e->errorInfo[1] ?? 0) !== 1062 || $attempt === 2) {
                    App::getInstance(true)->getLogger()->error('Failed to attach server to private network: ' . $e->getMessage());

                    return [null, 'Failed to attach the server'];
                }
                // Lost a race for the same slice or address: try again.
            }
        }

        return [null, 'Failed to attach the server'];
    }

    public static function setAlias(int $networkId, int $serverId, ?string $alias): bool
    {
        try {
            $stmt = Database::getPdoConnection()->prepare('UPDATE ' . self::$serversTable . ' SET alias = :a WHERE network_id = :n AND server_id = :s');

            return $stmt->execute(['a' => $alias, 'n' => $networkId, 's' => $serverId]);
        } catch (\PDOException $e) {
            App::getInstance(true)->getLogger()->error('Failed to set alias: ' . $e->getMessage());

            return false;
        }
    }

    /** Detach a server and free the node's slice when nobody else on that node uses it. */
    public static function detach(int $networkId, int $serverId): bool
    {
        try {
            $pdo = Database::getPdoConnection();
            $stmt = $pdo->prepare('DELETE FROM ' . self::$serversTable . ' WHERE network_id = :n AND server_id = :s');
            $stmt->execute(['n' => $networkId, 's' => $serverId]);
            self::releaseEmptySlices($networkId);

            return true;
        } catch (\PDOException $e) {
            App::getInstance(true)->getLogger()->error('Failed to detach server from private network: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * Give members a new address when their server moved to another node (a transfer) or their
     * address no longer fits the slice. Returns the number of members that changed.
     */
    public static function reconcile(array $network): int
    {
        $changed = 0;
        $networkId = (int) $network['id'];
        foreach (self::getMembers($networkId) as $member) {
            $slices = self::getSlices($networkId);
            $slice = $slices[$member['node_id']] ?? null;
            if ($slice !== null && Ipam::contains($slice, $member['ip']) && !Ipam::isReserved($slice, $member['ip'])) {
                continue;
            }
            $server = ['id' => $member['server_id'], 'node_id' => $member['node_id']];
            $alias = $member['alias'];
            $automatic = $member['automatic'];
            $addedBy = $member['added_by'];
            self::detach($networkId, $member['server_id']);
            [$row] = self::attach($network, $server, $alias, $automatic, $addedBy);
            if ($row !== null) {
                ++$changed;
            }
        }
        self::releaseEmptySlices($networkId);

        return $changed;
    }

    /** Drop every slice and membership (used when the subnet changes). */
    public static function resetAddresses(array $network): void
    {
        $networkId = (int) $network['id'];
        $members = self::getMembers($networkId);
        try {
            $pdo = Database::getPdoConnection();
            $pdo->prepare('DELETE FROM ' . self::$serversTable . ' WHERE network_id = :n')->execute(['n' => $networkId]);
            $pdo->prepare('DELETE FROM ' . self::$slicesTable . ' WHERE network_id = :n')->execute(['n' => $networkId]);
        } catch (\PDOException $e) {
            App::getInstance(true)->getLogger()->error('Failed to reset network addresses: ' . $e->getMessage());

            return;
        }
        foreach ($members as $member) {
            self::attach($network, ['id' => $member['server_id'], 'node_id' => $member['node_id']], $member['alias'], $member['automatic'], $member['added_by']);
        }
    }

    /** @param array<string, mixed> $row */
    public static function format(array $row): array
    {
        $rules = json_decode((string) ($row['rules'] ?? '[]'), true);
        $spellIds = json_decode((string) ($row['spell_configuration_ids'] ?? '[]'), true);
        $out = [
            'id' => (int) $row['id'],
            'uuid' => (string) $row['uuid'],
            'slug' => (string) $row['slug'],
            'name' => (string) $row['name'],
            'description' => $row['description'] ?? null,
            'subnet' => (string) $row['subnet'],
            'slice_prefix' => (int) $row['slice_prefix'],
            'policy' => (string) $row['policy'],
            'rules' => is_array($rules) ? $rules : [],
            'owner_id' => $row['owner_id'] !== null ? (int) $row['owner_id'] : null,
            'team_id' => $row['team_id'] !== null ? (int) $row['team_id'] : null,
            'user_joinable' => (bool) $row['user_joinable'],
            'spell_configuration_ids' => is_array($spellIds) ? array_map('intval', $spellIds) : [],
            'auto_alias' => $row['auto_alias'] ?? null,
            'domain' => $row['slug'] . '.internal',
            'created_at' => $row['created_at'] ?? null,
            'updated_at' => $row['updated_at'] ?? null,
        ];
        foreach (['member_count' => 'int', 'owner_username' => 'string', 'team_name' => 'string'] as $extra => $type) {
            if (array_key_exists($extra, $row)) {
                $out[$extra] = $row[$extra] === null ? null : ($type === 'int' ? (int) $row[$extra] : (string) $row[$extra]);
            }
        }

        return $out;
    }

    /** @param array<string, mixed> $row */
    private static function formatMember(array $row): array
    {
        return [
            'server_id' => (int) $row['server_id'],
            'server_uuid' => (string) $row['server_uuid'],
            'server_uuid_short' => (string) $row['server_uuid_short'],
            'server_name' => (string) $row['server_name'],
            'server_owner_id' => (int) $row['server_owner_id'],
            'node_id' => (int) $row['node_id'],
            'node_uuid' => (string) $row['node_uuid'],
            'node_name' => (string) $row['node_name'],
            'alias' => $row['alias'] !== null ? (string) $row['alias'] : null,
            'ip' => (string) $row['ip'],
            'automatic' => (bool) $row['automatic'],
            'added_by' => $row['added_by'] !== null ? (int) $row['added_by'] : null,
            'created_at' => $row['created_at'] ?? null,
        ];
    }

    private static function fetchOne(string $sql, int | string $value): ?array
    {
        try {
            $stmt = Database::getPdoConnection()->prepare($sql);
            $stmt->execute(['v' => $value]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);

            return $row ? self::format($row) : null;
        } catch (\PDOException $e) {
            App::getInstance(true)->getLogger()->error('Failed to load private network: ' . $e->getMessage());

            return null;
        }
    }

    /** The node's slice, created when it has none. Runs inside the caller's transaction. */
    private static function ensureSlice(array $network, int $nodeId): ?string
    {
        $pdo = Database::getPdoConnection();
        $slices = self::getSlices((int) $network['id']);
        if (isset($slices[$nodeId])) {
            return $slices[$nodeId];
        }
        $slice = Ipam::nextSlice((string) $network['subnet'], (int) $network['slice_prefix'], array_values($slices));
        if ($slice === null) {
            return null;
        }
        $stmt = $pdo->prepare('INSERT INTO ' . self::$slicesTable . ' (network_id, node_id, slice) VALUES (:n, :node, :slice)');
        $stmt->execute(['n' => (int) $network['id'], 'node' => $nodeId, 'slice' => $slice]);

        return $slice;
    }

    /** @return list<string> */
    private static function addressesInSlice(int $networkId, string $slice): array
    {
        $stmt = Database::getPdoConnection()->prepare('SELECT ip FROM ' . self::$serversTable . ' WHERE network_id = :n');
        $stmt->execute(['n' => $networkId]);

        return array_values(array_filter($stmt->fetchAll(\PDO::FETCH_COLUMN), static fn ($ip) => Ipam::contains($slice, (string) $ip)));
    }

    private static function releaseEmptySlices(int $networkId): void
    {
        $stmt = Database::getPdoConnection()->prepare('DELETE sl FROM ' . self::$slicesTable . ' sl
            WHERE sl.network_id = :n AND NOT EXISTS (
                SELECT 1 FROM ' . self::$serversTable . ' m INNER JOIN featherpanel_servers s ON s.id = m.server_id
                WHERE m.network_id = sl.network_id AND s.node_id = sl.node_id)');
        $stmt->execute(['n' => $networkId]);
    }
}
