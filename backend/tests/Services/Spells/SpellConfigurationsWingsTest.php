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

namespace App\Tests\Services\Spells;

use App\App;
use App\Chat\Database;
use App\Plugins\PluginEvents;
use PHPUnit\Framework\TestCase;
use App\Chat\SpellConfigurationOverride;
use Symfony\Component\HttpFoundation\Request;
use App\Controllers\Admin\SpellConfigurationsController;
use App\Controllers\Wings\Server\WingsServerInfoController;
use App\Controllers\Wings\Server\WingsServerListController;

/**
 * Spell configurations end to end against the database: admin API validation, preview and the
 * configuration Wings receives for a server, which stays identical when nothing matches.
 */
class SpellConfigurationsWingsTest extends TestCase
{
    private \PDO $pdo;
    private string $suffix;
    private string $tokenId;
    private string $tokenSecret;
    private int $locationId = 0;
    private int $otherLocationId = 0;
    private int $nodeId = 0;
    private int $realmId = 0;
    private int $spellId = 0;
    private int $allocationId = 0;
    private int $serverId = 0;
    private string $serverUuid = '';
    /** @var list<int> */
    private array $configIds = [];
    private mixed $previousEventManager = null;
    /** @var array<string, mixed> */
    private array $admin = [];
    /** @var list<array<string, mixed>> */
    private array $savedConfigs = [];
    private int $createdOwnerId = 0;

