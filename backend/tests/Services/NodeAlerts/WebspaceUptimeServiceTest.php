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

namespace App\Tests\Services\NodeAlerts;

use App\App;
use App\Chat\Database;
use PHPUnit\Framework\TestCase;
use App\Services\NodeAlerts\NodeAlertPolicy;
use Symfony\Component\HttpFoundation\Request;
use App\Controllers\Admin\NodeAlertsController;
use App\Services\NodeAlerts\WebspaceUptimeService;
use App\Controllers\Admin\WebspaceUptimeController;

/**
 * Uptime rounds against the database with a faked daemon; every change is rolled back.
 */
class WebspaceUptimeServiceTest extends TestCase
{
    private const SITE = 'aaaaaaaa-0000-4000-8000-00000000f001';
    private const ADMIN = 'aaaaaaaa-0000-4000-8000-00000000f002';

    private \PDO $pdo;
    private int $nodeId;
    private int $siteId;
    private int $adminId;
    private int $round = 0;

    /** @var array<string, mixed>|null null = node unreachable */
    private ?array $entry = [];

    protected function setUp(): void
    {
        App::getInstance(false, false, true);
        $this->pdo = Database::getPdoConnection();
        $this->pdo->beginTransaction();
        $location = $this->insert('locations', ['name' => 'uptime-test']);
        $this->nodeId = $this->insert('web_nodes', ['uuid' => 'aaaaaaaa-0000-4000-8000-00000000f003', 'name' => 'uptime-node', 'location_id' => $location, 'fqdn' => 'uptime.test', 'daemon_token_id' => 'uptime-test', 'daemon_token' => 'x']);
        $plate = $this->insert('webplates', ['uuid' => 'aaaaaaaa-0000-4000-8000-00000000f004', 'name' => 'uptime-plate']);
        $this->siteId = $this->insert('webspaces', ['uuid' => self::SITE, 'uuidShort' => 'uptimets', 'name' => 'uptime-site', 'web_node_id' => $this->nodeId, 'webplate_id' => $plate, 'domains' => '["shop.test"]', 'status' => 'installed']);
        $role = $this->insert('roles', ['name' => 'uptime-role', 'display_name' => 'uptime', 'color' => '#fff']);
        $this->insert('permissions', ['role_id' => $role, 'permission' => 'admin.webspaces.view']);
        $this->insert('permissions', ['role_id' => $role, 'permission' => 'admin.web_nodes.view']);
        $this->adminId = $this->insert('users', ['username' => 'uptime-admin', 'first_name' => 'a', 'last_name' => 'b', 'email' => 'uptime@example.test', 'password' => 'x', 'uuid' => self::ADMIN, 'remember_token' => 'uptime-test', 'role_id' => $role]);
        $this->policy([]);
        WebspaceUptimeService::$prober = fn (array $nodes): array => [$this->nodeId => [
            'online' => $this->entry !== null,
            'supported' => true,
            'entries' => $this->entry === null ? [] : [$this->entry + ['uuid' => self::SITE, 'checked_at' => 'round-' . $this->round]],
            'error' => $this->entry === null ? 'refused' : null,
        ]];
    }

