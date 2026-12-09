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

namespace App\Tests\Services\Placement;

use App\App;
use App\Chat\Node;
use App\Chat\Database;
use App\Helpers\UUIDUtils;
use App\Config\ConfigInterface;
use PHPUnit\Framework\TestCase;
use App\Services\Placement\PlacementLock;
use App\Controllers\Admin\ServersController;
use Symfony\Component\HttpFoundation\Request;
use App\Services\Placement\NodePlacementService;

/**
 * Automatic node selection against a real database: the SQL that collects what each node has been
 * promised, its free allocations and the stored health reading, and the choice made from them.
 */
class NodePlacementServiceTest extends TestCase
{
    private const GB = 1073741824;

    private \PDO $pdo;
    /** @var array{uuid: string, id: int, username: string} */
    private array $testUser;
    private int $locationId;
    /** @var array<string, list<int>> */
    private array $created = ['featherpanel_servers' => [], 'featherpanel_allocations' => [], 'featherpanel_nodes' => [], 'featherpanel_locations' => [], 'featherpanel_mounts' => [], 'featherpanel_users' => []];
    /** @var array<string, ?string> */
    private array $savedSettings = [];

    protected function setUp(): void
    {
        $app = new App(false, false, true);
        $app->getDatabase();
        $this->pdo = Database::getPdoConnection();
        $this->testUser = ['uuid' => UUIDUtils::generateV4(), 'id' => 0, 'username' => 'placement-test'];
        $this->locationId = (int) $this->insertRow('featherpanel_locations', ['name' => 'placement-test-' . bin2hex(random_bytes(3))])['id'];
        foreach ([ConfigInterface::SERVER_AUTO_NODE_ENABLED, ConfigInterface::SERVER_AUTO_NODE_DEFAULT, ConfigInterface::SERVER_AUTO_NODE_METRICS_MAX_AGE] as $key) {
            $this->savedSettings[$key] = App::getInstance(true)->getConfig()->getSetting($key, null);
        }
        // No real daemon answers in tests: nodes without a stored reading simply have no live data.
        NodePlacementService::setProber(static fn (array $nodes): array => []);
    }

    protected function tearDown(): void
    {
        NodePlacementService::setProber(null);
        $this->pdo->exec('SET FOREIGN_KEY_CHECKS=0');
        foreach ($this->created as $table => $ids) {
            foreach ($ids as $id) {
                $this->pdo->prepare('DELETE FROM ' . $table . ' WHERE id = :id')->execute(['id' => $id]);
            }
        }
        $this->pdo->exec('DELETE FROM featherpanel_mountables WHERE mount_id NOT IN (SELECT id FROM featherpanel_mounts)');
        $this->pdo->exec('DELETE FROM featherpanel_node_health WHERE node_id NOT IN (SELECT id FROM featherpanel_nodes)');
        $this->pdo->exec('SET FOREIGN_KEY_CHECKS=1');
        // Put the settings back as they were; a setting that was never saved goes back to its default.
        $config = App::getInstance(true)->getConfig();
        $defaults = [
            ConfigInterface::SERVER_AUTO_NODE_ENABLED => 'true',
            ConfigInterface::SERVER_AUTO_NODE_DEFAULT => 'false',
            ConfigInterface::SERVER_AUTO_NODE_METRICS_MAX_AGE => (string) NodePlacementService::DEFAULT_MAX_METRICS_AGE,
        ];
        foreach ($this->savedSettings as $key => $value) {
            $config->setSetting($key, $value ?? $defaults[$key]);
        }
    }

    public function testRanksByStoredLiveLoadAndSkipsMaintenanceNodes(): void
    {
        $busy = $this->node(['name' => 'busy']);
        $idle = $this->node(['name' => 'idle']);
        $paused = $this->node(['name' => 'paused', 'maintenance_mode' => 1]);
        foreach ([$busy, $idle, $paused] as $n) {
            $this->allocations($n, 3);
        }
        $this->health($busy, 85, 0.8, 0.6);
        $this->health($idle, 8, 0.2, 0.3);
        $this->health($paused, 1, 0.01, 0.01);

        $result = NodePlacementService::place(2048, 10000, $this->locationId);

        $this->assertSame($idle, $result['node']['node_id']);
        $this->assertSame([$idle, $busy], array_column($result['ranked'], 'node_id'));
        $this->assertSame('live', $result['node']['source']);
        $this->assertSame([['node_id' => $paused, 'name' => 'paused', 'reason' => 'maintenance']], $this->skipped($result));
    }

