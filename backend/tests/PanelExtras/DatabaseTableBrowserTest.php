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

use App\App;
use App\Chat\Database;
use App\Config\ConfigInterface;
use PHPUnit\Framework\TestCase;
use App\Services\Database\DatabaseTableBrowser;
use App\Services\Database\DatabaseBrowserException;
use App\Controllers\User\Server\ServerDatabaseBrowserController;

/**
 * Table / row browser against a real database on the panel's MariaDB / MySQL server.
 */
final class DatabaseTableBrowserTest extends TestCase
{
    use PanelFixture;

    private string $dbName = '';
    private string $dbUser = '';
    private string $dbPass = '';
    private int $hostId = 0;
    private int $serverDatabaseId = 0;
    private ?string $originalBrowserFlag = null;

    protected function setUp(): void
    {
        $this->bootPanel([]);
        $this->originalBrowserFlag = App::getInstance(true)->getConfig()->getSetting(ConfigInterface::SERVER_DATABASE_BROWSER_ENABLED, null);
        $this->dbName = 'pxb_' . $this->suffix;
        $this->dbUser = 'pxb_' . $this->suffix;
        $this->dbPass = 'Pw' . bin2hex(random_bytes(8));
        $pdo = Database::getPdoConnection();
        try {
            $pdo->exec('CREATE DATABASE `' . $this->dbName . '`');
            $pdo->exec("CREATE USER '" . $this->dbUser . "'@'%' IDENTIFIED BY '" . $this->dbPass . "'");
            $pdo->exec("CREATE USER '" . $this->dbUser . "'@'localhost' IDENTIFIED BY '" . $this->dbPass . "'");
            $pdo->exec('GRANT ALL ON `' . $this->dbName . "`.* TO '" . $this->dbUser . "'@'%'");
            $pdo->exec('GRANT ALL ON `' . $this->dbName . "`.* TO '" . $this->dbUser . "'@'localhost'");
        } catch (\PDOException $e) {
            $this->markTestSkipped('The test database user cannot create databases / users: ' . $e->getMessage());
        }

        $db = $this->admin();
        $db->exec('CREATE TABLE players (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(64) NOT NULL, score INT NULL DEFAULT 0, notes TEXT NULL, blob_col VARBINARY(16) NULL)');
        $db->exec('CREATE TABLE memberships (team_id INT NOT NULL, user_id INT NOT NULL, rank_name VARCHAR(32) NULL, PRIMARY KEY (team_id, user_id))');
        $db->exec('CREATE TABLE logs (line VARCHAR(255) NULL)');
        $db->exec('CREATE TABLE `odd ``name` (id INT PRIMARY KEY, v VARCHAR(10))');
        $db->exec('CREATE VIEW top_players AS SELECT id, name FROM players');
        $insert = $db->prepare('INSERT INTO players (name, score, notes, blob_col) VALUES (?, ?, ?, ?)');
        for ($i = 1; $i <= 30; ++$i) {
            $insert->execute(['player' . $i, $i * 10, $i === 7 ? 'needle in notes' : null, $i === 3 ? "\xff\xfe\x00\x01" : null]);
        }
        $db->exec("INSERT INTO memberships VALUES (1, 1, 'owner'), (1, 2, 'member'), (2, 1, 'member')");
        $db->exec("INSERT INTO logs VALUES ('a'), ('b')");
        $db->exec("INSERT INTO `odd ``name` VALUES (1, 'x')");
    }

    protected function tearDown(): void
    {
        App::getInstance(true)->getConfig()->setSetting(ConfigInterface::SERVER_DATABASE_BROWSER_ENABLED, $this->originalBrowserFlag);
        $pdo = Database::getPdoConnection();
        if ($this->serverDatabaseId > 0) {
            $pdo->prepare('DELETE FROM featherpanel_server_databases WHERE id = :id')->execute(['id' => $this->serverDatabaseId]);
        }
        if ($this->hostId > 0) {
            $pdo->prepare('DELETE FROM featherpanel_databases WHERE id = :id')->execute(['id' => $this->hostId]);
        }
        try {
            $pdo->exec('DROP DATABASE IF EXISTS `' . $this->dbName . '`');
            $pdo->exec("DROP USER IF EXISTS '" . $this->dbUser . "'@'%'");
            $pdo->exec("DROP USER IF EXISTS '" . $this->dbUser . "'@'localhost'");
        } catch (\PDOException) {
        }
        $this->cleanupPanel();
    }