    protected function tearDown(): void
    {
        WebspaceUptimeService::$prober = null;
        NodeAlertPolicy::flush();
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    public function testSiteIsAlertedOnceAfterTheThresholdAndRecovers(): void
    {
        $down = ['ok' => false, 'http_code' => 500, 'error' => 'http_error'];
        $this->check(['ok' => true, 'http_code' => 200, 'response_time_ms' => 12]);
        $this->check($down);
        $this->check($down);
        $this->assertSame([], $this->alerts());

        $this->check($down);
        $this->check($down);
        $this->assertSame([['webspace_down', 'open', 'Website uptime-site is down (HTTP 500)']], $this->alerts());
        $this->assertSame(['triggered'], $this->inbox());

        $this->check(['ok' => true, 'http_code' => 200]);
        $this->assertSame('resolved', $this->alerts()[0][1]);
        $this->assertSame(['triggered', 'resolved'], $this->inbox());

        $item = $this->list()['items'][0];
        $this->assertSame('up', $item['state']);
        $this->assertSame('shop.test', $item['domain']);
        $this->assertNull($item['down_since']);
        $this->assertSame(33.33, $item['uptime_7d']);
        $this->assertSame(33.33, $item['uptime_30d']);
    }

    public function testTheSameResultIsCountedOnce(): void
    {
        $this->entry = ['ok' => false, 'error' => 'timeout'];
        for ($i = 0; $i < 5; ++$i) {
            (new WebspaceUptimeService())->evaluate();
        }
        $this->assertSame([], $this->alerts());
        $this->assertSame(1, (int) $this->pdo->query('SELECT down_checks FROM featherpanel_webspace_uptime_daily WHERE webspace_id = ' . $this->siteId)->fetchColumn());
    }

    public function testStoppingASiteOnPurposeClosesItsAlertAndDoesNotCount(): void
    {
        for ($i = 0; $i < 3; ++$i) {
            $this->check(['ok' => false, 'error' => 'container_stopped', 'expected_state' => 'running']);
        }
        $this->assertSame('open', $this->alerts()[0][1]);
        $this->check(['ok' => null, 'expected_state' => 'stopped']);
        $this->assertSame('resolved', $this->alerts()[0][1]);
        $item = $this->list()['items'][0];
        $this->assertSame('paused', $item['state']);
        $this->assertEquals(0, $item['uptime_7d']);
    }

    public function testUnreachableNodeRaisesOneAlertAndKeepsTheSiteState(): void
    {
        $this->check(['ok' => true, 'http_code' => 200]);
        for ($i = 0; $i < 4; ++$i) {
            $this->check(null);
        }
        $this->assertSame([['web_node_down', 'open', 'Web node uptime-node is not responding']], $this->alerts());
        $data = $this->list();
        $this->assertSame('up', $data['items'][0]['state']);
        $this->assertContains('uptime-node', $data['offline_nodes']);
        $this->check(['ok' => true, 'http_code' => 200]);
        $this->assertSame('resolved', $this->alerts()[0][1]);
    }

    public function testDeletedSiteDoesNotLeaveAnOpenAlert(): void
    {
        for ($i = 0; $i < 3; ++$i) {
            $this->check(['ok' => false, 'error' => 'timeout']);
        }
        $this->pdo->exec('DELETE FROM featherpanel_webspaces WHERE id = ' . $this->siteId);
        $this->check(['ok' => false, 'error' => 'timeout']);
        $this->assertSame('resolved', $this->alerts()[0][1]);
    }

    public function testAlertsCanBeTurnedOffWhileUptimeIsStillCounted(): void
    {
        $this->policy(['webspace_down_enabled' => false]);
        for ($i = 0; $i < 4; ++$i) {
            $this->check(['ok' => false, 'error' => 'timeout']);
        }
        $this->assertSame([], $this->alerts());
        $this->assertSame('down', $this->list()['items'][0]['state']);
    }

    public function testWebsiteAlertsAreHiddenWithoutTheWebspacePermission(): void
    {
        for ($i = 0; $i < 3; ++$i) {
            $this->check(['ok' => false, 'error' => 'timeout']);
        }
        $id = (int) $this->pdo->query('SELECT MAX(id) FROM featherpanel_node_alerts')->fetchColumn();
        $history = fn (): array => array_column(json_decode((string) (new NodeAlertsController())->history($this->request())->getContent(), true)['data']['items'], 'id');
        $this->assertContains($id, $history());

        $role = $this->insert('roles', ['name' => 'uptime-none', 'display_name' => 'none', 'color' => '#fff']);
        $this->pdo->exec('UPDATE featherpanel_users SET role_id = ' . $role . ' WHERE id = ' . $this->adminId);
        $this->insert('permissions', ['role_id' => $role, 'permission' => 'admin.nodes.view']);
        $this->assertNotContains($id, $history());
        $this->assertSame(404, (new NodeAlertsController())->resolve($this->request(), $id)->getStatusCode());
    }

    private function check(?array $entry): void
    {
        ++$this->round;
        $this->entry = $entry;
        (new WebspaceUptimeService())->evaluate();
    }

    private function policy(array $changes): void
    {
        (new \ReflectionProperty(NodeAlertPolicy::class, 'cache'))->setValue(null, NodeAlertPolicy::normalize($changes));
    }

    private function request(array $query = []): Request
    {
        $request = new Request($query);
        $request->attributes->set('user', $this->pdo->query('SELECT * FROM featherpanel_users WHERE id = ' . $this->adminId)->fetch(\PDO::FETCH_ASSOC));

        return $request;
    }

    private function list(): array
    {
        return json_decode((string) (new WebspaceUptimeController())->index($this->request(['search' => 'shop.test']))->getContent(), true)['data'];
    }

    private function alerts(): array
    {
        return $this->pdo->query('SELECT type, status, message FROM featherpanel_node_alerts WHERE web_node_id = ' . $this->nodeId . ' ORDER BY id')->fetchAll(\PDO::FETCH_NUM);
    }

    private function inbox(): array
    {
        $rows = $this->pdo->query('SELECT data FROM featherpanel_user_notifications WHERE user_id = ' . $this->adminId . ' ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN);

        return array_map(static fn (string $row): string => json_decode($row, true)['state'], $rows);
    }

    private function insert(string $table, array $row): int
    {
        $columns = array_keys($row);
        $this->pdo->prepare('INSERT INTO featherpanel_' . $table . ' (`' . implode('`, `', $columns) . '`) VALUES (:' . implode(', :', $columns) . ')')->execute($row);

        return (int) $this->pdo->lastInsertId();
    }
}