    public function testCountsWhatServersAlreadyHoldAndRespectsOverallocation(): void
    {
        $full = $this->node(['name' => 'full', 'memory' => 8192, 'memory_overallocate' => 0]);
        $over = $this->node(['name' => 'over', 'memory' => 8192, 'memory_overallocate' => 50]);
        $unlimited = $this->node(['name' => 'unlimited', 'memory' => 8192, 'memory_overallocate' => -1]);
        foreach ([$full, $over, $unlimited] as $n) {
            $this->allocations($n, 5);
            $this->server($n, 6000, 20000);
            $this->server($n, 2000, 20000);
        }
        // 8000 MB promised: "full" has 192 MB left, "over" (12288 MB limit) and "unlimited" have room.
        $result = NodePlacementService::place(1024, 1000, $this->locationId);

        $this->assertEqualsCanonicalizing([$over, $unlimited], array_column($result['ranked'], 'node_id'));
        $this->assertSame([['node_id' => $full, 'name' => 'full', 'reason' => 'memory_limit']], $this->skipped($result));
    }

    public function testNodesWithoutFreeAllocationsAreSkippedAndTheLowestFreeSlotIsPicked(): void
    {
        $taken = $this->node(['name' => 'taken']);
        $roomy = $this->node(['name' => 'roomy']);
        $takenAllocations = $this->allocations($taken, 2);
        $roomyAllocations = $this->allocations($roomy, 3);
        $this->pdo->prepare('UPDATE featherpanel_allocations SET server_id = 1 WHERE id IN (' . implode(',', $takenAllocations) . ')')->execute();
        $this->pdo->prepare('UPDATE featherpanel_allocations SET server_id = 1 WHERE id = ?')->execute([$roomyAllocations[0]]);

        $result = NodePlacementService::place(512, 512, $this->locationId);

        $this->assertSame($roomy, $result['node']['node_id']);
        $this->assertSame(2, $result['node']['free_allocations']);
        $this->assertSame('no_free_allocation', $this->skipped($result)[0]['reason']);

        $allocation = NodePlacementService::pickAllocation($roomy);
        $this->assertSame($roomyAllocations[1], (int) $allocation['id']);
        $this->assertNull(NodePlacementService::pickAllocation($taken));
    }

    public function testStaleReadingsAreProbedLiveAndAnUnreachableNodeIsDropped(): void
    {
        $stale = $this->node(['name' => 'stale']);
        $down = $this->node(['name' => 'down']);
        $fresh = $this->node(['name' => 'fresh']);
        foreach ([$stale, $down, $fresh] as $n) {
            $this->allocations($n, 2);
        }
        $this->health($stale, 99, 0.99, 0.99, 3600);  // old reading says busy
        $this->health($fresh, 50, 0.5, 0.5);

        $probed = [];
        NodePlacementService::setProber(function (array $nodes) use (&$probed, $stale): array {
            $out = [];
            foreach ($nodes as $node) {
                $probed[] = (int) $node['id'];
                $out[(int) $node['id']] = (int) $node['id'] === $stale
                    ? ['status' => 'healthy', 'utilization' => ['cpu_percent' => 5.0, 'memory_used' => 2 * self::GB, 'memory_total' => 32 * self::GB, 'disk_used' => 10 * self::GB, 'disk_total' => 500 * self::GB], 'error' => null]
                    : ['status' => 'unhealthy', 'utilization' => null, 'error' => 'timeout'];
            }

            return $out;
        });

        $result = NodePlacementService::place(512, 512, $this->locationId);

        $this->assertEqualsCanonicalizing([$stale, $down], $probed, 'only nodes without a fresh reading are probed');
        $this->assertSame($stale, $result['node']['node_id']);
        $this->assertSame('live', $result['node']['source']);
        $this->assertSame([['node_id' => $down, 'name' => 'down', 'reason' => 'offline']], $this->skipped($result));
    }

