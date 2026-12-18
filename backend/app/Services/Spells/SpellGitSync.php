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

namespace App\Services\Spells;

use App\App;
use App\Chat\Spell;
use App\Chat\Database;
use App\Chat\SpellGitEntry;
use App\Helpers\SafeUrlFetcher;
use App\Chat\SpellGitRepository;
use App\Services\Placement\PlacementLock;

/**
 * Fetches custom Git repositories and finds the egg/spell files in them.
 *
 * Git always runs without a shell, without prompts and without the user's or system's Git
 * configuration. Credentials reach Git only through environment variables read by a temporary
 * askpass script, or a temporary key file for SSH, and are removed right after. Errors are
 * redacted before they are stored or returned.
 */
final class SpellGitSync
{
    public const MAX_SCANNED_FILES = 5000;
    public const MAX_ENTRIES = 500;
    public const MAX_FILE_BYTES = 2097152;
    public const MAX_DEPTH = 10;
    public const GIT_TIMEOUT = 120;
    public const EXTENSIONS = ['json', 'yaml', 'yml'];

    /**
     * Whether local paths, file:// URLs and private hosts may be used (SPELL_GIT_ALLOW_LOCAL=true).
     */
    public static function localAllowed(): bool
    {
        $value = strtolower((string) App::env('SPELL_GIT_ALLOW_LOCAL', 'false'));

        return in_array($value, ['1', 'true', 'yes', 'on'], true);
    }

    /**
     * Kind of a Git URL: http, ssh or local; null when it is not supported.
     */
    public static function urlKind(string $url): ?string
    {
        if (preg_match('#^https?://#i', $url)) {
            return 'http';
        }
        if (preg_match('#^ssh://#i', $url) || preg_match('#^[A-Za-z0-9._-]+@[A-Za-z0-9.-]+:(?!//)\S+$#', $url)) {
            return 'ssh';
        }
        if (preg_match('#^file://#i', $url) || str_starts_with($url, '/')) {
            return 'local';
        }

        return null;
    }

    /**
     * Validate a Git URL for an auth type. Returns an error message or null.
     */
    public static function validateUrl(string $url, string $authType, bool $checkHost = true): ?string
    {
        if ($url === '' || strlen($url) > 2048 || preg_match('/[\s\x00-\x1F\x7F]/', $url) || str_starts_with($url, '-')) {
            return 'Enter a valid Git URL.';
        }
        $kind = self::urlKind($url);
        if ($kind === null) {
            return 'Only https://, http://, ssh:// and user@host:path Git URLs are supported.';
        }
        if ($kind === 'local') {
            return self::localAllowed() ? null : 'Local repositories are turned off on this panel.';
        }
        if ($kind === 'http') {
            $parts = parse_url($url);
            if (!is_array($parts) || empty($parts['host'])) {
                return 'Enter a valid Git URL.';
            }
            if (isset($parts['user']) || isset($parts['pass'])) {
                return 'Do not put credentials in the URL. Use the authentication fields instead.';
            }
            if ($authType === SpellGitRepository::AUTH_SSH_KEY) {
                return 'SSH key authentication needs an SSH URL (ssh:// or user@host:path).';
            }
            if ($checkHost && !self::localAllowed() && !SafeUrlFetcher::isAllowedUrl($url)) {
                return 'This URL points to a private or unreachable address.';
            }

            return null;
        }
        // ssh
        if (in_array($authType, [SpellGitRepository::AUTH_HTTP_TOKEN, SpellGitRepository::AUTH_HTTP_BASIC], true)) {
            return 'HTTP authentication needs an https:// or http:// URL.';
        }
        $host = self::sshHost($url);
        if ($host === null) {
            return 'Enter a valid Git URL.';
        }
        if ($checkHost && !self::localAllowed()) {
            $ips = SafeUrlFetcher::resolveHost($host);
            if ($ips === []) {
                return 'This URL points to a private or unreachable address.';
            }
            foreach ($ips as $ip) {
                if (!SafeUrlFetcher::isPublicIp($ip)) {
                    return 'This URL points to a private or unreachable address.';
                }
            }
        }

        return null;
    }

