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

namespace App\Helpers;

use App\App;
use App\Cache\Cache;

/**
 * Which commit this panel was built from, and how it compares with the latest nightly.
 *
 * The commit comes from, in order: the FEATHERPANEL_COMMIT environment variable (baked into dev
 * Docker images by CI), a .build-commit file next to the backend (written into the nightly zip),
 * or the .git checkout the panel runs from.
 */
class BuildInfo
{
    public const REPOSITORY = 'MythicalLTD/FeatherPanel';
    /** Tag the nightly workflow moves to every develop commit it publishes. */
    public const NIGHTLY_REF = 'featherpanel-nightly';

    private static bool $commitResolved = false;
    private static ?string $commit = null;
    /** @var 'image'|'archive'|'git'|null */
    private static ?string $source = null;

    /** Full commit hash, or null when the build does not say. */
    public static function commit(): ?string
    {
        if (self::$commitResolved) {
            return self::$commit;
        }
        self::$commitResolved = true;

        foreach (['FEATHERPANEL_COMMIT', 'GIT_COMMIT', 'SOURCE_COMMIT'] as $name) {
            $value = self::normalize(getenv($name) ?: ($_ENV[$name] ?? $_SERVER[$name] ?? null));
            if ($value !== null) {
                self::$source = $name === 'FEATHERPANEL_COMMIT' ? 'image' : 'git';

                return self::$commit = $value;
            }
        }

        $backendDir = dirname(__DIR__, 2);
        $file = $backendDir . '/.build-commit';
        if (is_readable($file)) {
            $value = self::normalize((string) @file_get_contents($file));
            if ($value !== null) {
                self::$source = 'archive';

                return self::$commit = $value;
            }
        }

        foreach ([dirname($backendDir) . '/.git', $backendDir . '/.git'] as $gitDir) {
            $value = self::readGitHead($gitDir);
            if ($value !== null) {
                self::$source = 'git';

                return self::$commit = $value;
            }
        }

        return null;
    }

    /**
     * Where the commit came from: "image" (a Docker image built by CI), "archive" (the nightly zip)
     * or "git" (a checkout, or a commit a hosting platform provides). Null when there is no commit.
     */
    public static function commitSource(): ?string
    {
        self::commit();

        return self::$source;
    }

    /** "development" for dev images, nightly zips and git checkouts; otherwise the release upstream. */
    public static function channel(): string
    {
        $env = strtolower(trim((string) getenv('FEATHERPANEL_VERSION_CHANNEL')));
        if (in_array($env, ['development', 'dev', 'nightly'], true)) {
            return 'development';
        }
        $upstream = defined('APP_UPSTREAM') ? strtolower((string) APP_UPSTREAM) : 'stable';
        if ($upstream !== '' && $upstream !== 'stable') {
            return $upstream;
        }
        // Only development images get FEATHERPANEL_COMMIT (docker-dev.yml); GIT_COMMIT and
        // SOURCE_COMMIT can come from a hosting platform, so they do not decide the channel.
        if (self::normalize(getenv('FEATHERPANEL_COMMIT') ?: null) !== null) {
            return 'development';
        }
        $backendDir = dirname(__DIR__, 2);
        if (is_file($backendDir . '/.build-commit') || is_dir(dirname($backendDir) . '/.git')) {
            return 'development';
        }

        return 'stable';
    }

    public static function isDevelopment(): bool
    {
        return self::channel() === 'development';
    }

    /**
     * Where this build stands against the latest nightly, from the GitHub compare API.
     * Cached for 10 minutes (2 after a failure) so the admin dashboard stays within GitHub's
     * unauthenticated rate limit.
     *
     * Null when there is no commit to compare.
     *
     * @return array{status: string, commit: string, nightly_commit: ?string, behind_by: int, ahead_by: int, compare_url: ?string, checked_at: string}|null
     */
    public static function nightlyStatus(): ?array
    {
        $commit = self::commit();
        if ($commit === null) {
            return null;
        }

        $cacheKey = 'build_nightly_status_v1_' . $commit;
        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        $result = [
            'status' => 'unknown',
            'commit' => $commit,
            'nightly_commit' => null,
            'behind_by' => 0,
            'ahead_by' => 0,
            'compare_url' => null,
            'checked_at' => date('c'),
        ];

        $url = 'https://api.github.com/repos/' . self::REPOSITORY . '/compare/' . $commit . '...' . self::NIGHTLY_REF;
        $context = stream_context_create([
            'http' => [
                'timeout' => 8,
                'user_agent' => 'FeatherPanel/' . (defined('APP_VERSION') ? APP_VERSION : 'unknown'),
                'header' => "Accept: application/vnd.github+json\r\n",
                'ignore_errors' => true,
            ],
        ]);
        $body = @file_get_contents($url, false, $context);
        $data = is_string($body) ? json_decode($body, true) : null;

        if (is_array($data) && isset($data['status'])) {
            // GitHub's "ahead" means the nightly has commits this build lacks, so this build is behind it.
            $status = match ((string) $data['status']) {
                'identical' => 'latest',
                'ahead' => 'behind',
                'behind' => 'ahead',
                'diverged' => 'diverged',
                default => 'unknown',
            };
            $commits = is_array($data['commits'] ?? null) ? $data['commits'] : [];
            $last = $commits !== [] ? end($commits) : null;
            $nightly = match ($status) {
                'latest' => $commit,
                'ahead' => $data['merge_base_commit']['sha'] ?? null,
                default => is_array($last) ? ($last['sha'] ?? null) : null,
            };

            $result['status'] = $status;
            $result['nightly_commit'] = is_string($nightly) ? $nightly : null;
            $result['behind_by'] = (int) ($data['ahead_by'] ?? 0);
            $result['ahead_by'] = (int) ($data['behind_by'] ?? 0);
            $result['compare_url'] = 'https://github.com/' . self::REPOSITORY . '/compare/' . substr($commit, 0, 12) . '...' . self::NIGHTLY_REF;
            Cache::put($cacheKey, $result, 10);
        } else {
            // 404 when the commit is not on GitHub (local or forked work), or a rate limit / network error.
            App::getInstance(true)->getLogger()->debug('Nightly comparison unavailable for commit ' . $commit);
            Cache::put($cacheKey, $result, 2);
        }

        return $result;
    }

    private static function normalize(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $value = strtolower(trim($value));

        return preg_match('/^[0-9a-f]{7,40}$/', $value) === 1 ? $value : null;
    }

    private static function readGitHead(string $gitDir): ?string
    {
        $headFile = $gitDir . '/HEAD';
        if (!is_readable($headFile)) {
            return null;
        }
        $head = trim((string) @file_get_contents($headFile));
        if (!str_starts_with($head, 'ref: ')) {
            return self::normalize($head);
        }
        $ref = substr($head, 5);
        $refFile = $gitDir . '/' . $ref;
        if (is_readable($refFile)) {
            return self::normalize((string) @file_get_contents($refFile));
        }
        // After `git gc` the branch tip lives only in packed-refs.
        $packed = $gitDir . '/packed-refs';
        if (is_readable($packed)) {
            foreach (file($packed, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
                if (str_ends_with($line, ' ' . $ref)) {
                    return self::normalize(strtok($line, ' ') ?: '');
                }
            }
        }

        return null;
    }
}