    public function testListsTablesWithEstimatesAndTypes(): void
    {
        $tables = $this->browser()->tables();
        $byName = array_column($tables, null, 'name');
        $this->assertSame(['logs', 'memberships', 'odd `name', 'players', 'top_players'], array_keys($byName));
        $this->assertSame('view', $byName['top_players']['type']);
        $this->assertSame('table', $byName['players']['type']);
        $this->assertGreaterThan(0, $byName['players']['size_bytes']);
    }

    public function testColumnsPrimaryKeysAndPaginatedRows(): void
    {
        $browser = $this->browser();
        $table = $browser->findTable('players');
        $this->assertNotNull($table);
        $columns = $browser->columns('players');
        $this->assertSame(['id', 'name', 'score', 'notes', 'blob_col'], array_column($columns, 'name'));
        $this->assertTrue($columns[0]['primary']);
        $this->assertTrue($columns[0]['auto_increment']);
        $this->assertFalse($columns[1]['nullable']);
        $this->assertSame(['team_id', 'user_id'], $browser->primaryKey('memberships'));
        $this->assertSame([], $browser->primaryKey('logs'));

        $page = $browser->rows($table, $columns, 2, 10);
        $this->assertSame(30, $page['total']);
        $this->assertSame(3, $page['total_pages']);
        $this->assertCount(10, $page['rows']);
        $this->assertSame(11, $page['rows'][0]['id']);
        $this->assertSame('id', $page['sort_col']);

        $sorted = $browser->rows($table, $columns, 1, 5, '', 'score', 'desc');
        $this->assertSame(300, $sorted['rows'][0]['score']);

        $found = $browser->rows($table, $columns, 1, 25, 'needle');
        $this->assertSame(1, $found['total']);
        $this->assertSame(7, $found['rows'][0]['id']);

        // LIKE wildcards in the search are literal.
        $this->assertSame(0, $browser->rows($table, $columns, 1, 25, '%_%')['total']);

        // Binary data is summarised and the page size is capped.
        $capped = $browser->rows($table, $columns, 1, 5000);
        $this->assertSame(DatabaseTableBrowser::MAX_PER_PAGE, $capped['per_page']);
        $binary = array_values(array_filter($capped['rows'], static fn ($r) => $r['id'] === 3))[0]['blob_col'];
        $this->assertTrue($binary['__binary']);
        $this->assertSame(4, $binary['length']);
        $this->assertNotFalse(json_encode($capped));
    }

    public function testIdentifiersAreValidatedAgainstTheSchema(): void
    {
        $browser = $this->browser();
        $this->assertNull($browser->findTable('players; DROP TABLE players'));
        $this->assertNull($browser->findTable('players` WHERE 1=1 -- '));
        $this->assertNull($browser->findTable(''));
        $this->assertNull($browser->findTable(str_repeat('a', 65)));
        $this->assertNull($browser->findTable("players\x00"));
        $odd = $browser->findTable('odd `name');
        $this->assertNotNull($odd);
        $rows = $browser->rows($odd, $browser->columns('odd `name'), 1, 10);
        $this->assertSame('x', $rows['rows'][0]['v']);

        $table = $browser->findTable('players');
        $columns = $browser->columns('players');
        // Unknown sort columns fall back to the primary key instead of reaching SQL.
        $page = $browser->rows($table, $columns, 1, 5, '', 'id; DROP TABLE players', 'desc');
        $this->assertSame('id', $page['sort_col']);
        $this->assertNotNull($browser->findTable('players'));

        $this->expectException(DatabaseBrowserException::class);
        $browser->insert($table, $columns, ['name' => 'x', 'name` = 1, score' => 1]);
    }

    public function testInsertUpdateDeleteWithBoundValues(): void
    {
        $browser = $this->browser();
        $table = $browser->findTable('players');
        $columns = $browser->columns('players');

        $evil = "Robert'); DROP TABLE players;--";
        $insert = $browser->insert($table, $columns, ['name' => $evil, 'score' => 5, 'notes' => null]);
        $this->assertSame(1, $insert['affected_rows']);
        $id = (int) $insert['insert_id'];
        $this->assertGreaterThan(30, $id);
        $row = $this->admin()->query('SELECT * FROM players WHERE id = ' . $id)->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame($evil, $row['name']);

        $this->assertSame(1, $browser->update($table, $columns, ['id' => $id], ['score' => 99, 'notes' => 'edited'])['affected_rows']);
        $row = $this->admin()->query('SELECT * FROM players WHERE id = ' . $id)->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame(99, (int) $row['score']);
        $this->assertSame('edited', $row['notes']);

        $members = $browser->findTable('memberships');
        $memberColumns = $browser->columns('memberships');
        $this->assertSame(1, $browser->update($members, $memberColumns, ['team_id' => 1, 'user_id' => 2], ['rank_name' => 'admin'])['affected_rows']);
        $this->assertSame('admin', $this->admin()->query('SELECT rank_name FROM memberships WHERE team_id = 1 AND user_id = 2')->fetchColumn());
        $this->assertSame('owner', $this->admin()->query('SELECT rank_name FROM memberships WHERE team_id = 1 AND user_id = 1')->fetchColumn());

        $this->assertSame(1, $browser->delete($table, ['id' => $id])['affected_rows']);
        $this->assertSame(30, (int) $this->admin()->query('SELECT COUNT(*) FROM players')->fetchColumn());
        $this->assertSame(1, $browser->delete($members, ['team_id' => 2, 'user_id' => 1])['affected_rows']);
        $this->assertSame(2, (int) $this->admin()->query('SELECT COUNT(*) FROM memberships')->fetchColumn());
    }