    public static function sshHost(string $url): ?string
    {
        if (preg_match('#^ssh://#i', $url)) {
            $host = parse_url($url, PHP_URL_HOST);

            return is_string($host) && $host !== '' ? $host : null;
        }
        if (preg_match('#^[A-Za-z0-9._-]+@([A-Za-z0-9.-]+):#', $url, $m)) {
            return $m[1];
        }

        return null;
    }

    public static function validBranch(string $branch): bool
    {
        return $branch !== ''
            && strlen($branch) <= 191
            && preg_match('#^[A-Za-z0-9._/-]+$#', $branch) === 1
            && !str_starts_with($branch, '-')
            && !str_starts_with($branch, '/')
            && !str_ends_with($branch, '/')
            && !str_ends_with($branch, '.lock')
            && !str_contains($branch, '..')
            && !str_contains($branch, '//');
    }

    /**
     * Fetch the repository, find its eggs and store them. The outcome is recorded on the repository.
     *
     * @param array<string, mixed> $repo repository row
     *
     * @return array{status: string, commit_sha: string|null, entries: int, skipped: int, error: string|null}
     */
    public static function syncRepository(array $repo): array
    {
        $id = (int) $repo['id'];
        $credentials = SpellGitRepository::credentials($repo);
        $secrets = array_values(array_filter([$credentials['secret'], $credentials['username']], static fn ($v) => is_string($v) && strlen($v) >= 3));

        $lock = PlacementLock::acquire(Database::getPdoConnection(), 'fp_spell_git_sync_' . $id, 0);
        if ($lock === null) {
            return ['status' => SpellGitRepository::STATUS_ERROR, 'commit_sha' => null, 'entries' => 0, 'skipped' => 0, 'error' => 'A sync of this repository is already running.'];
        }

        try {
            $work = self::workDir((string) $repo['uuid']);
            try {
                $commit = self::fetch($repo, $credentials, $work);
                $scan = self::scan($work);
            } finally {
                self::removeTree($work);
            }
            SpellGitEntry::replaceForRepository($id, $scan['entries'], $commit);
            SpellGitRepository::recordSync($id, SpellGitRepository::STATUS_OK, $commit, null);

            return ['status' => SpellGitRepository::STATUS_OK, 'commit_sha' => $commit, 'entries' => count($scan['entries']), 'skipped' => $scan['skipped'], 'error' => null];
        } catch (\Throwable $e) {
            $message = self::redact($e instanceof SpellGitSyncException ? $e->getMessage() : 'Sync failed: ' . $e->getMessage(), $secrets);
            SpellGitRepository::recordSync($id, SpellGitRepository::STATUS_ERROR, null, $message);

            return ['status' => SpellGitRepository::STATUS_ERROR, 'commit_sha' => null, 'entries' => 0, 'skipped' => 0, 'error' => $message];
        } finally {
            $lock->release();
        }
    }