    public function testWithoutAnyReadingNodesAreRankedByTheirAllocatedShare(): void
    {
        $heavy = $this->node(['name' => 'heavy', 'memory' => 16384]);
        $light = $this->node(['name' => 'light', 'memory' => 16384]);
        foreach ([$heavy, $light] as $n) {
            $this->allocations($n, 2);
        }
        $this->server($heavy, 12000, 100000);
        $this->server($light, 2000, 20000);
        $result = NodePlacementService::place(1024, 1000, $this->locationId);

        $this->assertSame([$light, $heavy], array_column($result['ranked'], 'node_id'));
        $this->assertSame('allocation', $result['node']['source']);
    }

    public function testMountsThatAreLimitedToOtherNodesRuleANodeOut(): void
    {
        $a = $this->node(['name' => 'a']);
        $b = $this->node(['name' => 'b']);
        foreach ([$a, $b] as $n) {
            $this->allocations($n, 2);
        }
        $mountId = (int) $this->insertRow('featherpanel_mounts', ['name' => 'm-' . bin2hex(random_bytes(3)), 'source' => '/srv/a', 'target' => '/mnt/a'])['id'];
        $this->pdo->prepare('INSERT INTO featherpanel_mountables (mount_id, mountable_type, mountable_id) VALUES (?, ?, ?)')->execute([$mountId, 'node', $b]);
        $this->created['featherpanel_mounts'][] = $mountId;

        $result = NodePlacementService::place(512, 512, $this->locationId, null, [$mountId]);

        $this->assertSame($b, $result['node']['node_id']);
        $this->assertSame('mounts', $this->skipped($result)[0]['reason']);
    }

    public function testSettings(): void
    {
        $config = App::getInstance(true)->getConfig();
        $config->setSetting(ConfigInterface::SERVER_AUTO_NODE_ENABLED, 'true');
        $config->setSetting(ConfigInterface::SERVER_AUTO_NODE_DEFAULT, 'true');
        $this->assertTrue(NodePlacementService::isEnabled());
        $this->assertTrue(NodePlacementService::isDefault());

        $config->setSetting(ConfigInterface::SERVER_AUTO_NODE_ENABLED, 'false');
        $this->assertFalse(NodePlacementService::isEnabled());
        $this->assertFalse(NodePlacementService::isDefault(), 'auto cannot be the default while it is turned off');

        $config->setSetting(ConfigInterface::SERVER_AUTO_NODE_METRICS_MAX_AGE, '5');
        $this->assertSame(NodePlacementService::MIN_METRICS_AGE, NodePlacementService::maxMetricsAge());
        $config->setSetting(ConfigInterface::SERVER_AUTO_NODE_METRICS_MAX_AGE, 'nonsense');
        $this->assertSame(NodePlacementService::DEFAULT_MAX_METRICS_AGE, NodePlacementService::maxMetricsAge());
        $config->setSetting(ConfigInterface::SERVER_AUTO_NODE_METRICS_MAX_AGE, '120');
        $this->assertSame(120, NodePlacementService::maxMetricsAge());
    }

    public function testThePlacementLockAllowsOnePlacerAtATime(): void
    {
        $name = 'featherpanel_test_lock_' . bin2hex(random_bytes(4));
        $other = new \PDO(
            'mysql:host=' . App::env('DATABASE_HOST', '127.0.0.1') . ';port=' . App::env('DATABASE_PORT', '3306') . ';dbname=' . App::env('DATABASE_DATABASE', ''),
            (string) App::env('DATABASE_USER', ''),
            (string) App::env('DATABASE_PASSWORD', ''),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
        );

        $first = PlacementLock::acquire($this->pdo, $name, 0);
        $this->assertNotNull($first);
        $this->assertNull(PlacementLock::acquire($other, $name, 0), 'a second connection cannot take a held lock');

        $first->release();
        $second = PlacementLock::acquire($other, $name, 0);
        $this->assertNotNull($second, 'the lock is free again after release');
        $second = null; // destruct releases
        $this->assertNotNull(PlacementLock::acquire($this->pdo, $name, 0), 'destroying the lock object releases it');
    }