    protected function setUp(): void
    {
        try {
            App::getInstance(false, true, true);
            $this->pdo = Database::getPdoConnection();
            $this->pdo->query('SELECT 1 FROM ' . SpellConfigurationOverride::getTableName() . ' LIMIT 1');
        } catch (\Throwable $e) {
            $this->markTestSkipped('Database not available: ' . $e->getMessage());
        }
        global $eventManager;
        $this->previousEventManager = $eventManager;
        $eventManager = new PluginEvents();
        // Only this test's configurations may exist while it runs; existing rows are put back afterwards.
        $this->savedConfigs = $this->pdo->query('SELECT * FROM ' . SpellConfigurationOverride::getTableName())->fetchAll(\PDO::FETCH_ASSOC) ?: [];
        $this->pdo->exec('DELETE FROM ' . SpellConfigurationOverride::getTableName());

        $app = App::getInstance(true);
        $this->suffix = bin2hex(random_bytes(4));
        $this->tokenId = 'tid' . bin2hex(random_bytes(6));
        $this->tokenSecret = 'sec' . bin2hex(random_bytes(12));

        $this->pdo->prepare('INSERT INTO featherpanel_locations (name, description) VALUES (?, ?)')->execute(['cfg-loc-' . $this->suffix, 't']);
        $this->locationId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO featherpanel_locations (name, description) VALUES (?, ?)')->execute(['cfg-loc2-' . $this->suffix, 't']);
        $this->otherLocationId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO featherpanel_realms (name) VALUES (?)')->execute(['cfg-realm-' . $this->suffix]);
        $this->realmId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO featherpanel_spells (uuid, realm_id, author, name, startup, docker_images, config_files, config_startup, config_logs, config_stop, features) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([
                $this->uuid(), $this->realmId, 'test@example.com', 'cfg-spell-' . $this->suffix,
                'java -Xmx{{SERVER_MEMORY}}M -jar {{SERVER_JARFILE}}',
                '{"Java 21":"ghcr.io/test/java:21"}',
                '{"server.properties":{"parser":"properties","find":{"server-port":"{{server.build.default.port}}","motd":"Base"}}}',
                '{"done":")! For help, type "}',
                '{}',
                'stop',
                '["eula"]',
            ]);
        $this->spellId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO featherpanel_nodes (uuid, name, location_id, fqdn, daemonListen, daemon_token_id, daemon_token) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$this->uuid(), 'cfg-node-' . $this->suffix, $this->locationId, '127.0.0.1', 1, $app->encryptValue($this->tokenId), $app->encryptValue($this->tokenSecret)]);
        $this->nodeId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO featherpanel_allocations (node_id, ip, port) VALUES (?, ?, ?)')->execute([$this->nodeId, '192.0.2.20', random_int(20000, 60000)]);
        $this->allocationId = (int) $this->pdo->lastInsertId();
        $owner = (int) $this->pdo->query('SELECT id FROM featherpanel_users ORDER BY id ASC LIMIT 1')->fetchColumn();
        if ($owner <= 0) {
            $this->pdo->prepare('INSERT INTO featherpanel_users (username, first_name, last_name, email, password, remember_token, uuid, role_id) VALUES (?, ?, ?, ?, ?, ?, ?, 1)')
                ->execute(['cfgowner' . $this->suffix, 'C', 'O', 'cfgowner' . $this->suffix . '@example.com', 'x', bin2hex(random_bytes(16)), $this->uuid()]);
            $owner = (int) $this->pdo->lastInsertId();
            $this->createdOwnerId = $owner;
        }
        $this->admin = (array) $this->pdo->query('SELECT * FROM featherpanel_users WHERE id = ' . $owner)->fetch(\PDO::FETCH_ASSOC);
        $this->serverUuid = $this->uuid();
        $this->pdo->prepare('INSERT INTO featherpanel_servers (uuid, uuidShort, node_id, name, owner_id, memory, swap, disk, io, cpu, allocation_id, realms_id, spell_id, startup, image) VALUES (?, ?, ?, ?, ?, 2048, 0, 1024, 500, 100, ?, ?, ?, ?, ?)')
            ->execute([$this->serverUuid, substr(str_replace('-', '', $this->serverUuid), 0, 8), $this->nodeId, 'cfg-server-' . $this->suffix, $owner, $this->allocationId, $this->realmId, $this->spellId, 'java -Xmx{{SERVER_MEMORY}}M -jar server.jar', 'ghcr.io/test/java:21']);
        $this->serverId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('UPDATE featherpanel_allocations SET server_id = ? WHERE id = ?')->execute([$this->serverId, $this->allocationId]);
    }

    protected function tearDown(): void
    {
        if (!isset($this->pdo)) {
            return;
        }
        $this->pdo->exec('DELETE FROM ' . SpellConfigurationOverride::getTableName());
        foreach ($this->savedConfigs as $row) {
            $columns = array_keys($row);
            $this->pdo->prepare('INSERT INTO ' . SpellConfigurationOverride::getTableName() . ' (`' . implode('`, `', $columns) . '`) VALUES (' . implode(', ', array_fill(0, count($columns), '?')) . ')')
                ->execute(array_values($row));
        }
        foreach ([
            ['featherpanel_servers', $this->serverId],
            ['featherpanel_allocations', $this->allocationId],
            ['featherpanel_nodes', $this->nodeId],
            ['featherpanel_spells', $this->spellId],
            ['featherpanel_realms', $this->realmId],
            ['featherpanel_locations', $this->locationId],
            ['featherpanel_locations', $this->otherLocationId],
            ['featherpanel_users', $this->createdOwnerId],
        ] as [$table, $id]) {
            if ($id > 0) {
                $this->pdo->prepare('DELETE FROM ' . $table . ' WHERE id = ?')->execute([$id]);
            }
        }
        global $eventManager;
        $eventManager = $this->previousEventManager;
    }

    public function testWingsConfigurationIsUnchangedWithoutMatchingConfigurations(): void
    {
        $before = $this->wingsConfig();

        // A configuration for another location must not change anything.
        $this->createConfig(['name' => 'Elsewhere', 'location_ids' => [$this->otherLocationId], 'startup_override' => 'other', 'environment_overrides' => ['X' => '1']]);
        // A disabled one neither.
        $this->createConfig(['name' => 'Off', 'enabled' => false, 'docker_image_override' => 'ghcr.io/off:1']);

        $this->assertSame($this->normalize($before), $this->normalize($this->wingsConfig()));
        $this->assertStringContainsString('# Added by FeatherPanel (Server Startup)', $before['settings']['invocation']);
    }

    public function testMatchingConfigurationsReachWingsInPriorityOrder(): void
    {
        $this->createConfig([
            'name' => 'All Minecraft',
            'priority' => 1,
            'spell_ids' => [$this->spellId],
            'config_files' => '{"server.properties":{"find":{"motd":"Location"}}}',
            'environment_overrides' => ['MAX_PLAYERS' => '20'],
            'docker_image_override' => 'ghcr.io/test/java:17',
        ]);
        $this->createConfig([
            'name' => 'This node',
            'priority' => 10,
            'node_ids' => [$this->nodeId],
            'location_ids' => [$this->locationId],
            'realm_ids' => [$this->realmId],
            'config_files' => ['server.properties' => ['find' => ['enable-query' => 'true']]],
            'config_startup' => '{"done":"Server marked as running"}',
            'config_stop' => '^C',
            'environment_overrides' => ['MAX_PLAYERS' => '80', 'TZ' => 'Europe/Vienna'],
            'startup_override' => 'java -Xmx{{SERVER_MEMORY}}M -Dnode=1 -jar server.jar',
            'features_override' => ['eula', 'pid_limit'],
        ]);

        $config = $this->wingsConfig();
        $settings = $config['settings'];
        $this->assertSame('java -Xmx{{SERVER_MEMORY}}M -Dnode=1 -jar server.jar # Added by FeatherPanel (Spell Configuration)', $settings['invocation']);
        $this->assertSame('ghcr.io/test/java:17', $settings['container']['image']);
        $this->assertSame('80', $settings['environment']['MAX_PLAYERS']);
        $this->assertSame('Europe/Vienna', $settings['environment']['TZ']);
        $this->assertSame(['eula', 'pid_limit'], $settings['egg']['features']);

        $files = $config['process_configuration']['configs'];
        $this->assertCount(1, $files);
        $this->assertSame('server.properties', $files[0]['file']);
        $replace = [];
        foreach ($files[0]['replace'] as $item) {
            $replace[$item['match']] = $item['replace_with'];
        }
        $this->assertSame('Location', $replace['motd']);
        $this->assertSame('true', $replace['enable-query']);
        $this->assertArrayHasKey('server-port', $replace);
        $this->assertSame(['Server marked as running'], $config['process_configuration']['startup']['done']);
        $this->assertSame(\App\Services\Spells\SpellConfiguration::stop('^C'), $config['process_configuration']['stop']);

        // The node list Wings fetches on boot carries the same result.
        $request = new Request();
        $request->attributes->set('wings_token_id', $this->tokenId);
        $request->attributes->set('wings_token_secret', $this->tokenSecret);
        $list = json_decode((string) (new WingsServerListController())->getRemoteServers($request)->getContent(), true);
        $mine = array_values(array_filter($list['data'] ?? [], fn ($s) => ($s['uuid'] ?? '') === $this->serverUuid));
        $this->assertCount(1, $mine);
        $this->assertSame($settings['invocation'], $mine[0]['settings']['invocation']);
        $this->assertSame('ghcr.io/test/java:17', $mine[0]['settings']['container']['image']);
        $this->assertSame('80', $mine[0]['settings']['environment']['MAX_PLAYERS']);
    }

    public function testPreviewShowsAppliedConfigurationsAndDrafts(): void
    {
        $saved = $this->createConfig(['name' => 'Saved', 'priority' => 0, 'spell_ids' => [$this->spellId], 'environment_overrides' => ['A' => '1']]);

        $preview = $this->call('preview', ['spell_id' => $this->spellId, 'node_id' => $this->nodeId]);
        $this->assertSame(200, $preview['status']);
        $this->assertSame(['Saved'], array_column($preview['data']['applied'], 'name'));
        $this->assertSame(['A' => '1'], $preview['data']['effective']['environment']);
        $this->assertSame($this->locationId, $preview['data']['context']['location_id']);

        // Server preview includes its variables and its own startup.
        $preview = $this->call('preview', ['server_id' => $this->serverId]);
        $this->assertSame('java -Xmx{{SERVER_MEMORY}}M -jar server.jar', $preview['data']['base']['startup']);

        // A draft (unsaved edit of the saved one) replaces it in the preview only.
        $preview = $this->call('preview', ['server_id' => $this->serverId, 'draft' => ['id' => $saved, 'name' => 'Saved (edited)', 'enabled' => true, 'priority' => 0, 'spell_ids' => [$this->spellId], 'startup_override' => 'draft start']]);
        $this->assertSame(['Saved (edited)'], array_column($preview['data']['applied'], 'name'));
        $this->assertSame('draft start', $preview['data']['effective']['startup']);
        $this->assertSame([], $preview['data']['effective']['environment']);
        $this->assertNull(SpellConfigurationOverride::getById($saved)['startup_override']);
    }

    public function testValidationRejectsBadInput(): void
    {
        $this->assertSame('INVALID_NAME', $this->call('create', ['name' => ''])['error_code']);
        $this->assertSame('INVALID_OVERRIDE_JSON', $this->call('create', ['name' => 'x', 'config_files' => '{nope'])['error_code']);
        $this->assertSame('INVALID_OVERRIDE_JSON', $this->call('create', ['name' => 'x', 'config_files' => '[1,2]'])['error_code']);
        $this->assertSame('INVALID_ENVIRONMENT_OVERRIDES', $this->call('create', ['name' => 'x', 'environment_overrides' => ['bad key' => '1']])['error_code']);
        $this->assertSame('INVALID_FEATURES_OVERRIDE', $this->call('create', ['name' => 'x', 'features_override' => ['a' => 'b']])['error_code']);
        $this->assertSame('INVALID_SCOPE', $this->call('create', ['name' => 'x', 'node_ids' => 'all'])['error_code']);

        $id = $this->createConfig(['name' => 'Editable']);
        $updated = $this->call('update', ['priority' => 7, 'node_ids' => [$this->nodeId, $this->nodeId]], $id);
        $this->assertSame(200, $updated['status']);
        $this->assertSame(7, $updated['data']['configuration']['priority']);
        $this->assertSame([$this->nodeId], $updated['data']['configuration']['node_ids']);
        $this->assertSame('Editable', $updated['data']['configuration']['name']);
        $this->assertSame(200, $this->call('delete', [], $id)['status']);
        $this->assertNull(SpellConfigurationOverride::getById($id));
    }

    /**
     * @param array<string, mixed> $body
     */
    private function createConfig(array $body): int
    {
        $result = $this->call('create', $body);
        $this->assertSame(201, $result['status'], json_encode($result));

        return (int) $result['data']['configuration']['id'];
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function call(string $method, array $body, ?int $id = null): array
    {
        $request = new Request([], [], [], [], [], [], (string) json_encode($body));
        $request->attributes->set('user', $this->admin);
        $controller = new SpellConfigurationsController();
        $response = $id === null ? $controller->{$method}($request) : $controller->{$method}($request, $id);
        $decoded = json_decode((string) $response->getContent(), true);
        $decoded['status'] = $response->getStatusCode();

        return $decoded;
    }

    /**
     * @return array<string, mixed>
     */
    private function wingsConfig(): array
    {
        $request = new Request();
        $request->attributes->set('wings_token_id', $this->tokenId);
        $request->attributes->set('wings_token_secret', $this->tokenSecret);
        $response = (new WingsServerInfoController())->getServer($request, $this->serverUuid);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $decoded = json_decode((string) $response->getContent(), true);

        return $decoded['data'] ?? $decoded;
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>
     */
    private function normalize(array $config): array
    {
        unset($config['settings']['file_trash']);

        return $config;
    }

    private function uuid(): string
    {
        $hex = bin2hex(random_bytes(16));

        return sprintf('%s-%s-4%s-a%s-%s', substr($hex, 0, 8), substr($hex, 8, 4), substr($hex, 13, 3), substr($hex, 17, 3), substr($hex, 20, 12));
    }
}