    /**
     * Shallow clone of the configured branch into $work. Returns the commit SHA.
     *
     * @param array<string, mixed> $repo
     * @param array{username: string|null, secret: string|null} $credentials
     */
    public static function fetch(array $repo, array $credentials, string $work): string
    {
        $url = trim((string) $repo['git_url']);
        $branch = trim((string) ($repo['branch'] ?? 'main'));
        $authType = (string) ($repo['auth_type'] ?? SpellGitRepository::AUTH_NONE);
        $secrets = array_values(array_filter([$credentials['secret'], $credentials['username']], static fn ($v) => is_string($v) && strlen($v) >= 3));

        $error = self::validateUrl($url, $authType);
        if ($error !== null) {
            throw new SpellGitSyncException($error, 'SPELL_GIT_INVALID_URL');
        }
        if (!self::validBranch($branch)) {
            throw new SpellGitSyncException('Enter a valid branch name.', 'SPELL_GIT_INVALID_BRANCH');
        }

        $helper = $work . '/.fp-helper';
        $checkout = $work . '/checkout';
        if (!@mkdir($helper, 0700, true) && !is_dir($helper)) {
            throw new SpellGitSyncException('Could not create the working directory.', 'SPELL_GIT_STORAGE');
        }

        $protocols = self::localAllowed() ? 'https:http:ssh:file' : 'https:http:ssh';
        $env = [
            'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
            'HOME' => $helper,
            'LC_ALL' => 'C',
            'GIT_TERMINAL_PROMPT' => '0',
            'GIT_CONFIG_NOSYSTEM' => '1',
            'GIT_CONFIG_GLOBAL' => '/dev/null',
            'GIT_ALLOW_PROTOCOL' => $protocols,
            'GIT_LFS_SKIP_SMUDGE' => '1',
            'GIT_ASKPASS' => '/bin/false',
            'SSH_ASKPASS' => '/bin/false',
        ];

        $secret = (string) ($credentials['secret'] ?? '');
        $username = (string) ($credentials['username'] ?? '');
        if ($authType === SpellGitRepository::AUTH_HTTP_TOKEN || $authType === SpellGitRepository::AUTH_HTTP_BASIC) {
            if ($secret === '') {
                throw new SpellGitSyncException('This repository needs a token or password.', 'SPELL_GIT_MISSING_CREDENTIALS');
            }
            if ($authType === SpellGitRepository::AUTH_HTTP_BASIC && $username === '') {
                throw new SpellGitSyncException('This repository needs a username.', 'SPELL_GIT_MISSING_CREDENTIALS');
            }
            $askpass = $helper . '/askpass.sh';
            file_put_contents($askpass, self::askpassScript());
            chmod($askpass, 0700);
            $env['GIT_ASKPASS'] = $askpass;
            $env['FP_GIT_ASKPASS_USERNAME'] = $username !== '' ? $username : 'x-access-token';
            $env['FP_GIT_ASKPASS_SECRET'] = $secret;
        }

        $sshOptions = ['-F', '/dev/null', '-o', 'BatchMode=yes', '-o', 'GlobalKnownHostsFile=/dev/null', '-o', 'ConnectTimeout=20'];
        $hostKey = trim((string) ($repo['ssh_host_key'] ?? ''));
        if ($hostKey !== '') {
            $knownHosts = $helper . '/known_hosts';
            file_put_contents($knownHosts, $hostKey . "\n");
            chmod($knownHosts, 0600);
            array_push($sshOptions, '-o', 'StrictHostKeyChecking=yes', '-o', 'UserKnownHostsFile=' . $knownHosts);
        } else {
            // Nothing pinned: the first key seen is remembered for this repository and must not change.
            $knownHosts = self::baseDir() . '/' . preg_replace('/[^a-f0-9-]/', '', (string) $repo['uuid']) . '.known_hosts';
            array_push($sshOptions, '-o', 'StrictHostKeyChecking=accept-new', '-o', 'UserKnownHostsFile=' . $knownHosts);
        }
        if ($authType === SpellGitRepository::AUTH_SSH_KEY) {
            if ($secret === '') {
                throw new SpellGitSyncException('This repository needs an SSH private key.', 'SPELL_GIT_MISSING_CREDENTIALS');
            }
            $keyFile = $helper . '/id_key';
            file_put_contents($keyFile, rtrim(str_replace("\r\n", "\n", $secret)) . "\n");
            chmod($keyFile, 0600);
            array_push($sshOptions, '-i', $keyFile, '-o', 'IdentitiesOnly=yes');
        }
        $env['GIT_SSH_COMMAND'] = 'ssh ' . implode(' ', array_map('escapeshellarg', $sshOptions));

        $result = self::git([
            '-c', 'core.symlinks=false',
            '-c', 'core.hooksPath=/dev/null',
            '-c', 'core.fsmonitor=false',
            '-c', 'credential.helper=',
            '-c', 'http.followRedirects=initial',
            'clone', '--quiet', '--depth', '1', '--single-branch', '--no-tags', '--branch', $branch,
            '--', $url, $checkout,
        ], $env, $work);
        if ($result['code'] !== 0) {
            throw new SpellGitSyncException(self::redact('Git could not fetch the repository: ' . self::lastLines($result['stderr']), $secrets), 'SPELL_GIT_FETCH_FAILED', 502);
        }

        $rev = self::git(['-C', $checkout, 'rev-parse', 'HEAD'], $env, $work, 30);
        $sha = trim($rev['stdout']);
        if ($rev['code'] !== 0 || preg_match('/^[0-9a-f]{40,64}$/', $sha) !== 1) {
            throw new SpellGitSyncException('Could not read the fetched commit.', 'SPELL_GIT_FETCH_FAILED', 502);
        }
        // Credentials are not needed past this point.
        self::removeTree($helper);

        return $sha;
    }