    public function testPreviewEndpointReportsTheChoiceAndRefusesWhenTurnedOff(): void
    {
        $config = App::getInstance(true)->getConfig();
        $config->setSetting(ConfigInterface::SERVER_AUTO_NODE_ENABLED, 'true');
        $quiet = $this->node(['name' => 'quiet']);
        $loud = $this->node(['name' => 'loud']);
        $quietAllocations = $this->allocations($quiet, 2);
        $this->allocations($loud, 2);
        $this->health($quiet, 5, 0.1, 0.1);
        $this->health($loud, 70, 0.7, 0.7);

        $controller = new ServersController();
        $response = $controller->placementPreview($this->authenticatedRequest(Request::create('/', 'GET', ['memory' => 1024, 'disk' => 2048, 'location_id' => $this->locationId])));
        $this->assertSame(200, $response->getStatusCode());
        $body = json_decode((string) $response->getContent(), true);
        $this->assertSame($quiet, $body['data']['node']['node_id']);
        $this->assertSame($quietAllocations[0], $body['data']['allocation']['id']);
        $this->assertSame([$quiet, $loud], array_column($body['data']['ranked'], 'node_id'));
        $this->assertArrayNotHasKey('daemon_token', $body['data']['node']);

        $bad = $controller->placementPreview($this->authenticatedRequest(Request::create('/', 'GET', ['memory' => 'lots'])));
        $this->assertSame(400, $bad->getStatusCode());
        $badIds = $controller->placementPreview($this->authenticatedRequest(Request::create('/', 'GET', ['node_ids' => '1,abc'])));
        $this->assertSame(400, $badIds->getStatusCode());

        $config->setSetting(ConfigInterface::SERVER_AUTO_NODE_ENABLED, 'false');
        $off = $controller->placementPreview($this->authenticatedRequest(Request::create('/', 'GET', ['memory' => 1024])));
        $this->assertSame(400, $off->getStatusCode());
        $this->assertSame('AUTO_NODE_DISABLED', json_decode((string) $off->getContent(), true)['error_code']);
    }

    public function testCreateWithAutoNodeIsRefusedWhileTheSettingIsOffAndFailsCleanlyWhenNothingFits(): void
    {
        $config = App::getInstance(true)->getConfig();
        $owner = $this->insertRow('featherpanel_users', ['username' => 'pl' . bin2hex(random_bytes(4)), 'email' => bin2hex(random_bytes(5)) . '@example.test', 'uuid' => UUIDUtils::generateV4()]);
        $this->created['featherpanel_users'][] = (int) $owner['id'];
        $body = [
            'owner_id' => (int) $owner['id'], 'node_id' => 'auto', 'location_id' => $this->locationId, 'name' => 'x', 'memory' => 1024, 'swap' => 0,
            'disk' => 2048, 'io' => 500, 'cpu' => 0, 'realms_id' => 1, 'spell_id' => 1, 'startup' => 'x', 'image' => 'x',
        ];
        $controller = new ServersController();
        $request = fn (array $b): Request => $this->authenticatedRequest(Request::create('/', 'PUT', [], [], [], ['CONTENT_TYPE' => 'application/json'], (string) json_encode($b)));

        $config->setSetting(ConfigInterface::SERVER_AUTO_NODE_ENABLED, 'false');
        $off = $controller->create($request($body));
        $this->assertSame(400, $off->getStatusCode());
        $this->assertSame('AUTO_NODE_DISABLED', json_decode((string) $off->getContent(), true)['error_code']);

        $config->setSetting(ConfigInterface::SERVER_AUTO_NODE_ENABLED, 'true');
        $none = $controller->create($request($body)); // the location has no node at all
        $this->assertSame(422, $none->getStatusCode());
        $this->assertSame('NO_NODE_AVAILABLE', json_decode((string) $none->getContent(), true)['error_code']);

        $badPool = $controller->create($request($body + ['node_ids' => ['1', 'x']]));
        $this->assertSame(400, $badPool->getStatusCode());
    }

    private function authenticatedRequest(Request $request): Request
    {
        $request->attributes->set('user', $this->testUser);

        return $request;
    }

