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
use App\Chat\Spell;
use App\Chat\Database;
use App\Chat\SpellGitEntry;
use App\Chat\SpellRevision;
use App\Chat\SpellVariable;
use PHPUnit\Framework\TestCase;
use App\Chat\SpellGitRepository;
use App\Services\Spells\SpellGitSync;
use Symfony\Component\HttpFoundation\Request;
use App\Controllers\Admin\SpellGitRepositoriesController;

/**
 * Custom Git repositories against a real bare repository on disk: sync, discovery, import,
 * update, credential handling and validation.
 */
class SpellGitRepositoryTest extends TestCase
{
    private \PDO $pdo;
    private string $suffix;
    private string $fixtureDir = '';
    private string $bare = '';
    private string $work = '';
    private int $realmId = 0;
    private ?int $createdAdminId = null;
    /** @var array<string, mixed> */
    private array $admin = [];
    /** @var list<int> */
    private array $repoIds = [];
    private string | false $previousLocal = false;

    protected function setUp(): void
    {
        if (trim((string) shell_exec('command -v git')) === '') {
            $this->markTestSkipped('git is not installed');
        }
        try {
            App::getInstance(false, true, true);
            $this->pdo = Database::getPdoConnection();
            $this->pdo->query('SELECT 1 FROM ' . SpellGitRepository::getTableName() . ' LIMIT 1');
        } catch (\Throwable $e) {
            $this->markTestSkipped('Database not available: ' . $e->getMessage());
        }
        $this->previousLocal = getenv('SPELL_GIT_ALLOW_LOCAL');
        $this->setLocal(true);

        $this->suffix = bin2hex(random_bytes(4));
        $this->pdo->prepare('INSERT INTO featherpanel_realms (name) VALUES (?)')->execute(['git-realm-' . $this->suffix]);
        $this->realmId = (int) $this->pdo->lastInsertId();
        $admin = $this->pdo->query('SELECT * FROM featherpanel_users ORDER BY id ASC LIMIT 1')->fetch(\PDO::FETCH_ASSOC);
        if (!is_array($admin)) {
            // A freshly migrated database (as in CI) has no users yet, so create one to act as.
            $uuid = sprintf('%s-%s-%s-%s-%s', bin2hex(random_bytes(4)), bin2hex(random_bytes(2)), bin2hex(random_bytes(2)), bin2hex(random_bytes(2)), bin2hex(random_bytes(6)));
            $this->pdo->prepare('INSERT INTO featherpanel_users (username, first_name, last_name, email, password, remember_token, uuid, role_id) VALUES (?, ?, ?, ?, ?, ?, ?, 1)')
                ->execute(['git-admin-' . $this->suffix, 'Git', 'Admin', 'git-admin-' . $this->suffix . '@example.com', 'x', bin2hex(random_bytes(16)), $uuid]);
            $this->createdAdminId = (int) $this->pdo->lastInsertId();
            $admin = $this->pdo->query('SELECT * FROM featherpanel_users WHERE id = ' . $this->createdAdminId)->fetch(\PDO::FETCH_ASSOC);
        }
        $this->admin = (array) $admin;
        $this->assertNotEmpty($this->admin['uuid'] ?? null, 'Admin user must have a uuid');

        $this->fixtureDir = SpellGitSync::baseDir() . '/test-' . $this->suffix;
        $this->bare = $this->fixtureDir . '/eggs.git';
        $this->work = $this->fixtureDir . '/work';
        mkdir($this->work, 0700, true);
        $this->git(['init', '--quiet', '--bare', '--initial-branch=main', $this->bare]);
        $this->git(['init', '--quiet', '--initial-branch=main', $this->work]);
        mkdir($this->work . '/eggs/minecraft', 0700, true);
        mkdir($this->work . '/eggs/tools', 0700, true);
        file_put_contents($this->work . '/eggs/minecraft/egg-paper.json', $this->egg('Paper', 'java -jar paper.jar'));
        file_put_contents($this->work . '/eggs/tools/egg-tool.json', $this->egg('Tool', 'node index.js', 'PTDL_v1'));
        file_put_contents($this->work . '/package.json', '{"name":"not-an-egg","version":"1.0.0","scripts":{"test":"x"}}');
        file_put_contents($this->work . '/README.md', '# Eggs');
        symlink('/etc/hostname', $this->work . '/linked-egg.json');
        $this->commitAndPush('Initial eggs');
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            foreach ($this->repoIds as $id) {
                $this->pdo->prepare('DELETE FROM featherpanel_spells WHERE id IN (SELECT spell_id FROM ' . SpellGitEntry::getTableName() . ' WHERE repository_id = ? AND spell_id IS NOT NULL)')->execute([$id]);
                SpellGitRepository::delete($id);
            }
            if ($this->createdAdminId !== null) {
                $this->pdo->prepare('DELETE FROM featherpanel_activity WHERE user_uuid IN (SELECT uuid FROM featherpanel_users WHERE id = ?)')->execute([$this->createdAdminId]);
                $this->pdo->prepare('DELETE FROM featherpanel_users WHERE id = ?')->execute([$this->createdAdminId]);
                $this->createdAdminId = null;
            }
            if ($this->realmId > 0) {
                $this->pdo->prepare('DELETE FROM featherpanel_spells WHERE realm_id = ?')->execute([$this->realmId]);
                $this->pdo->prepare('DELETE FROM featherpanel_realms WHERE id = ?')->execute([$this->realmId]);
            }
        }
        if ($this->fixtureDir !== '') {
            SpellGitSync::removeTree($this->fixtureDir);
        }
        $this->setLocal($this->previousLocal === false ? null : $this->previousLocal);
    }

    public function testSyncDiscoversEggsAndImportsAndUpdates(): void
    {
        $repo = $this->createRepo(['name' => 'Local eggs', 'git_url' => $this->bare, 'branch' => 'main']);
        $this->assertSame('never', $repo['last_sync_status']);

        $sync = $this->call('sync', [], $repo['id']);
        $this->assertSame(200, $sync['status'], json_encode($sync));
        $this->assertSame('ok', $sync['data']['repository']['last_sync_status']);
        $this->assertSame($this->head(), $sync['data']['repository']['last_commit_sha']);
        $this->assertSame(2, $sync['data']['result']['entries']);

        $eggs = $this->call('eggs', [], $repo['id'])['data']['eggs'];
        $this->assertSame(['eggs/minecraft/egg-paper.json', 'eggs/tools/egg-tool.json'], array_column($eggs, 'path'));
        $this->assertSame(['new', 'new'], array_column($eggs, 'status'));
        $this->assertSame('Paper ' . $this->suffix, $eggs[0]['name']);
        $this->assertArrayNotHasKey('content', $eggs[0]);

        // Import the Paper egg into the realm.
        $import = $this->call('import', ['entry_ids' => [$eggs[0]['id']], 'realm_id' => $this->realmId], $repo['id']);
        $this->assertSame(200, $import['status'], json_encode($import));
        $this->assertSame('created', $import['data']['results'][0]['action']);
        $spellId = $import['data']['results'][0]['spell_id'];
        $spell = Spell::getSpellById($spellId);
        $this->assertSame($this->realmId, (int) $spell['realm_id']);
        $this->assertSame('java -jar paper.jar', $spell['startup']);
        $this->assertSame(['SERVER_JARFILE'], array_column(SpellVariable::getVariablesBySpellId($spellId), 'env_variable'));
        $statuses = array_column($import['data']['eggs'], 'status', 'path');
        $this->assertSame('imported', $statuses['eggs/minecraft/egg-paper.json']);

        // Importing again without changes does nothing.
        $again = $this->call('import', ['entry_ids' => [$eggs[0]['id']], 'realm_id' => $this->realmId], $repo['id']);
        $this->assertSame('unchanged', $again['data']['results'][0]['action']);

        // A new commit changes the egg: the browser offers an update, importing applies it in place.
        file_put_contents($this->work . '/eggs/minecraft/egg-paper.json', $this->egg('Paper', 'java -Xms128M -jar paper.jar', 'PTDL_v2', true));
        unlink($this->work . '/eggs/tools/egg-tool.json');
        $this->commitAndPush('Update paper, drop tool');
        $sync = $this->call('sync', [], $repo['id']);
        $this->assertSame($this->head(), $sync['data']['repository']['last_commit_sha']);
        $this->assertSame(1, $sync['data']['result']['entries']);
        $eggs = $this->call('eggs', [], $repo['id'])['data']['eggs'];
        $this->assertCount(1, $eggs);
        $this->assertSame('update_available', $eggs[0]['status']);
        $this->assertSame($spellId, $eggs[0]['local_spell']['id']);

        $update = $this->call('import', ['entry_ids' => [$eggs[0]['id']], 'realm_id' => $this->realmId], $repo['id']);
        $this->assertSame('updated', $update['data']['results'][0]['action'], json_encode($update));
        $this->assertSame($spellId, $update['data']['results'][0]['spell_id']);
        $spell = Spell::getSpellById($spellId);
        $this->assertSame('java -Xms128M -jar paper.jar', $spell['startup']);
        $this->assertEqualsCanonicalizing(['SERVER_JARFILE', 'EXTRA_FLAGS'], array_column(SpellVariable::getVariablesBySpellId($spellId), 'env_variable'));
        $this->assertSame('git', SpellRevision::latest($spellId)['source']);
        $this->assertSame('imported', $update['data']['eggs'][0]['status']);

        // "create" always adds a separate copy.
        $copy = $this->call('import', ['entry_ids' => [$eggs[0]['id']], 'realm_id' => $this->realmId, 'mode' => 'create'], $repo['id']);
        $this->assertSame('created', $copy['data']['results'][0]['action']);
        $this->assertNotSame($spellId, $copy['data']['results'][0]['spell_id']);
    }

    public function testFailedSyncIsRecordedAndKeepsEntries(): void
    {
        $repo = $this->createRepo(['name' => 'Wrong branch', 'git_url' => $this->bare, 'branch' => 'main']);
        $this->assertSame(200, $this->call('sync', [], $repo['id'])['status']);

        $this->assertSame(200, $this->call('update', ['branch' => 'does-not-exist'], $repo['id'])['status']);
        $failed = $this->call('sync', [], $repo['id']);
        $this->assertSame(422, $failed['status']);
        $this->assertSame('SPELL_GIT_SYNC_FAILED', $failed['error_code']);
        $row = SpellGitRepository::getById($repo['id']);
        $this->assertSame('error', $row['last_sync_status']);
        $this->assertNotEmpty($row['last_sync_error']);
        $this->assertSame($this->head(), $row['last_commit_sha']);
        $this->assertSame(2, SpellGitEntry::countForRepository($repo['id']));
    }

    public function testCredentialsAreEncryptedAndNeverReturned(): void
    {
        $token = 'ghp_' . bin2hex(random_bytes(16));
        $repo = $this->createRepo(['name' => 'Private', 'git_url' => 'https://git.example.invalid/org/eggs.git', 'auth_type' => 'http_token', 'auth_secret' => $token]);
        $this->assertTrue($repo['has_auth_secret']);
        $this->assertArrayNotHasKey('auth_secret', $repo);
        $this->assertArrayNotHasKey('auth_secret_encrypted', $repo);

        $raw = SpellGitRepository::getById($repo['id']);
        $this->assertNotSame($token, $raw['auth_secret_encrypted']);
        $this->assertStringNotContainsString($token, (string) $raw['auth_secret_encrypted']);
        $this->assertSame($token, SpellGitRepository::credentials($raw)['secret']);

        foreach ([$this->call('index', []), $this->call('show', [], $repo['id']), $this->call('eggs', [], $repo['id'])] as $response) {
            $this->assertStringNotContainsString($token, (string) json_encode($response));
        }

        // Saving without a new secret keeps it; switching to basic needs a username and new secret.
        $this->assertSame(200, $this->call('update', ['name' => 'Private 2'], $repo['id'])['status']);
        $this->assertSame($token, SpellGitRepository::credentials((array) SpellGitRepository::getById($repo['id']))['secret']);
        $this->assertSame('SPELL_GIT_MISSING_CREDENTIALS', $this->call('update', ['auth_type' => 'http_basic', 'auth_username' => 'bob'], $repo['id'])['error_code']);
        $basic = $this->call('update', ['auth_type' => 'http_basic', 'auth_username' => 'bob', 'auth_secret' => 'pw-' . $this->suffix], $repo['id']);
        $this->assertSame('bob', $basic['data']['repository']['auth_username']);
        $this->assertStringNotContainsString('pw-' . $this->suffix, (string) json_encode($basic));

        // A failing fetch never shows the secret.
        $sync = $this->call('sync', [], $repo['id']);
        $this->assertSame(422, $sync['status']);
        $this->assertStringNotContainsString('pw-' . $this->suffix, (string) json_encode($sync));
        $this->assertStringNotContainsString('pw-' . $this->suffix, (string) SpellGitRepository::getById($repo['id'])['last_sync_error']);

        // Switching to no authentication removes the stored credentials.
        $none = $this->call('update', ['auth_type' => 'none'], $repo['id']);
        $this->assertFalse($none['data']['repository']['has_auth_secret']);
        $this->assertNull(SpellGitRepository::getById($repo['id'])['auth_secret_encrypted']);
    }

    public function testRedaction(): void
    {
        $secret = 'tok_' . bin2hex(random_bytes(10));
        $text = "fatal: could not read from https://bob:{$secret}@example.com/x.git and " . $secret . "\n-----BEGIN OPENSSH PRIVATE KEY-----\nabc\n-----END OPENSSH PRIVATE KEY-----";
        $redacted = SpellGitSync::redact($text, [$secret]);
        $this->assertStringNotContainsString($secret, $redacted);
        $this->assertStringNotContainsString('bob:', $redacted);
        $this->assertStringNotContainsString('abc', $redacted);
        $this->assertStringContainsString('https://[redacted]@example.com', $redacted);
    }

    public function testValidation(): void
    {
        $this->assertSame('SPELL_GIT_INVALID_URL', $this->call('create', ['name' => 'x', 'git_url' => 'https://user:pass@example.com/r.git'])['error_code']);
        $this->assertSame('SPELL_GIT_INVALID_URL', $this->call('create', ['name' => 'x', 'git_url' => 'ext::sh -c touch% /tmp/x'])['error_code']);
        $this->assertSame('SPELL_GIT_INVALID_URL', $this->call('create', ['name' => 'x', 'git_url' => '--upload-pack=touch /tmp/x'])['error_code']);
        $this->assertSame('SPELL_GIT_INVALID_URL', $this->call('create', ['name' => 'x', 'git_url' => 'git@example.com:org/r.git', 'auth_type' => 'http_token', 'auth_secret' => 'x'])['error_code']);
        $this->assertSame('SPELL_GIT_INVALID_BRANCH', $this->call('create', ['name' => 'x', 'git_url' => $this->bare, 'branch' => '-x'])['error_code']);
        $this->assertSame('SPELL_GIT_INVALID_BRANCH', $this->call('create', ['name' => 'x', 'git_url' => $this->bare, 'branch' => 'a..b'])['error_code']);
        $this->assertSame('INVALID_SSH_KEY', $this->call('create', ['name' => 'x', 'git_url' => 'git@example.com:org/r.git', 'auth_type' => 'ssh_key', 'auth_secret' => 'not a key'])['error_code']);
        $this->assertSame('INVALID_SSH_HOST_KEY', $this->call('create', ['name' => 'x', 'git_url' => $this->bare, 'ssh_host_key' => 'garbage'])['error_code']);
        $this->assertSame('INVALID_SYNC_INTERVAL', $this->call('create', ['name' => 'x', 'git_url' => $this->bare, 'sync_interval_minutes' => 1])['error_code']);
        $this->assertSame(201, $this->call('create', ['name' => 'ssh ok', 'git_url' => $this->bare, 'ssh_host_key' => 'github.com ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl'])['status']);
        $this->repoIds[] = (int) $this->pdo->query('SELECT MAX(id) FROM ' . SpellGitRepository::getTableName())->fetchColumn();

        // Local repositories need SPELL_GIT_ALLOW_LOCAL.
        $this->setLocal(false);
        $this->assertSame('SPELL_GIT_INVALID_URL', $this->call('create', ['name' => 'x', 'git_url' => $this->bare])['error_code']);
        $this->assertSame('SPELL_GIT_INVALID_URL', $this->call('create', ['name' => 'x', 'git_url' => 'file://' . $this->bare])['error_code']);
        $this->assertSame('SPELL_GIT_INVALID_URL', $this->call('create', ['name' => 'x', 'git_url' => 'http://127.0.0.1/r.git'])['error_code']);
    }

    public function testAutoSyncIsDueAfterItsInterval(): void
    {
        $now = time();
        $this->assertFalse(SpellGitRepository::isDue(['auto_sync' => 0, 'last_synced_at' => null], $now));
        $this->assertTrue(SpellGitRepository::isDue(['auto_sync' => 1, 'last_synced_at' => null], $now));
        $this->assertFalse(SpellGitRepository::isDue(['auto_sync' => 1, 'sync_interval_minutes' => 30, 'last_synced_at' => date('Y-m-d H:i:s', $now - 600)], $now));
        $this->assertTrue(SpellGitRepository::isDue(['auto_sync' => 1, 'sync_interval_minutes' => 30, 'last_synced_at' => date('Y-m-d H:i:s', $now - 1801)], $now));

        $repo = $this->createRepo(['name' => 'Auto', 'git_url' => $this->bare, 'auto_sync' => true, 'sync_interval_minutes' => 15]);
        $due = array_column(SpellGitRepository::dueForAutoSync($now), 'id');
        $this->assertContains((string) $repo['id'], array_map('strval', $due));

        require_once __DIR__ . '/../../../storage/cron/php/BSpellGitRepositorySync.php';
        putenv('FP_CRON_FORCE=1');
        ob_start();
        try {
            (new \App\Cron\BSpellGitRepositorySync())->run();
        } finally {
            ob_end_clean();
            putenv('FP_CRON_FORCE');
        }
        $row = SpellGitRepository::getById($repo['id']);
        $this->assertSame('ok', $row['last_sync_status']);
        $this->assertSame(2, SpellGitEntry::countForRepository($repo['id']));
        $this->assertNotContains((string) $repo['id'], array_map('strval', array_column(SpellGitRepository::dueForAutoSync(), 'id')));
    }

    public function testAskpassAnswersUsernameAndSecret(): void
    {
        $script = SpellGitSync::baseDir() . '/test-askpass-' . $this->suffix . '.sh';
        file_put_contents($script, SpellGitSync::askpassScript());
        chmod($script, 0700);
        try {
            $env = ['FP_GIT_ASKPASS_USERNAME' => 'alice', 'FP_GIT_ASKPASS_SECRET' => 's3cr$t value', 'PATH' => '/usr/bin:/bin'];
            $run = static function (string $prompt) use ($script, $env): string {
                $p = proc_open([$script, $prompt], [1 => ['pipe', 'w']], $pipes, null, $env);
                $out = (string) stream_get_contents($pipes[1]);
                fclose($pipes[1]);
                proc_close($p);

                return $out;
            };
            $this->assertSame("alice\n", $run("Username for 'https://example.com': "));
            $this->assertSame('s3cr$t value' . "\n", $run("Password for 'https://alice@example.com': "));
        } finally {
            @unlink($script);
        }
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function createRepo(array $body): array
    {
        $result = $this->call('create', $body);
        $this->assertSame(201, $result['status'], json_encode($result));
        $this->repoIds[] = (int) $result['data']['repository']['id'];

        return $result['data']['repository'];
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
        $controller = new SpellGitRepositoriesController();
        $response = $id === null ? $controller->{$method}($request) : $controller->{$method}($request, $id);
        $decoded = json_decode((string) $response->getContent(), true);
        $decoded['status'] = $response->getStatusCode();

        return $decoded;
    }

    private function egg(string $name, string $startup, string $version = 'PTDL_v2', bool $extraVariable = false): string
    {
        $variables = [[
            'name' => 'Server Jar File', 'description' => 'Jar to run', 'env_variable' => 'SERVER_JARFILE', 'default_value' => 'server.jar',
            'user_viewable' => true, 'user_editable' => true, 'rules' => 'required|string|max:64', 'field_type' => 'text',
        ]];
        if ($extraVariable) {
            $variables[] = [
                'name' => 'Extra flags', 'description' => 'Extra JVM flags', 'env_variable' => 'EXTRA_FLAGS', 'default_value' => '',
                'user_viewable' => true, 'user_editable' => true, 'rules' => 'nullable|string', 'field_type' => 'text',
            ];
        }

        return (string) json_encode([
            '_comment' => 'Test egg',
            'meta' => ['version' => $version, 'update_url' => null],
            'exported_at' => '2026-12-11T12:00:00+00:00',
            'name' => $name . ' ' . $this->suffix,
            'author' => 'git-test@example.com',
            'description' => $name . ' from a Git repository',
            'features' => ['eula'],
            'docker_images' => ['Java 21' => 'ghcr.io/pterodactyl/yolks:java_21'],
            'file_denylist' => [],
            'startup' => $startup,
            'config' => [
                'files' => '{"server.properties":{"parser":"properties","find":{"server-port":"{{server.build.default.port}}"}}}',
                'startup' => '{"done":")! For help, type "}',
                'logs' => '{}',
                'stop' => 'stop',
            ],
            'scripts' => ['installation' => ['script' => "#!/bin/ash\necho install", 'container' => 'alpine:3.4', 'entrypoint' => 'ash']],
            'variables' => $variables,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }

    private function commitAndPush(string $message): void
    {
        $this->git(['-C', $this->work, 'add', '-A']);
        $this->git(['-C', $this->work, '-c', 'user.name=Test', '-c', 'user.email=test@example.com', 'commit', '--quiet', '-m', $message]);
        $this->git(['-C', $this->work, 'push', '--quiet', $this->bare, 'main']);
    }

    private function head(): string
    {
        return trim($this->git(['--git-dir=' . $this->bare, 'rev-parse', 'main']));
    }

    /**
     * @param list<string> $args
     */
    private function git(array $args): string
    {
        $env = ['PATH' => getenv('PATH') ?: '/usr/bin:/bin', 'HOME' => $this->fixtureDir, 'GIT_CONFIG_GLOBAL' => '/dev/null', 'GIT_CONFIG_NOSYSTEM' => '1'];
        $p = proc_open(array_merge(['git'], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($p);
        $this->assertSame(0, $code, 'git ' . implode(' ', $args) . ': ' . $err);

        return $out;
    }

    private function setLocal(bool | string | null $value): void
    {
        if ($value === null) {
            putenv('SPELL_GIT_ALLOW_LOCAL');
            unset($_ENV['SPELL_GIT_ALLOW_LOCAL'], $_SERVER['SPELL_GIT_ALLOW_LOCAL']);

            return;
        }
        $string = is_bool($value) ? ($value ? 'true' : 'false') : $value;
        putenv('SPELL_GIT_ALLOW_LOCAL=' . $string);
        $_ENV['SPELL_GIT_ALLOW_LOCAL'] = $string;
        $_SERVER['SPELL_GIT_ALLOW_LOCAL'] = $string;
    }
}
