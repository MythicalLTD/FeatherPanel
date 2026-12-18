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

namespace Tests\PanelExtras;

require_once __DIR__ . '/PanelFixture.php';

use App\Chat\Database;
use App\Chat\UserServerGroup;
use PHPUnit\Framework\TestCase;
use App\Controllers\User\Dashboard\ServerGroupsController;

/**
 * Dashboard server groups stored on the panel.
 */
final class ServerGroupsTest extends TestCase
{
    use PanelFixture;

    private const MIGRATION = '2026-12-11.23.42-user-server-groups.sql';

    protected function setUp(): void
    {
        $this->bootPanel([self::MIGRATION]);
        $this->makeUser('alice');
        $this->makeUser('bob');
    }

    protected function tearDown(): void
    {
        $this->cleanupPanel();
    }

    public function testMigrationCanRunAgain(): void
    {
        Database::getPdoConnection()->exec((string) file_get_contents(__DIR__ . '/../../storage/migrations/' . self::MIGRATION));
        $this->assertTrue(Database::tableExists('featherpanel_user_server_groups'));
        $this->assertTrue(Database::tableExists('featherpanel_user_server_group_items'));
    }

    public function testCrudAssignmentsAndIsolation(): void
    {
        $a1 = $this->makeServer('a1', 'alice');
        $a2 = $this->makeServer('a2', 'alice');
        $b1 = $this->makeServer('b1', 'bob');
        $c = new ServerGroupsController();

        [$status, $body] = $this->call($c->store($this->req('alice', ['name' => '  Survival   SMP ', 'color' => '#22c55e', 'servers' => [$a1['uuidShort']]])));
        $this->assertSame(201, $status, json_encode($body));
        $smp = $body['data']['group'];
        $this->assertSame('Survival SMP', $smp['name']);
        $this->assertSame('#22c55e', $smp['color']);
        $this->assertSame([$a1['uuidShort']], $smp['server_uuids']);
        $this->assertArrayNotHasKey('user_id', $smp);

        [$status, $body] = $this->call($c->store($this->req('alice', ['name' => 'Minigames'])));
        $this->assertSame(201, $status);
        $mini = $body['data']['group'];
        $this->assertNull($mini['color']);
        $this->assertSame(1, $mini['sort_order']);

        // Attach by uuidShort or full uuid, duplicates are ignored.
        $this->assertSame(200, $this->call($c->attach($this->req('alice', ['server' => $a2['uuid']]), $mini['id']))[0]);
        [$status, $body] = $this->call($c->attach($this->req('alice', ['server' => $a2['uuidShort']]), $mini['id']));
        $this->assertSame([$a2['uuidShort']], $body['data']['group']['server_uuids']);

        // A server can live in several groups.
        [$status, $body] = $this->call($c->setServers($this->req('alice', ['servers' => [$a2['uuidShort'], $a1['uuidShort']]]), $smp['id']));
        $this->assertSame(200, $status);
        $this->assertSame([$a2['uuidShort'], $a1['uuidShort']], $body['data']['group']['server_uuids']);

        // Servers the user cannot access cannot be added.
        $this->assertSame(404, $this->call($c->attach($this->req('alice', ['server' => $b1['uuidShort']]), $mini['id']))[0]);
        $this->assertSame(404, $this->call($c->setServers($this->req('alice', ['servers' => [$a1['uuidShort'], $b1['uuidShort']]]), $smp['id']))[0]);
        $this->assertSame(2, UserServerGroup::serverCount($smp['id']), 'a rejected replace keeps the old list');
        $this->assertSame(422, $this->call($c->setServers($this->req('alice', ['servers' => [123]]), $smp['id']))[0]);

        // Other users never see or touch the groups.
        [$status, $body] = $this->call($c->index($this->req('bob')));
        $this->assertSame([], $body['data']['groups']);
        $this->assertSame(404, $this->call($c->update($this->req('bob', ['name' => 'mine']), $smp['id']))[0]);
        $this->assertSame(404, $this->call($c->destroy($this->req('bob'), $smp['id']))[0]);
        $this->assertSame(404, $this->call($c->attach($this->req('bob', ['server' => $b1['uuidShort']]), $smp['id']))[0]);

        // Rename, recolor, clear color and validation.
        [$status, $body] = $this->call($c->update($this->req('alice', ['name' => 'SMP', 'color' => '']), $smp['id']));
        $this->assertSame(200, $status);
        $this->assertSame('SMP', $body['data']['group']['name']);
        $this->assertNull($body['data']['group']['color']);
        $this->assertSame(422, $this->call($c->update($this->req('alice', ['name' => str_repeat('n', 101)]), $smp['id']))[0]);
        $this->assertSame(422, $this->call($c->update($this->req('alice', ['color' => 'red; background:url(x)']), $smp['id']))[0]);
        $this->assertSame(422, $this->call($c->store($this->req('alice', ['name' => ''])))[0]);

        // Reorder.
        [$status, $body] = $this->call($c->reorder($this->req('alice', ['ids' => [$mini['id'], $smp['id']]])));
        $this->assertSame(200, $status);
        $this->assertSame([$mini['id'], $smp['id']], array_column($body['data']['groups'], 'id'));
        $this->assertSame(422, $this->call($c->reorder($this->req('alice', ['ids' => ['x']])))[0]);

        // Detach and delete.
        [$status, $body] = $this->call($c->detach($this->req('alice'), $smp['id'], $a2['uuidShort']));
        $this->assertSame([$a1['uuidShort']], $body['data']['group']['server_uuids']);
        $this->assertSame(200, $this->call($c->destroy($this->req('alice'), $mini['id']))[0]);
        [$status, $body] = $this->call($c->index($this->req('alice')));
        $this->assertSame(['SMP'], array_column($body['data']['groups'], 'name'));

        // Deleting a server removes it from groups; deleting the user removes the groups.
        Database::getPdoConnection()->prepare('DELETE FROM featherpanel_servers WHERE id = :id')->execute(['id' => $a1['id']]);
        $this->assertSame(0, UserServerGroup::serverCount($smp['id']));
        Database::getPdoConnection()->prepare('DELETE FROM featherpanel_servers WHERE id = :id')->execute(['id' => $a2['id']]);
        Database::getPdoConnection()->prepare('DELETE FROM featherpanel_users WHERE id = :id')->execute(['id' => $this->users['alice']['id']]);
        $this->assertSame(0, UserServerGroup::countForUser((int) $this->users['alice']['id']));
    }

    public function testGroupLimit(): void
    {
        $c = new ServerGroupsController();
        for ($i = 0; $i < UserServerGroup::MAX_GROUPS; ++$i) {
            UserServerGroup::create((int) $this->users['bob']['id'], 'g' . $i, null);
        }
        [$status, $body] = $this->call($c->store($this->req('bob', ['name' => 'one more'])));
        $this->assertSame(422, $status);
        $this->assertSame('SERVER_GROUP_LIMIT', $body['error_code']);
    }
}
