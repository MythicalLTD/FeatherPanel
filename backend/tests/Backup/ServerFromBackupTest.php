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

use App\App;
use App\Chat\Node;
use App\Chat\User;
use App\Chat\Realm;
use App\Chat\Spell;
use App\Chat\Backup;
use App\Chat\Server;
use App\Chat\Location;
use App\Chat\MailList;
use App\Chat\MailQueue;
use App\Chat\Allocation;
use App\Plugins\PluginEvents;
use PHPUnit\Framework\TestCase;
use App\Chat\ServerBackupRestore;
use App\Controllers\Admin\ServersController;
use App\Services\Backup\BackupServerSnapshot;
use Symfony\Component\HttpFoundation\Request;
use App\Services\Backup\ServerFromBackupService;
use App\Controllers\Admin\ServerBackupsController;
use App\Controllers\User\Backup\KeptBackupsController;
use App\Controllers\User\Server\ServerBackupController;
use App\Controllers\Wings\Backup\WingsBackupController;
use App\Controllers\Wings\Server\WingsServerInstallController;

/**
 * Keeping backups when a server is deleted and creating a new server from one, against a
 * stand-in Wings that records every request.
 */
class ServerFromBackupTest extends TestCase
{
    /** @var resource|null */
    private static $wings;
    private static int $wingsPort = 0;
    private static string $routerFile = '';
    private static string $logFile = '';

    private PDO $pdo;
    private array $admin;
    private array $cleanup = ['users' => [], 'servers' => [], 'allocations' => [], 'nodes' => [], 'spells' => [], 'realms' => [], 'locations' => [], 'backups' => []];
    private mixed $savedEventManager = null;