    /**
     * Find egg/spell files in a checkout. Symlinks are never followed.
     *
     * @return array{entries: list<array{path: string, name: string, author: string|null, description: string|null, format: string, egg_uuid: string|null, content: string, content_hash: string}>, skipped: int}
     */
    public static function scan(string $root): array
    {
        $base = is_dir($root . '/checkout') ? $root . '/checkout' : $root;
        $base = rtrim($base, '/');
        $entries = [];
        $skipped = 0;
        $scanned = 0;
        $stack = [[$base, 0]];
        while ($stack !== []) {
            [$dir, $depth] = array_pop($stack);
            $items = @scandir($dir);
            if ($items === false) {
                continue;
            }
            sort($items);
            foreach ($items as $item) {
                if ($item === '.' || $item === '..' || $item === '.git' || $item === '.fp-helper') {
                    continue;
                }
                $path = $dir . '/' . $item;
                if (is_link($path)) {
                    continue;
                }
                if (is_dir($path)) {
                    if ($depth < self::MAX_DEPTH) {
                        $stack[] = [$path, $depth + 1];
                    }
                    continue;
                }
                $ext = strtolower(pathinfo($item, PATHINFO_EXTENSION));
                if (!is_file($path) || !in_array($ext, self::EXTENSIONS, true)) {
                    continue;
                }
                if (++$scanned > self::MAX_SCANNED_FILES || count($entries) >= self::MAX_ENTRIES) {
                    break 2;
                }
                $size = @filesize($path);
                if ($size === false || $size === 0 || $size > self::MAX_FILE_BYTES) {
                    ++$skipped;
                    continue;
                }
                $content = (string) @file_get_contents($path);
                $entry = self::describe($content, substr($path, strlen($base) + 1));
                if ($entry === null) {
                    continue;
                }
                $entries[] = $entry;
            }
        }
        usort($entries, static fn (array $a, array $b): int => strcmp($a['path'], $b['path']));

        return ['entries' => $entries, 'skipped' => $skipped];
    }

    /**
     * Egg metadata for a file, or null when it is not an egg/spell.
     *
     * @return array{path: string, name: string, author: string|null, description: string|null, format: string, egg_uuid: string|null, content: string, content_hash: string}|null
     */
    public static function describe(string $content, string $path): ?array
    {
        try {
            $parsed = EggImportParser::parse($content);
        } catch (\Throwable $e) {
            return null;
        }
        $data = $parsed['data'];
        $name = is_string($data['name'] ?? null) ? trim($data['name']) : '';
        if ($name === '') {
            return null;
        }
        $hasRuntime = (is_string($data['startup'] ?? null) && trim($data['startup']) !== '')
            || (is_array($data['docker_images'] ?? null) && $data['docker_images'] !== [])
            || is_array($data['scripts']['installation'] ?? null);
        if ($parsed['format'] === 'featherpanel' && !isset($data['_featherpanel'])) {
            if (!(is_string($data['startup'] ?? null) && is_array($data['docker_images'] ?? null))) {
                return null;
            }
        } elseif (!$hasRuntime) {
            return null;
        }
        $uuid = $data['_featherpanel']['spell_metadata']['uuid'] ?? $data['uuid'] ?? null;

        return [
            'path' => $path,
            'name' => $name,
            'author' => is_string($data['author'] ?? null) ? $data['author'] : null,
            'description' => is_string($data['description'] ?? null) ? mb_substr($data['description'], 0, 2000) : null,
            'format' => $parsed['format'],
            'egg_uuid' => is_string($uuid) && $uuid !== '' && strlen($uuid) <= 64 ? $uuid : null,
            'content' => $content,
            'content_hash' => hash('sha256', $content),
        ];
    }