    public function testRowKeyRulesAndReadOnlyTables(): void
    {
        $browser = $this->browser();
        $members = $browser->findTable('memberships');
        $cases = [
            fn () => $browser->delete($members, ['team_id' => 1]),
            fn () => $browser->delete($members, ['team_id' => 1, 'user_id' => 1, 'rank_name' => 'owner']),
            fn () => $browser->delete($members, ['team_id' => null, 'user_id' => 1]),
            fn () => $browser->delete($browser->findTable('logs'), ['line' => 'a']),
            fn () => $browser->delete($browser->findTable('top_players'), ['id' => 1]),
            fn () => $browser->update($browser->findTable('players'), $browser->columns('players'), ['id' => 1], ['name' => ['array']]),
            fn () => $browser->update($browser->findTable('players'), $browser->columns('players'), ['id' => 1], []),
        ];
        $codes = [];
        foreach ($cases as $case) {
            try {
                $case();
                $codes[] = 'none';
            } catch (DatabaseBrowserException $e) {
                $codes[] = $e->errorCode();
            }
        }
        $this->assertSame(['INVALID_ROW_KEY', 'INVALID_ROW_KEY', 'INVALID_ROW_KEY', 'NO_PRIMARY_KEY', 'TABLE_IS_VIEW', 'INVALID_VALUE', 'NO_VALUES'], $codes);
        $this->assertSame(3, (int) $this->admin()->query('SELECT COUNT(*) FROM memberships')->fetchColumn());
    }

