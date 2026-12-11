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

namespace App\Tests;

use App\App;
use App\Chat\Role;
use App\Chat\User;
use App\Chat\Server;
use App\Chat\Database;
use App\Plugins\PluginEvents;
use App\Chat\UserNotification;
use App\Config\ConfigInterface;
use PHPUnit\Framework\TestCase;
use App\Services\Server\ServerCrashRecorder;
use App\Services\Notifications\InboxNotifier;
use Symfony\Component\HttpFoundation\Request;
use App\Controllers\Wings\Server\WingsServerStatusController;

/**
 * Crash detection and crash alerts: a server the panel already knows is offline cannot raise a
 * crash, and repeated crash reports do not repeat the inbox item, email or push message.
 * Runs against the real schema (migrations applied) and the real status controller.
 */
class ServerCrashAlertsTest extends TestCase
{
    private \PDO $pdo;

    private string $suffix;

    private string $tokenId;

    private string $tokenSecret;

    private int $realmId;

    private int $spellId;

    private int $nodeId;

    private int $roleId;

    /** @var array<string, mixed> */
    private array $owner;

    /** @var list<int> */
    private array $serverIds = [];

    private mixed $previousEventManager = null;

    private ?string $previousSmtpEnabled = null;

    protected function setUp(): void
    {
        parent::setUp();
        App::getInstance(false, true, true);
        global $eventManager;
        $this->previousEventManager = $eventManager;
        $eventManager = new PluginEvents();
        // Outgoing mail has to be on for the email to reach the queue.
        $config = App::getInstance(true)->getConfig();
        $this->previousSmtpEnabled = $config->getSetting(ConfigInterface::SMTP_ENABLED, null);
        $config->setSetting(ConfigInterface::SMTP_ENABLED, 'true');
        $this->pdo = Database::getPdoConnection();
        $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        $this->suffix = bin2hex(random_bytes(4));
        $this->tokenId = 'tid' . bin2hex(random_bytes(6));
        $this->tokenSecret = 'sec' . bin2hex(random_bytes(12));

        $this->pdo->prepare('INSERT INTO featherpanel_realms (name) VALUES (:name)')->execute(['name' => 'crash-realm-' . $this->suffix]);
        $this->realmId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO featherpanel_spells (uuid, realm_id, author, name) VALUES (:uuid, :realm, :author, :name)')
            ->execute(['uuid' => $this->uuid(), 'realm' => $this->realmId, 'author' => 'test@example.com', 'name' => 'crash-spell-' . $this->suffix]);
        $this->spellId = (int) $this->pdo->lastInsertId();

        // Port 1 on localhost refuses at once, so the Wings log fetch made for a crash fails fast.
        $app = App::getInstance(true);
        $this->pdo->prepare('INSERT INTO featherpanel_nodes (uuid, name, location_id, fqdn, daemonListen, daemon_token_id, daemon_token) VALUES (:uuid, :name, 1, :fqdn, 1, :tid, :token)')
            ->execute([
                'uuid' => $this->uuid(),
                'name' => 'crash-node-' . $this->suffix,
                'fqdn' => '127.0.0.1',
                'tid' => $app->encryptValue($this->tokenId),
                'token' => $app->encryptValue($this->tokenSecret),
            ]);
        $this->nodeId = (int) $this->pdo->lastInsertId();

        $roleId = Role::createRole(['name' => 'crash_user_' . $this->suffix, 'display_name' => 'crash', 'color' => '#123456']);
        self::assertIsInt($roleId);
        $this->roleId = $roleId;
        $this->owner = $this->createUser('crashowner');
    }