    /**
     * Entries of a repository with their local spell and status, without file contents.
     *
     * @return list<array<string, mixed>>
     */
    public static function describeEntries(int $repositoryId): array
    {
        $out = [];
        foreach (SpellGitEntry::forRepository($repositoryId) as $entry) {
            $out[] = self::publicEntry($entry);
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $entry
     *
     * @return array<string, mixed>
     */
    public static function publicEntry(array $entry): array
    {
        $match = self::localSpellFor($entry);
        $linked = $match !== null && $match['via'] === 'link';
        if ($linked) {
            $status = ($entry['imported_hash'] ?? null) === $entry['content_hash'] ? 'imported' : 'update_available';
        } elseif ($match !== null) {
            $status = 'matched';
        } else {
            $status = 'new';
        }

        return [
            'id' => (int) $entry['id'],
            'path' => (string) $entry['path'],
            'name' => (string) $entry['name'],
            'author' => $entry['author'] ?? null,
            'description' => $entry['description'] ?? null,
            'format' => $entry['format'] ?? null,
            'content_hash' => (string) $entry['content_hash'],
            'commit_sha' => $entry['commit_sha'] ?? null,
            'status' => $status,
            'local_spell' => $match === null ? null : [
                'id' => (int) $match['spell']['id'],
                'uuid' => (string) $match['spell']['uuid'],
                'name' => (string) $match['spell']['name'],
                'realm_id' => (int) $match['spell']['realm_id'],
                'matched_by' => $match['via'],
            ],
        ];
    }

    /**
     * The local spell for an entry: the one imported from it, else one with the same egg UUID,
     * else one with the same name and author.
     *
     * @param array<string, mixed> $entry
     *
     * @return array{spell: array<string, mixed>, via: string}|null
     */
    public static function localSpellFor(array $entry): ?array
    {
        $spellId = (int) ($entry['spell_id'] ?? 0);
        if ($spellId > 0 && ($spell = Spell::getSpellById($spellId))) {
            return ['spell' => $spell, 'via' => 'link'];
        }
        $uuid = $entry['egg_uuid'] ?? null;
        if (is_string($uuid) && $uuid !== '' && ($spell = Spell::getSpellByUuid($uuid))) {
            return ['spell' => $spell, 'via' => 'uuid'];
        }
        $stmt = Database::getPdoConnection()->prepare('SELECT * FROM featherpanel_spells WHERE name = :name AND author <=> :author ORDER BY id ASC LIMIT 1');
        $stmt->execute(['name' => (string) $entry['name'], 'author' => $entry['author'] ?? null]);
        $spell = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $spell ? ['spell' => $spell, 'via' => 'name'] : null;
    }

    /**
     * Remove credentials and credentials embedded in URLs from text.
     *
     * @param list<string> $secrets
     */
    public static function redact(string $text, array $secrets = []): string
    {
        foreach ($secrets as $secret) {
            if ($secret !== '') {
                $text = str_replace($secret, '[redacted]', $text);
                foreach (preg_split('/\R/', $secret) ?: [] as $line) {
                    if (strlen(trim($line)) >= 8) {
                        $text = str_replace(trim($line), '[redacted]', $text);
                    }
                }
            }
        }
        $text = (string) preg_replace('#([a-z][a-z0-9+.-]*://)[^/@\s]+@#i', '$1[redacted]@', $text);
        $text = (string) preg_replace('/-----BEGIN [A-Z ]+-----.*?(-----END [A-Z ]+-----|$)/s', '[redacted]', $text);

        return mb_substr(trim($text), 0, 1000);
    }

    public static function askpassScript(): string
    {
        return <<<'SH'
            #!/bin/sh
            case "$1" in
              *[Uu]sername*) printf '%s\n' "$FP_GIT_ASKPASS_USERNAME" ;;
              *) printf '%s\n' "$FP_GIT_ASKPASS_SECRET" ;;
            esac

            SH;
    }