    public function testControllerChecksPermissionsAndNeverReturnsCredentials(): void
    {
        $owner = $this->makeUser('owner');
        $this->makeUser('helper');
        $this->makeUser('reader');
        $this->makeUser('lister');
        $server = $this->makeServer('db', 'owner');
        $this->seedServerDatabase($server);
        $pdo = Database::getPdoConnection();
        $pdo->prepare('INSERT INTO featherpanel_server_subusers (user_id, server_id, permissions) VALUES (:u, :s, :p)')
            ->execute(['u' => $this->users['helper']['id'], 's' => $server['id'], 'p' => json_encode(['control.console'])]);
        $pdo->prepare('INSERT INTO featherpanel_server_subusers (user_id, server_id, permissions) VALUES (:u, :s, :p)')
            ->execute(['u' => $this->users['reader']['id'], 's' => $server['id'], 'p' => json_encode(['database.read', 'database.view_password'])]);
        $pdo->prepare('INSERT INTO featherpanel_server_subusers (user_id, server_id, permissions) VALUES (:u, :s, :p)')
            ->execute(['u' => $this->users['lister']['id'], 's' => $server['id'], 'p' => json_encode(['database.read'])]);

        $controller = new ServerDatabaseBrowserController();

        // Switched off: every endpoint answers FEATURE_DISABLED, even for the owner.
        $config = App::getInstance(true)->getConfig();
        $config->setSetting(ConfigInterface::SERVER_DATABASE_BROWSER_ENABLED, 'false');
        [$status, $body] = $this->call($controller->tables($this->req('owner'), $server, $this->serverDatabaseId));
        $this->assertSame(403, $status);
        $this->assertSame('FEATURE_DISABLED', $body['error_code'] ?? null);
        [$status, $body] = $this->call($controller->insertRow($this->req('owner', ['values' => ['name' => 'x']]), $server, $this->serverDatabaseId, 'players'));
        $this->assertSame(403, $status);
        $this->assertSame('FEATURE_DISABLED', $body['error_code'] ?? null);
        $this->assertSame(30, (int) $this->admin()->query('SELECT COUNT(*) FROM players')->fetchColumn());

        $config->setSetting(ConfigInterface::SERVER_DATABASE_BROWSER_ENABLED, 'true');
        [$status, $body] = $this->call($controller->tables($this->req('owner'), $server, $this->serverDatabaseId));
        $this->assertSame(200, $status, json_encode($body));
        $this->assertContains('players', array_column($body['data']['tables'], 'name'));
        $raw = json_encode($body);
        $this->assertStringNotContainsString($this->dbPass, $raw);
        $this->assertStringNotContainsString('"password"', $raw);

        $this->assertSame(403, $this->call($controller->tables($this->req('helper'), $server, $this->serverDatabaseId))[0]);
        // database.read alone only lists databases; the data needs database.view_password too.
        $this->assertSame(403, $this->call($controller->tables($this->req('lister'), $server, $this->serverDatabaseId))[0]);
        $this->assertSame(403, $this->call($controller->table($this->req('lister'), $server, $this->serverDatabaseId, 'players'))[0]);

        [$status, $body] = $this->call($controller->table($this->req('reader', [], ['per_page' => 5, 'page' => 1]), $server, $this->serverDatabaseId, 'players'));
        $this->assertSame(200, $status);
        $this->assertCount(5, $body['data']['rows']);
        $this->assertSame(['id'], $body['data']['primary_key']);
        $this->assertSame(404, $this->call($controller->table($this->req('reader'), $server, $this->serverDatabaseId, 'nope'))[0]);

        // Readers cannot change rows; owners can.
        $this->assertSame(403, $this->call($controller->insertRow($this->req('reader', ['values' => ['name' => 'r']]), $server, $this->serverDatabaseId, 'players'))[0]);
        [$status, $body] = $this->call($controller->insertRow($this->req('owner', ['values' => ['name' => 'new one', 'score' => 1]]), $server, $this->serverDatabaseId, 'players'));
        $this->assertSame(201, $status, json_encode($body));
        $newId = (int) $body['data']['insert_id'];
        [$status] = $this->call($controller->updateRow($this->req('owner', ['key' => ['id' => $newId], 'values' => ['score' => 7]]), $server, $this->serverDatabaseId, 'players'));
        $this->assertSame(200, $status);
        [$status, $body] = $this->call($controller->updateRow($this->req('owner', ['key' => ['id' => $newId], 'values' => ['missing_col' => 7]]), $server, $this->serverDatabaseId, 'players'));
        $this->assertSame(422, $status);
        $this->assertSame('UNKNOWN_COLUMN', $body['error_code'] ?? null);
        [$status] = $this->call($controller->deleteRow($this->req('owner', ['key' => ['id' => $newId]]), $server, $this->serverDatabaseId, 'players'));
        $this->assertSame(200, $status);
        $this->assertSame(0, (int) $this->admin()->query('SELECT COUNT(*) FROM players WHERE id = ' . $newId)->fetchColumn());

        // A database of another server is not reachable through this server.
        $other = $this->makeServer('other', 'owner');
        $this->assertSame(404, $this->call($controller->tables($this->req('owner'), $other, $this->serverDatabaseId))[0]);
        $this->assertNotEmpty($owner);
    }

    private function seedServerDatabase(array $server): void
    {
        $pdo = Database::getPdoConnection();
        $pdo->prepare('INSERT INTO featherpanel_databases (name, database_type, database_port, database_username, database_password, database_host) VALUES (:n, :t, :p, :u, :pw, :h)')
            ->execute(['n' => 'px-host-' . $this->suffix, 't' => 'mariadb', 'p' => $this->port(), 'u' => 'unused', 'pw' => 'unused', 'h' => $this->host()]);
        $this->hostId = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO featherpanel_server_databases (server_id, database_host_id, `database`, username, remote, password) VALUES (:s, :h, :d, :u, :r, :p)')
            ->execute(['s' => $server['id'], 'h' => $this->hostId, 'd' => $this->dbName, 'u' => $this->dbUser, 'r' => '%', 'p' => $this->dbPass]);
        $this->serverDatabaseId = (int) $pdo->lastInsertId();
    }

    private function browser(): DatabaseTableBrowser
    {
        return DatabaseTableBrowser::connect([
            'database_host' => $this->host(),
            'database_port' => $this->port(),
            'database' => $this->dbName,
            'username' => $this->dbUser,
            'password' => $this->dbPass,
        ]);
    }

    private function admin(): \PDO
    {
        $pdo = new \PDO('mysql:host=' . $this->host() . ';port=' . $this->port() . ';dbname=' . $this->dbName . ';charset=utf8mb4', (string) App::env('DATABASE_USER'), (string) App::env('DATABASE_PASSWORD'));
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);

        return $pdo;
    }

    private function host(): string
    {
        return (string) App::env('DATABASE_HOST', '127.0.0.1');
    }

    private function port(): int
    {
        return (int) App::env('DATABASE_PORT', '3306');
    }
}