    /**
     * Nodes skipped for a reason other than "different location" (other tests and panels leave nodes behind).
     *
     * @param array{excluded: array<int, array{node_id: int, name: string, reason: string}>} $result
     *
     * @return array<int, array{node_id: int, name: string, reason: string}>
     */
    private function skipped(array $result): array
    {
        return array_values(array_filter($result['excluded'], static fn (array $row): bool => $row['reason'] !== 'location'));
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function node(array $overrides = []): int
    {
        $row = array_merge([
            'location_id' => $this->locationId,
            'fqdn' => 'placement-test.invalid',
            'memory' => 32768,
            'memory_overallocate' => 0,
            'disk' => 500000,
            'disk_overallocate' => 0,
            'maintenance_mode' => 0,
            'daemon_token_id' => App::getInstance(true)->encryptValue('id'),
            'daemon_token' => App::getInstance(true)->encryptValue('token'),
        ], $overrides);

        return (int) $this->insertRow('featherpanel_nodes', $row)['id'];
    }

    /**
     * @return int[] allocation ids, lowest port first
     */
    private function allocations(int $nodeId, int $count): array
    {
        $ids = [];
        for ($i = 0; $i < $count; ++$i) {
            $ids[] = (int) $this->insertRow('featherpanel_allocations', ['node_id' => $nodeId, 'ip' => '10.99.0.1', 'port' => 30000 + $i + ($nodeId % 1000) * 10, 'server_id' => null])['id'];
        }

        return $ids;
    }

    private function server(int $nodeId, int $memory, int $disk): int
    {
        return (int) $this->insertRow('featherpanel_servers', ['node_id' => $nodeId, 'memory' => $memory, 'disk' => $disk])['id'];
    }

    private function health(int $nodeId, float $cpu, float $memFraction, float $diskFraction, int $ageSeconds = 5, bool $online = true): void
    {
        $this->pdo->prepare('INSERT INTO featherpanel_node_health (node_id, online, last_checked_at, cpu_percent, memory_used, memory_total, disk_used, disk_total)
            VALUES (:id, :online, NOW() - INTERVAL :age SECOND, :cpu, :mu, :mt, :du, :dt)
            ON DUPLICATE KEY UPDATE online = VALUES(online), last_checked_at = VALUES(last_checked_at), cpu_percent = VALUES(cpu_percent),
                memory_used = VALUES(memory_used), memory_total = VALUES(memory_total), disk_used = VALUES(disk_used), disk_total = VALUES(disk_total)')->execute([
            'id' => $nodeId,
            'online' => $online ? 1 : 0,
            'age' => $ageSeconds,
            'cpu' => $cpu,
            'mu' => (int) ($memFraction * 32 * self::GB),
            'mt' => 32 * self::GB,
            'du' => (int) ($diskFraction * 500 * self::GB),
            'dt' => 500 * self::GB,
        ]);
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function insertRow(string $table, array $row): array
    {
        foreach ($this->pdo->query('SHOW COLUMNS FROM ' . $table)->fetchAll(\PDO::FETCH_ASSOC) as $col) {
            $field = (string) $col['Field'];
            if (array_key_exists($field, $row) || str_contains((string) $col['Extra'], 'auto')) {
                continue;
            }
            if ($field === 'uuid') {
                $row[$field] = UUIDUtils::generateV4();

                continue;
            }
            if ($field === 'uuidShort') {
                $row[$field] = bin2hex(random_bytes(4));

                continue;
            }
            if ($col['Null'] === 'YES' || $col['Default'] !== null) {
                continue;
            }
            $type = (string) $col['Type'];
            if (preg_match('/int|decimal|float|double/', $type)) {
                $row[$field] = random_int(100000, 999999);
            } elseif (str_starts_with($type, 'enum')) {
                $row[$field] = trim(explode(',', substr($type, 5))[0], "')");
            } elseif (str_contains($type, 'json') || str_contains($type, 'text')) {
                $row[$field] = '[]';
            } else {
                $row[$field] = 'test-' . bin2hex(random_bytes(4));
            }
        }
        $this->pdo->exec('SET FOREIGN_KEY_CHECKS=0');
        $columns = implode(',', array_map(static fn (string $c): string => '`' . $c . '`', array_keys($row)));
        $this->pdo->prepare('INSERT INTO ' . $table . ' (' . $columns . ') VALUES (' . implode(',', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));
        $id = (int) $this->pdo->lastInsertId();
        $this->pdo->exec('SET FOREIGN_KEY_CHECKS=1');
        $this->created[$table][] = $id;

        $stored = $this->pdo->query('SELECT * FROM ' . $table . ' WHERE id = ' . $id)->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($stored);

        return $stored;
    }
}