    protected function tearDown(): void
    {
        foreach ($this->serverIds as $id) {
            $this->pdo->prepare('DELETE FROM featherpanel_servers WHERE id = :id')->execute(['id' => $id]);
        }
        $this->pdo->prepare('DELETE FROM featherpanel_user_notifications WHERE user_id = :id')->execute(['id' => $this->owner['id']]);
        $this->pdo->prepare('DELETE FROM featherpanel_mail_list WHERE user_uuid = :uuid')->execute(['uuid' => $this->owner['uuid']]);
        $this->pdo->prepare('DELETE FROM featherpanel_mail_queue WHERE user_uuid = :uuid')->execute(['uuid' => $this->owner['uuid']]);
        $this->pdo->prepare('DELETE FROM featherpanel_users WHERE id = :id')->execute(['id' => $this->owner['id']]);
        Role::deleteRole($this->roleId);
        $this->pdo->prepare('DELETE FROM featherpanel_nodes WHERE id = :id')->execute(['id' => $this->nodeId]);
        $this->pdo->prepare('DELETE FROM featherpanel_spells WHERE id = :id')->execute(['id' => $this->spellId]);
        $this->pdo->prepare('DELETE FROM featherpanel_realms WHERE id = :id')->execute(['id' => $this->realmId]);
        $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        App::getInstance(true)->getConfig()->setSetting(ConfigInterface::SMTP_ENABLED, $this->previousSmtpEnabled);
        global $eventManager;
        $eventManager = $this->previousEventManager;
        parent::tearDown();
    }

    public function testIsCrashNeedsTheStoredStateToBeRunningOrStarting(): void
    {
        foreach (['running', 'starting'] as $stored) {
            self::assertTrue(ServerCrashRecorder::isCrash($stored, 'offline', 'running'), $stored . ' to offline after running');
            self::assertTrue(ServerCrashRecorder::isCrash($stored, 'offline', 'starting'), $stored . ' to offline after starting');
            self::assertTrue(ServerCrashRecorder::isCrash($stored, 'crashed', ''), $stored . ' to crashed');
            self::assertFalse(ServerCrashRecorder::isCrash($stored, 'offline', 'stopping'), 'an intentional stop is not a crash');
            self::assertFalse(ServerCrashRecorder::isCrash($stored, 'offline', ''), 'no previous state is not a crash');
            self::assertFalse(ServerCrashRecorder::isCrash($stored, 'running', 'running'));
        }
        foreach (['offline', 'stopped', 'stopping', 'crashed', 'installing', 'suspended', ''] as $stored) {
            self::assertFalse(ServerCrashRecorder::isCrash($stored, 'offline', 'running'), $stored . ' to offline after running');
            self::assertFalse(ServerCrashRecorder::isCrash($stored, 'offline', 'starting'), $stored . ' to offline after starting');
            self::assertFalse(ServerCrashRecorder::isCrash($stored, 'crashed', ''), $stored . ' to crashed');
        }
    }

    public function testOfflineReportOnAServerThePanelKnowsIsNotRunningRecordsNothing(): void
    {
        foreach (['offline', 'stopped', 'stopping', 'crashed', null] as $stored) {
            $serverId = $this->insertServer($stored);

            $response = $this->report($serverId, 'offline', 'running');

            self::assertSame(200, $response->getStatusCode());
            self::assertNull($this->lastCrashAt($serverId), 'stored status ' . var_export($stored, true) . ' does not record a crash');
            self::assertSame(0, $this->inboxCount(), 'stored status ' . var_export($stored, true) . ' adds no inbox item');
            self::assertSame(0, $this->mailCount(), 'stored status ' . var_export($stored, true) . ' queues no email');
        }
    }

    public function testExplicitCrashedReportOnAnOfflineServerRecordsNothing(): void
    {
        $serverId = $this->insertServer('offline');

        self::assertSame(200, $this->report($serverId, 'crashed', '')->getStatusCode());

        self::assertNull($this->lastCrashAt($serverId));
        self::assertSame(0, $this->mailCount());
    }

    public function testOfflineReportOnARunningOrStartingServerRecordsTheCrashAndQueuesOneEmail(): void
    {
        foreach (['running', 'starting'] as $stored) {
            $this->clearAlerts();
            $serverId = $this->insertServer($stored);

            self::assertSame(200, $this->report($serverId, 'offline', $stored)->getStatusCode());

            self::assertNotNull($this->lastCrashAt($serverId), 'stored status ' . $stored . ' records the crash');
            self::assertSame(1, $this->inboxCount(), 'stored status ' . $stored . ' adds one inbox item');
            self::assertSame(1, $this->mailCount(), 'stored status ' . $stored . ' queues one email');
            self::assertSame('offline', Server::getServerById($serverId)['status']);
        }
    }