    /**
     * Run git without a shell.
     *
     * @param list<string> $args
     * @param array<string, string> $env
     *
     * @return array{code: int, stdout: string, stderr: string}
     */
    public static function git(array $args, array $env, ?string $cwd = null, int $timeout = self::GIT_TIMEOUT): array
    {
        $process = @proc_open(array_merge(['git'], $args), [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd, $env);
        if (!is_resource($process)) {
            throw new SpellGitSyncException('Git is not available on this panel.', 'SPELL_GIT_UNAVAILABLE', 500);
        }
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $stdout = '';
        $stderr = '';
        $deadline = microtime(true) + $timeout;
        $timedOut = false;
        while (true) {
            $read = [$pipes[1], $pipes[2]];
            $write = null;
            $except = null;
            if (@stream_select($read, $write, $except, 0, 200000) === false) {
                break;
            }
            foreach ($read as $stream) {
                $chunk = (string) fread($stream, 65536);
                if ($stream === $pipes[1]) {
                    $stdout .= strlen($stdout) < 1048576 ? $chunk : '';
                } else {
                    $stderr .= strlen($stderr) < 65536 ? $chunk : '';
                }
            }
            $status = proc_get_status($process);
            if (!$status['running']) {
                $stdout .= (string) stream_get_contents($pipes[1]);
                $stderr .= (string) stream_get_contents($pipes[2]);
                $code = (int) $status['exitcode'];
                break;
            }
            if (microtime(true) > $deadline) {
                $timedOut = true;
                proc_terminate($process, 9);
                break;
            }
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        $close = proc_close($process);
        if ($timedOut) {
            return ['code' => 124, 'stdout' => $stdout, 'stderr' => 'Timed out after ' . $timeout . ' seconds.'];
        }

        return ['code' => isset($code) && $code !== -1 ? $code : $close, 'stdout' => $stdout, 'stderr' => $stderr];
    }

    public static function baseDir(): string
    {
        $base = (defined('APP_CACHE_DIR') ? rtrim((string) APP_CACHE_DIR, '/') : sys_get_temp_dir()) . '/spell-git';
        if (!is_dir($base)) {
            @mkdir($base, 0700, true);
        }

        return $base;
    }

    /**
     * Delete a directory tree without following symlinks.
     */
    public static function removeTree(string $dir): void
    {
        if (is_link($dir) || is_file($dir)) {
            @unlink($dir);

            return;
        }
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_dir($path) && !is_link($path)) {
                self::removeTree($path);
            } else {
                @chmod($path, 0600);
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    private static function workDir(string $uuid): string
    {
        $dir = self::baseDir() . '/' . preg_replace('/[^a-f0-9-]/', '', $uuid) . '-' . bin2hex(random_bytes(6));
        if (!@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new SpellGitSyncException('Could not create the working directory.', 'SPELL_GIT_STORAGE', 500);
        }

        return $dir;
    }

    private static function lastLines(string $text): string
    {
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/', $text) ?: []), static fn ($l) => $l !== ''));

        return implode(' ', array_slice($lines, -4)) ?: 'unknown error';
    }
}