    public static function setUpBeforeClass(): void
    {
        $dir = sys_get_temp_dir();
        self::$logFile = $dir . '/fp-fake-wings-sfb-' . getmypid() . '.log';
        self::$routerFile = $dir . '/fp-fake-wings-sfb-' . getmypid() . '.php';
        $log = var_export(self::$logFile, true);
        file_put_contents(self::$routerFile, <<<PHP
<?php
\$uri = \$_SERVER['REQUEST_URI'] ?? '';
file_put_contents({$log}, json_encode(['method' => \$_SERVER['REQUEST_METHOD'] ?? '', 'uri' => \$uri, 'body' => file_get_contents('php://input')]) . "\\n", FILE_APPEND | LOCK_EX);
header('Content-Type: application/json');
if (str_starts_with(\$uri, '/api/system')) {
    echo json_encode(['version' => 'test', 'features' => ['backup_restore_from_source' => true, 'keep_backups_on_delete' => true]]);
    return;
}
http_response_code(202);
echo '{}';
PHP);
        $sock = stream_socket_server('tcp://127.0.0.1:0');
        self::$wingsPort = (int) substr(strrchr(stream_socket_get_name($sock, false), ':'), 1);
        fclose($sock);
        self::$wings = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::$wingsPort, self::$routerFile],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes
        );
        for ($i = 0; $i < 50; ++$i) {
            $c = @fsockopen('127.0.0.1', self::$wingsPort, $errno, $errstr, 0.1);
            if ($c) {
                fclose($c);
                break;
            }
            usleep(100000);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$wings)) {
            proc_terminate(self::$wings);
            proc_close(self::$wings);
        }
        @unlink(self::$routerFile);
        @unlink(self::$logFile);
    }

    protected function setUp(): void
    {
        $app = new App(false, false, true);
        $this->pdo = $app->getDatabase()->getPdo();
        global $eventManager;
        $this->savedEventManager = $eventManager ?? null;
        $eventManager = new PluginEvents();
        @file_put_contents(self::$logFile, '');

        $uuid = $this->uuid();
        $this->assertNotFalse(User::createUser([
            'uuid' => $uuid,
            'username' => 'sfbadmin' . bin2hex(random_bytes(3)),
            'first_name' => 'Backup',
            'last_name' => 'Admin',
            'email' => 'sfbadmin' . bin2hex(random_bytes(3)) . '@example.com',
            'password' => password_hash('TestPassword123', PASSWORD_BCRYPT),
            'role_id' => 4,
        ]));
        $this->cleanup['users'][] = $uuid;
        $this->admin = User::getUserByUuid($uuid);
    }

    protected function tearDown(): void
    {
        global $eventManager;
        $eventManager = $this->savedEventManager;
        foreach ($this->cleanup['backups'] as $uuid) {
            $this->pdo->prepare('DELETE FROM featherpanel_server_backups WHERE uuid = ?')->execute([$uuid]);
        }
        foreach ($this->cleanup['servers'] as $id) {
            Server::hardDeleteServer($id);
        }
        $tables = ['allocations' => 'featherpanel_allocations', 'nodes' => 'featherpanel_nodes', 'spells' => 'featherpanel_spells', 'realms' => 'featherpanel_realms', 'locations' => 'featherpanel_locations'];
        foreach ($tables as $key => $table) {
            foreach ($this->cleanup[$key] as $id) {
                $this->pdo->prepare('DELETE FROM ' . $table . ' WHERE id = ?')->execute([$id]);
            }
        }
        foreach ($this->cleanup['users'] as $uuid) {
            $user = User::getUserByUuid($uuid);
            if ($user) {
                MailList::deleteAllMailListsByUserId($uuid);
                MailQueue::deleteAllMailQueueByUserId($uuid);
                User::hardDeleteUser((int) $user['id']);
            }
        }
    }

    public function testSnapshotRoundTripAndRejectsJunk(): void
    {
        $encoded = BackupServerSnapshot::encode(['version' => BackupServerSnapshot::VERSION, 'server' => ['memory' => 512]]);
        $this->assertNotNull($encoded);
        $decoded = BackupServerSnapshot::decode($encoded);
        $this->assertSame(512, $decoded['server']['memory'] ?? null);
        $this->assertNull(BackupServerSnapshot::decode(null));
        $this->assertNull(BackupServerSnapshot::decode(''));
        $this->assertNull(BackupServerSnapshot::decode('not json'));
        $this->assertNull(BackupServerSnapshot::decode('[1,2,3]'));
    }

    public function testServerIsCreatedFromAKeptBackupAndTheFilesAreRestored(): void
    {
        $env = $this->environment();
        $source = $this->createServer($env, $env['allocations'][0]);
        $backup = $this->createBackup($source);

        // The stored settings come from the server the backup was made of.
        $this->assertSame($source['uuid'], $backup['source_server_uuid']);
        $this->assertSame((int) $source['node_id'], (int) $backup['node_id']);
        $this->assertNotNull(BackupServerSnapshot::decode($backup['server_snapshot']));

        // Delete the server and keep its backups.
        $request = Request::create('/api/admin/servers/' . $source['id'] . '?keep_backups=1', 'DELETE');
        $request->attributes->set('user', $this->admin);
        $response = (new ServersController())->delete($request, (int) $source['id']);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $this->assertNull(Server::getServerById((int) $source['id']));
        $this->assertTrue($this->wingsSaw('DELETE', '/api/servers/' . $source['uuid'] . '?keep_backups=1'));

        $kept = Backup::getBackupByUuid($backup['uuid']);
        $this->assertNotNull($kept, 'kept backup must survive the server delete');
        $this->assertNull($kept['server_id']);
        $this->assertNotEmpty($kept['kept_at']);
        $this->assertTrue(ServerFromBackupService::isKept($kept));

        // The admin backup browser lists it and offers the stored settings.
        $request = Request::create('/api/admin/server-backups', 'GET', ['scope' => 'kept', 'search' => $source['name']]);
        $request->attributes->set('user', $this->admin);
        $list = json_decode((string) (new ServerBackupsController())->index($request)->getContent(), true);
        $this->assertContains($backup['uuid'], array_column($list['data']['backups'] ?? [], 'uuid'), json_encode($list));

        $request = Request::create('/api/admin/server-backups/' . $backup['uuid'], 'GET');
        $request->attributes->set('user', $this->admin);
        $show = json_decode((string) (new ServerBackupsController())->show($request, $backup['uuid'])->getContent(), true);
        $this->assertSame('backup', $show['data']['settings']['source'] ?? null, json_encode($show));
        $this->assertSame($env['spell_id'], (int) ($show['data']['settings']['prefill']['spell_id'] ?? 0));
        $this->assertSame([(int) $source['node_id']], array_map('intval', array_column($show['data']['allowed_nodes'] ?? [], 'id')));

        // Create a new server from it.
        [$status, $data] = $this->createServerViaApi($env, $env['allocations'][1], ['restore_backup_uuid' => $backup['uuid']]);
        $this->assertSame(201, $status, json_encode($data));
        $target = Server::getServerById((int) $data['data']['server_id']);
        $this->assertNotNull($target);
        $create = $this->wingsRequest('POST', '/api/servers');
        $this->assertNotNull($create);
        $createBody = json_decode($create['body'], true);
        // Wings reads skip_egg_scripts from the server configuration on the panel.
        $this->assertSame(1, (int) $target['skip_scripts']);
        $this->assertFalse((bool) ($createBody['start_on_completion'] ?? true), $create['body']);

        $restore = ServerBackupRestore::latestForServer((int) $target['id']);
        $this->assertNotNull($restore);
        $this->assertSame(ServerBackupRestore::STATUS_PENDING, $restore['status']);

        // Wings reports the (skipped) install: the restore is sent with the source server.
        $response = (new WingsServerInstallController())->postServerInstall($this->wingsRequestFor($env, '/api/remote/servers/' . $target['uuid'] . '/install', ['successful' => true, 'reinstall' => false]), $target['uuid']);
        $this->assertSame(204, $response->getStatusCode(), (string) $response->getContent());
        $sent = $this->wingsRequest('POST', '/api/servers/' . $target['uuid'] . '/backup/' . $backup['uuid'] . '/restore');
        $this->assertNotNull($sent, 'restore must be sent to Wings');
        $sentBody = json_decode($sent['body'], true);
        $this->assertSame($source['uuid'], $sentBody['source_server'] ?? null);
        $this->assertTrue((bool) ($sentBody['truncate_directory'] ?? false));
        $this->assertSame(ServerBackupRestore::STATUS_RUNNING, ServerBackupRestore::latestForServer((int) $target['id'])['status']);
        $this->assertSame('restoring_backup', Server::getServerById((int) $target['id'])['status']);

        // A second install report does not send the restore again.
        (new WingsServerInstallController())->postServerInstall($this->wingsRequestFor($env, '/api/remote/servers/' . $target['uuid'] . '/install', ['successful' => true]), $target['uuid']);
        $this->assertCount(1, $this->wingsRequests('POST', '/api/servers/' . $target['uuid'] . '/backup/' . $backup['uuid'] . '/restore'));
        // ...and does not end the running restore either.
        $this->assertSame('restoring_backup', Server::getServerById((int) $target['id'])['status']);

        // A kept backup that is still being restored cannot be deleted.
        $request = Request::create('/api/admin/server-backups/' . $backup['uuid'], 'DELETE');
        $request->attributes->set('user', $this->admin);
        $this->assertSame(409, (new ServerBackupsController())->delete($request, $backup['uuid'])->getStatusCode());

        // Wings reports the restore for the new server.
        $response = (new WingsBackupController())->reportBackupRestoration($this->wingsRequestFor($env, '/api/remote/backups/' . $backup['uuid'] . '/restore', ['successful' => true, 'server_uuid' => $target['uuid']]), $backup['uuid']);
        $this->assertSame(204, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame(ServerBackupRestore::STATUS_COMPLETED, ServerBackupRestore::latestForServer((int) $target['id'])['status']);
        $this->assertSame('installed', Server::getServerById((int) $target['id'])['status']);
        $this->assertNotNull($this->wingsRequest('POST', '/api/servers/' . $target['uuid'] . '/power'), 'server should be started after the restore');

        // The kept backup can be deleted from the backup browser.
        $request = Request::create('/api/admin/server-backups/' . $backup['uuid'], 'DELETE');
        $request->attributes->set('user', $this->admin);
        $response = (new ServerBackupsController())->delete($request, $backup['uuid']);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $this->assertTrue($this->wingsSaw('DELETE', '/api/backups/' . $source['uuid'] . '/' . $backup['uuid']));
        $this->assertNull(Backup::getBackupByUuid($backup['uuid']));
    }

    public function testOwnerSeesKeptBackupAndRestoresItOntoOwnServer(): void
    {
        $env = $this->environment();
        $owner = $this->createUser(1);
        $stranger = $this->createUser(1);
        $source = $this->createServer($env, $env['allocations'][0], (int) $owner['id']);
        $backup = $this->createBackup($source);

        $request = Request::create('/api/admin/servers/' . $source['id'] . '?keep_backups=1', 'DELETE');
        $request->attributes->set('user', $this->admin);
        $this->assertSame(200, (new ServersController())->delete($request, (int) $source['id'])->getStatusCode());

        $request = Request::create('/api/user/kept-backups', 'GET');
        $request->attributes->set('user', $owner);
        $list = json_decode((string) (new KeptBackupsController())->index($request)->getContent(), true);
        $this->assertContains($backup['uuid'], array_column($list['data']['backups'] ?? [], 'uuid'));

        $request = Request::create('/api/user/kept-backups', 'GET');
        $request->attributes->set('user', $stranger);
        $list = json_decode((string) (new KeptBackupsController())->index($request)->getContent(), true);
        $this->assertNotContains($backup['uuid'], array_column($list['data']['backups'] ?? [], 'uuid'));

        $target = $this->createServer($env, $env['allocations'][1], (int) $owner['id']);

        // Someone else cannot restore it, not even onto their own server.
        $request = Request::create('/api/user/kept-backups/' . $backup['uuid'] . '/restore', 'POST', [], [], [], [], json_encode(['server' => $target['uuidShort']]));
        $request->attributes->set('user', $stranger);
        $this->assertSame(404, (new KeptBackupsController())->restore($request, $backup['uuid'])->getStatusCode());

        $request = Request::create('/api/user/kept-backups/' . $backup['uuid'] . '/restore', 'POST', [], [], [], [], json_encode(['server' => $target['uuidShort'], 'truncate_directory' => true]));
        $request->attributes->set('user', $owner);
        $response = (new KeptBackupsController())->restore($request, $backup['uuid']);
        $this->assertLessThan(300, $response->getStatusCode(), (string) $response->getContent());
        $sent = $this->wingsRequest('POST', '/api/servers/' . $target['uuid'] . '/backup/' . $backup['uuid'] . '/restore');
        $this->assertNotNull($sent);
        $this->assertSame($source['uuid'], json_decode($sent['body'], true)['source_server'] ?? null);

        // The panel recorded the restore, so a report from an older Wings without server_uuid
        // still reaches the right server.
        $this->assertSame(ServerBackupRestore::STATUS_RUNNING, ServerBackupRestore::latestForServer((int) $target['id'])['status']);
        $response = (new WingsBackupController())->reportBackupRestoration($this->wingsRequestFor($env, '/api/remote/backups/' . $backup['uuid'] . '/restore', ['successful' => true]), $backup['uuid']);
        $this->assertSame(204, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame(ServerBackupRestore::STATUS_COMPLETED, ServerBackupRestore::latestForServer((int) $target['id'])['status']);

        // A report naming a server the backup was never restored onto is refused.
        $response = (new WingsBackupController())->reportBackupRestoration($this->wingsRequestFor($env, '/api/remote/backups/' . $backup['uuid'] . '/restore', ['successful' => true, 'server_uuid' => $target['uuid']]), $backup['uuid']);
        $this->assertSame(404, $response->getStatusCode(), (string) $response->getContent());
    }

    public function testRestoreTargetsAreTheOwnersServersOnTheBackupNode(): void
    {
        $env = $this->environment();
        $other = $this->environment();
        $owner = $this->createUser(1);
        $source = $this->createServer($env, $env['allocations'][0], (int) $owner['id']);
        $backup = $this->createBackup($source);
        $request = Request::create('/api/admin/servers/' . $source['id'] . '?keep_backups=1', 'DELETE');
        $request->attributes->set('user', $this->admin);
        $this->assertSame(200, (new ServersController())->delete($request, (int) $source['id'])->getStatusCode());

        $sameNode = $this->createServer($env, $env['allocations'][1], (int) $owner['id']);
        $otherNode = $this->createServer($other, $other['allocations'][0], (int) $owner['id']);
        $notOwned = $this->createServer($other, $other['allocations'][1]);

        $request = Request::create('/api/user/kept-backups/' . $backup['uuid'] . '/targets', 'GET');
        $request->attributes->set('user', $owner);
        $data = json_decode((string) (new KeptBackupsController())->targets($request, $backup['uuid'])->getContent(), true);
        $targets = array_column($data['data']['servers'] ?? [], 'uuid_short');
        $this->assertSame([$sameNode['uuidShort']], $targets, json_encode($data));
        $this->assertNotContains($otherNode['uuidShort'], $targets);
        $this->assertNotContains($notOwned['uuidShort'], $targets);
    }

    public function testRestoreFinishesAfterTheSourceBackupWasDeleted(): void
    {
        $env = $this->environment();
        $source = $this->createServer($env, $env['allocations'][0]);
        $backup = $this->createBackup($source);

        [$status, $data] = $this->createServerViaApi($env, $env['allocations'][1], ['restore_backup_uuid' => $backup['uuid'], 'restore_start_on_completion' => false]);
        $this->assertSame(201, $status, json_encode($data));
        $target = Server::getServerById((int) $data['data']['server_id']);
        (new WingsServerInstallController())->postServerInstall($this->wingsRequestFor($env, '/api/remote/servers/' . $target['uuid'] . '/install', ['successful' => true]), $target['uuid']);
        $this->assertSame(ServerBackupRestore::STATUS_RUNNING, ServerBackupRestore::latestForServer((int) $target['id'])['status']);

        // The backup row goes away while Wings is restoring (for example deleted straight in the database).
        $this->assertTrue(Backup::deleteBackup((int) $backup['id']));
        $this->assertNull(Backup::getBackupByUuid($backup['uuid']));

        $response = (new WingsBackupController())->reportBackupRestoration($this->wingsRequestFor($env, '/api/remote/backups/' . $backup['uuid'] . '/restore', ['successful' => true, 'server_uuid' => $target['uuid']]), $backup['uuid']);
        $this->assertSame(204, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame(ServerBackupRestore::STATUS_COMPLETED, ServerBackupRestore::latestForServer((int) $target['id'])['status']);
        $this->assertSame('installed', Server::getServerById((int) $target['id'])['status']);
        $this->assertNull($this->wingsRequest('POST', '/api/servers/' . $target['uuid'] . '/power'), 'start_on_completion was off');
    }

    public function testSuspensionDuringRestoreIsKept(): void
    {
        $env = $this->environment();
        $source = $this->createServer($env, $env['allocations'][0]);
        $backup = $this->createBackup($source);

        [$status, $data] = $this->createServerViaApi($env, $env['allocations'][1], ['restore_backup_uuid' => $backup['uuid']]);
        $this->assertSame(201, $status, json_encode($data));
        $target = Server::getServerById((int) $data['data']['server_id']);
        (new WingsServerInstallController())->postServerInstall($this->wingsRequestFor($env, '/api/remote/servers/' . $target['uuid'] . '/install', ['successful' => true]), $target['uuid']);

        // An administrator suspends the server while Wings restores the files.
        $this->assertTrue(Server::updateServerById((int) $target['id'], ['status' => 'suspended', 'suspended' => 1]));

        $response = (new WingsBackupController())->reportBackupRestoration($this->wingsRequestFor($env, '/api/remote/backups/' . $backup['uuid'] . '/restore', ['successful' => true, 'server_uuid' => $target['uuid']]), $backup['uuid']);
        $this->assertSame(204, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame(ServerBackupRestore::STATUS_COMPLETED, ServerBackupRestore::latestForServer((int) $target['id'])['status']);
        $this->assertSame('suspended', Server::getServerById((int) $target['id'])['status']);
        $this->assertNull($this->wingsRequest('POST', '/api/servers/' . $target['uuid'] . '/power'), 'a suspended server is not started');
    }

    public function testKeptBackupsGoToTheOwnerAtDeletion(): void
    {
        $env = $this->environment();
        $first = $this->createUser(1);
        $second = $this->createUser(1);
        $source = $this->createServer($env, $env['allocations'][0], (int) $first['id']);
        $backup = $this->createBackup($source);
        $this->assertSame((int) $first['id'], (int) $backup['owner_id']);

        // The server is transferred, then deleted by its new owner.
        $this->assertTrue(Server::updateServerById((int) $source['id'], ['owner_id' => (int) $second['id']]));
        $request = Request::create('/api/admin/servers/' . $source['id'] . '?keep_backups=1', 'DELETE');
        $request->attributes->set('user', $this->admin);
        $this->assertSame(200, (new ServersController())->delete($request, (int) $source['id'])->getStatusCode());

        $this->assertSame((int) $second['id'], (int) Backup::getBackupByUuid($backup['uuid'])['owner_id']);
        $request = Request::create('/api/user/kept-backups', 'GET');
        $request->attributes->set('user', $first);
        $list = json_decode((string) (new KeptBackupsController())->index($request)->getContent(), true);
        $this->assertNotContains($backup['uuid'], array_column($list['data']['backups'] ?? [], 'uuid'));
    }

    public function testUnreachableNodeStopsADeleteThatKeepsBackups(): void
    {
        $env = $this->environment();
        $source = $this->createServer($env, $env['allocations'][0]);
        $backup = $this->createBackup($source);

        // The node stops answering.
        $sock = stream_socket_server('tcp://127.0.0.1:0');
        $closedPort = (int) substr(strrchr(stream_socket_get_name($sock, false), ':'), 1);
        fclose($sock);
        $this->assertTrue(Node::updateNodeById($env['node_id'], ['daemonListen' => $closedPort]));
        ServerFromBackupService::clearFeatureCache();

        $request = Request::create('/api/admin/servers/' . $source['id'] . '?keep_backups=1', 'DELETE');
        $request->attributes->set('user', $this->admin);
        $response = (new ServersController())->delete($request, (int) $source['id']);
        $this->assertSame(503, $response->getStatusCode(), (string) $response->getContent());
        $this->assertNotNull(Server::getServerById((int) $source['id']), 'the server must not be deleted');
        $this->assertSame((int) $source['id'], (int) Backup::getBackupByUuid($backup['uuid'])['server_id']);

        $info = ServerFromBackupService::keepInfo(Server::getServerById((int) $source['id']));
        $this->assertNull($info['node_keeps']);
        $this->assertSame(1, $info['node_backups']);

        $this->assertTrue(Node::updateNodeById($env['node_id'], ['daemonListen' => self::$wingsPort]));
        ServerFromBackupService::clearFeatureCache();
    }

    public function testServerBackupListLeavesOutStoredSettings(): void
    {
        $env = $this->environment();
        $owner = $this->createUser(1);
        $source = $this->createServer($env, $env['allocations'][0], (int) $owner['id']);
        $backup = $this->createBackup($source);
        $this->assertNotEmpty($backup['server_snapshot']);

        $request = Request::create('/api/user/servers/' . $source['uuid'] . '/backups', 'GET');
        $request->attributes->set('user', $owner);
        $request->attributes->set('server', $source);
        $response = (new ServerBackupController())->getBackups($request, $source['uuid']);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $data = json_decode((string) $response->getContent(), true);
        $rows = $data['data']['data'] ?? [];
        $this->assertNotEmpty($rows, (string) $response->getContent());
        foreach ($rows as $row) {
            $this->assertArrayNotHasKey('server_snapshot', $row);
        }

        $response = (new ServerBackupController())->getBackup($request, $source['uuid'], $backup['uuid']);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $this->assertArrayNotHasKey('server_snapshot', json_decode((string) $response->getContent(), true)['data'] ?? []);
    }

    public function testLocalBackupCannotBeRestoredOntoAnotherNode(): void
    {
        $env = $this->environment();
        $other = $this->environment();
        $source = $this->createServer($env, $env['allocations'][0]);
        $backup = $this->createBackup($source);

        [$status, $data] = $this->createServerViaApi($other, $other['allocations'][0], ['restore_backup_uuid' => $backup['uuid']]);
        $this->assertSame(422, $status, json_encode($data));
        $this->assertSame('BACKUP_NODE_MISMATCH', $data['error_code'] ?? $data['code'] ?? null, json_encode($data));
        $this->assertNull(Server::getServerByAllocationId($other['allocations'][0]));
    }

    public function testDeleteWithoutKeepRemovesBackups(): void
    {
        $env = $this->environment();
        $source = $this->createServer($env, $env['allocations'][0]);
        $backup = $this->createBackup($source);

        $request = Request::create('/api/admin/servers/' . $source['id'], 'DELETE');
        $request->attributes->set('user', $this->admin);
        $response = (new ServersController())->delete($request, (int) $source['id']);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $this->assertTrue($this->wingsSaw('DELETE', '/api/servers/' . $source['uuid']));
        $this->assertFalse($this->wingsSaw('DELETE', '/api/servers/' . $source['uuid'] . '?keep_backups=1'));
        $this->assertNull(Backup::getBackupByUuid($backup['uuid']));
    }

    /**
     * @return array{node_id: int, realm_id: int, spell_id: int, allocations: list<int>, node: array}
     */
    private function environment(): array
    {
        $suffix = bin2hex(random_bytes(3));
        $locationId = Location::create(['name' => 'sfb-loc-' . $suffix]);
        $this->assertNotFalse($locationId);
        $this->cleanup['locations'][] = $locationId;

        $tokenId = bin2hex(random_bytes(8));
        $token = bin2hex(random_bytes(32));
        $nodeId = Node::createNode([
            'uuid' => $this->uuid(),
            'name' => 'sfb-node-' . $suffix,
            'fqdn' => '127.0.0.1',
            'location_id' => $locationId,
            'scheme' => 'http',
            'daemonListen' => self::$wingsPort,
            'daemon_token_id' => $tokenId,
            'daemon_token' => $token,
        ]);
        $this->assertNotFalse($nodeId);
        $this->cleanup['nodes'][] = $nodeId;

        $realmId = Realm::create(['name' => 'sfb-realm-' . $suffix, 'description' => 'test']);
        $this->assertNotFalse($realmId);
        $this->cleanup['realms'][] = $realmId;

        $spellId = Spell::createSpell(['uuid' => $this->uuid(), 'realm_id' => $realmId, 'author' => 'test@example.com', 'name' => 'sfb-spell-' . $suffix]);
        $this->assertNotFalse($spellId);
        $this->cleanup['spells'][] = $spellId;

        $allocations = [];
        // Consecutive ports: two independent random ports can collide on the unique (node, ip, port) key.
        $basePort = random_int(20000, 60000);
        for ($i = 0; $i < 2; ++$i) {
            $allocationId = Allocation::create(['node_id' => $nodeId, 'ip' => '127.0.0.1', 'port' => $basePort + $i]);
            $this->assertNotFalse($allocationId);
            $this->cleanup['allocations'][] = $allocationId;
            $allocations[] = (int) $allocationId;
        }

        return ['node_id' => (int) $nodeId, 'realm_id' => (int) $realmId, 'spell_id' => (int) $spellId, 'allocations' => $allocations, 'token_id' => $tokenId, 'token' => $token];
    }

    /**
     * @return array{0: int, 1: array}
     */
    private function createServerViaApi(array $env, int $allocationId, array $extra = []): array
    {
        $request = Request::create('/api/admin/servers', 'PUT', [], [], [], [], json_encode(array_merge([
            'node_id' => $env['node_id'],
            'name' => 'sfb-server-' . bin2hex(random_bytes(3)),
            'owner_id' => (int) $this->admin['id'],
            'memory' => 512,
            'swap' => 0,
            'disk' => 1024,
            'io' => 500,
            'cpu' => 100,
            'allocation_id' => $allocationId,
            'realms_id' => $env['realm_id'],
            'spell_id' => $env['spell_id'],
            'startup' => 'echo hi',
            'image' => 'ghcr.io/example/image:latest',
        ], $extra)));
        $request->attributes->set('user', $this->admin);

        $response = (new ServersController())->create($request);
        $data = json_decode((string) $response->getContent(), true) ?? [];
        if (isset($data['data']['server_id'])) {
            $this->cleanup['servers'][] = (int) $data['data']['server_id'];
        } else {
            $row = Server::getServerByAllocationId($allocationId);
            if ($row) {
                $this->cleanup['servers'][] = (int) $row['id'];
            }
        }

        return [$response->getStatusCode(), $data];
    }

    private function createServer(array $env, int $allocationId, ?int $ownerId = null): array
    {
        [$status, $data] = $this->createServerViaApi($env, $allocationId, $ownerId !== null ? ['owner_id' => $ownerId] : []);
        $this->assertSame(201, $status, json_encode($data));
        $server = Server::getServerById((int) $data['data']['server_id']);
        $this->assertNotNull($server);

        return $server;
    }

    private function createUser(int $roleId): array
    {
        $uuid = $this->uuid();
        $this->assertNotFalse(User::createUser([
            'uuid' => $uuid,
            'username' => 'sfbuser' . bin2hex(random_bytes(3)),
            'first_name' => 'Backup',
            'last_name' => 'User',
            'email' => 'sfbuser' . bin2hex(random_bytes(3)) . '@example.com',
            'password' => password_hash('TestPassword123', PASSWORD_BCRYPT),
            'role_id' => $roleId,
        ]));
        $this->cleanup['users'][] = $uuid;

        return User::getUserByUuid($uuid);
    }

    private function createBackup(array $server): array
    {
        $uuid = $this->uuid();
        $id = Backup::createBackup([
            'server_id' => (int) $server['id'],
            'uuid' => $uuid,
            'name' => 'sfb-backup',
            'ignored_files' => '[]',
            'disk' => 'wings',
        ]);
        $this->assertNotFalse($id);
        $this->cleanup['backups'][] = $uuid;
        $this->assertTrue(Backup::updateBackup((int) $id, ['is_successful' => 1, 'bytes' => 1024, 'completed_at' => date('Y-m-d H:i:s')]));

        return Backup::getBackupByUuid($uuid);
    }

    private function wingsRequestFor(array $env, string $path, array $body): Request
    {
        $request = Request::create($path, 'POST', [], [], [], [], json_encode($body));
        $request->attributes->set('wings_token_id', $env['token_id']);
        $request->attributes->set('wings_token_secret', $env['token']);

        return $request;
    }

    /**
     * @return list<array{method: string, uri: string, body: string}>
     */
    private function wingsRequests(string $method, string $uri): array
    {
        $out = [];
        foreach (file(self::$logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $entry = json_decode($line, true);
            if (is_array($entry) && $entry['method'] === $method && $entry['uri'] === $uri) {
                $out[] = $entry;
            }
        }

        return $out;
    }

    private function wingsRequest(string $method, string $uri): ?array
    {
        $all = $this->wingsRequests($method, $uri);

        return $all === [] ? null : end($all);
    }

    private function wingsSaw(string $method, string $uri): bool
    {
        return $this->wingsRequests($method, $uri) !== [];
    }

    private function uuid(): string
    {
        return sprintf('%08x-%04x-4%03x-a%03x-%012x', random_int(0, 0xFFFFFFFF), random_int(0, 0xFFFF), random_int(0, 0xFFF), random_int(0, 0xFFF), random_int(0, 0xFFFFFFFFFFFF));
    }
}