    public function testExplicitCrashedReportOnARunningServerStillCountsAsACrash(): void
    {
        $serverId = $this->insertServer('running');

        self::assertSame(200, $this->report($serverId, 'crashed', '')->getStatusCode());

        self::assertNotNull($this->lastCrashAt($serverId));
        self::assertSame(1, $this->mailCount());
    }

    public function testRepeatedCrashReportsInsideTheCooldownSendOneEmail(): void
    {
        $serverId = $this->insertServer('running');

        // The same drop reported twice, and the server crashing again after a quick restart.
        self::assertSame(200, $this->report($serverId, 'offline', 'running')->getStatusCode());
        self::assertSame(200, $this->report($serverId, 'offline', 'running')->getStatusCode());
        $this->setStatus($serverId, 'running');
        self::assertSame(200, $this->report($serverId, 'offline', 'running')->getStatusCode());
        $server = Server::getServerById($serverId);
        self::assertNotNull($server);
        InboxNotifier::serverCrashed($server);

        self::assertSame(1, $this->inboxCount());
        self::assertSame(1, $this->mailCount());
    }

    public function testACrashAfterTheCooldownNotifiesAgain(): void
    {
        $serverId = $this->insertServer('running');
        self::assertSame(200, $this->report($serverId, 'offline', 'running')->getStatusCode());
        self::assertSame(1, $this->mailCount());

        $this->pdo->prepare('UPDATE featherpanel_user_notifications SET created_at = DATE_SUB(CURRENT_TIMESTAMP, INTERVAL :seconds SECOND) WHERE user_id = :id')
            ->execute(['seconds' => InboxNotifier::CRASH_ALERT_COOLDOWN + 60, 'id' => $this->owner['id']]);
        $this->setStatus($serverId, 'running');
        self::assertSame(200, $this->report($serverId, 'offline', 'running')->getStatusCode());

        self::assertSame(2, $this->mailCount());
    }

    public function testACrashAlertAlreadyBeingSentByAnotherRequestIsNotSentTwice(): void
    {
        $serverId = $this->insertServer('running');
        $server = Server::getServerById($serverId);
        self::assertNotNull($server);

        // Another connection is in the middle of sending this server's crash alert.
        $other = new \PDO(
            'mysql:host=' . App::env('DATABASE_HOST') . ';port=' . App::env('DATABASE_PORT') . ';dbname=' . App::env('DATABASE_DATABASE'),
            (string) App::env('DATABASE_USER'),
            (string) App::env('DATABASE_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
        );
        $lock = 'fp_inbox_' . substr(hash('sha256', 'crash:' . $serverId), 0, 32);
        $claim = $other->prepare('SELECT GET_LOCK(:name, 0)');
        $claim->execute(['name' => $lock]);
        self::assertSame(1, (int) $claim->fetchColumn());

        InboxNotifier::serverCrashed($server);
        self::assertSame(0, $this->inboxCount(), 'the request that finds the alert claimed sends nothing');
        self::assertSame(0, $this->mailCount());

        $other->prepare('SELECT RELEASE_LOCK(:name)')->execute(['name' => $lock]);
        InboxNotifier::serverCrashed($server);
        self::assertSame(1, $this->inboxCount(), 'the alert goes out once the other request is done');
        self::assertSame(1, $this->mailCount());

        self::assertSame(1, (int) $this->pdo->query("SELECT IS_FREE_LOCK('" . $lock . "')")->fetchColumn(), 'the lock is released after sending');
    }

    public function testTheCooldownIsPerServer(): void
    {
        $first = $this->insertServer('running');
        $second = $this->insertServer('running');

        self::assertSame(200, $this->report($first, 'offline', 'running')->getStatusCode());
        self::assertSame(200, $this->report($second, 'offline', 'running')->getStatusCode());

        self::assertSame(2, $this->mailCount());
    }

    private function report(int $serverId, string $state, string $previous): \Symfony\Component\HttpFoundation\Response
    {
        $server = Server::getServerById($serverId);
        self::assertNotNull($server);
        $payload = ['data' => ['new_state' => $state]];
        if ($previous !== '') {
            $payload['data']['previous_state'] = $previous;
        }
        $request = Request::create('/api/remote/servers/' . $server['uuid'] . '/container/status', 'POST', [], [], [], [], (string) json_encode($payload));
        $request->attributes->set('wings_token_id', $this->tokenId);
        $request->attributes->set('wings_token_secret', $this->tokenSecret);

        return (new WingsServerStatusController())->updateContainerStatus($request, (string) $server['uuid']);
    }

    private function setStatus(int $serverId, ?string $status): void
    {
        $this->pdo->prepare('UPDATE featherpanel_servers SET status = :status WHERE id = :id')->execute(['status' => $status, 'id' => $serverId]);
    }

    private function lastCrashAt(int $serverId): ?string
    {
        $value = $this->pdo->query('SELECT last_crash_at FROM featherpanel_servers WHERE id = ' . $serverId)->fetchColumn();

        return $value === false || $value === null ? null : (string) $value;
    }

    private function inboxCount(): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM featherpanel_user_notifications WHERE user_id = :id AND kind = :kind');
        $stmt->execute(['id' => $this->owner['id'], 'kind' => UserNotification::KIND_SERVER_CRASHED]);

        return (int) $stmt->fetchColumn();
    }

    private function mailCount(): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM featherpanel_mail_queue WHERE user_uuid = :uuid');
        $stmt->execute(['uuid' => $this->owner['uuid']]);

        return (int) $stmt->fetchColumn();
    }

    private function clearAlerts(): void
    {
        $this->pdo->prepare('DELETE FROM featherpanel_user_notifications WHERE user_id = :id')->execute(['id' => $this->owner['id']]);
        $this->pdo->prepare('DELETE FROM featherpanel_mail_list WHERE user_uuid = :uuid')->execute(['uuid' => $this->owner['uuid']]);
        $this->pdo->prepare('DELETE FROM featherpanel_mail_queue WHERE user_uuid = :uuid')->execute(['uuid' => $this->owner['uuid']]);
    }

    private function insertServer(?string $status): int
    {
        $uuid = $this->uuid();
        $stmt = $this->pdo->prepare('INSERT INTO featherpanel_servers (uuid, uuidShort, node_id, name, owner_id, memory, swap, disk, io, cpu, allocation_id, realms_id, spell_id, startup, image) VALUES (:uuid, :short, :node, :name, :owner, 512, 0, 1024, 500, 100, :alloc, :realm, :spell, :startup, :image)');
        $stmt->execute([
            'uuid' => $uuid,
            'short' => substr(str_replace('-', '', $uuid), 0, 8),
            'node' => $this->nodeId,
            'name' => 'crash-server-' . substr($uuid, 0, 6),
            'owner' => $this->owner['id'],
            'alloc' => random_int(1000000, 2000000000),
            'realm' => $this->realmId,
            'spell' => $this->spellId,
            'startup' => 'run',
            'image' => 'image:latest',
        ]);
        $id = (int) $this->pdo->lastInsertId();
        $this->serverIds[] = $id;
        $this->setStatus($id, $status);

        return $id;
    }

    /**
     * @return array<string, mixed>
     */
    private function createUser(string $name): array
    {
        $uuid = $this->uuid();
        $this->pdo->prepare('INSERT INTO featherpanel_users (username, first_name, last_name, email, password, remember_token, uuid, role_id) VALUES (:username, :first, :last, :email, :password, :token, :uuid, :role)')
            ->execute([
                'username' => $name . $this->suffix,
                'first' => 'Crash',
                'last' => 'Test',
                'email' => $name . $this->suffix . '@example.com',
                'password' => 'x',
                'token' => bin2hex(random_bytes(16)),
                'uuid' => $uuid,
                'role' => $this->roleId,
            ]);
        $user = User::getUserById((int) $this->pdo->lastInsertId());
        self::assertNotNull($user);

        return $user;
    }

    private function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
