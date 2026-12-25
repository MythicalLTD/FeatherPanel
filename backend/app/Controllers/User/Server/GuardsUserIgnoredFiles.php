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

namespace App\Controllers\User\Server;

use App\Chat\Node;
use App\SubuserPermissions;
use App\Helpers\ApiResponse;
use App\Helpers\UserIgnoredFiles;
use App\Helpers\DaemonFeatureProbe;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Applies the ignored_files patterns of a subuser to file requests: paths that match
 * are refused, listings leave them out, and archive requests carry the patterns to
 * daemons that can apply them.
 */
trait GuardsUserIgnoredFiles
{
    /** Patterns of the requesting user on the server (none for the owner and staff). */
    protected function userIgnoredFiles(Request $request, array $server): UserIgnoredFiles
    {
        $key = '_fp_ignored_files_' . (int) ($server['id'] ?? 0);
        $cached = $request->attributes->get($key);
        if ($cached instanceof UserIgnoredFiles) {
            return $cached;
        }
        $user = $request->attributes->get('user');
        $ignore = new UserIgnoredFiles(UserIgnoredFiles::forUser((int) ($user['id'] ?? 0), (int) ($server['id'] ?? 0)));
        $request->attributes->set($key, $ignore);

        return $ignore;
    }

    /** Raw patterns of the requesting user, for daemon requests and tokens. */
    protected function userIgnoredPatterns(Request $request, array $server): array
    {
        $user = $request->attributes->get('user');
        if ($this->userIgnoredFiles($request, $server)->isEmpty()) {
            return [];
        }

        return UserIgnoredFiles::forUser((int) ($user['id'] ?? 0), (int) ($server['id'] ?? 0));
    }

    /** Whether the server's node applies ignored_files sent with archive requests and tokens. */
    protected function daemonAppliesIgnoredFiles(array $server): bool
    {
        $node = Node::getNodeById((int) ($server['node_id'] ?? 0));

        return $node !== null && DaemonFeatureProbe::has($node, DaemonFeatureProbe::USER_IGNORED_FILES);
    }

    protected function ignoredFilesDenied(): Response
    {
        return ApiResponse::error('This file or directory is not available to you.', 'FILE_NOT_AVAILABLE', 403);
    }

    /**
     * Checks the paths of a file request against the user's patterns.
     *
     * Every path in the request must not match. Deleting, renaming, changing or copying
     * a directory that holds a hidden path is refused too, and archive requests that
     * cannot be filtered by the daemon are refused when hidden paths could be inside.
     */
    protected function guardIgnoredFiles(Request $request, array $server, string $permission): ?Response
    {
        $ignore = $this->userIgnoredFiles($request, $server);
        if ($ignore->isEmpty()) {
            return null;
        }
        $route = strtolower(rawurldecode($request->getPathInfo()));
        if (str_contains($route, '/wipe')) {
            return $this->ignoredFilesDenied();
        }
        [$paths, $items, $roots] = self::ignoredFilesTargets($request);
        foreach (array_merge($paths, $items) as $path) {
            if ($ignore->matches($path)) {
                return $this->ignoredFilesDenied();
            }
        }

        $isCopy = str_contains($route, 'copy');
        if (in_array($permission, [SubuserPermissions::FILE_DELETE, SubuserPermissions::FILE_UPDATE], true) || $isCopy) {
            foreach ($items as $item) {
                if ($ignore->mayContainAnchored($item)) {
                    return $this->ignoredFilesDenied();
                }
            }
        }

        if ($permission === SubuserPermissions::FILE_ARCHIVE && !$this->daemonAppliesIgnoredFiles($server)) {
            foreach (array_merge($items, $roots) as $target) {
                if ($ignore->mayContain($target)) {
                    return $this->ignoredFilesDenied();
                }
            }
        }

        return null;
    }

    /**
     * Leaves out the entries of a listing of $directory that the user may not see.
     *
     * @param array<int, mixed> $entries
     *
     * @return array<int, mixed>
     */
    protected function filterIgnoredEntries(Request $request, array $server, string $directory, array $entries): array
    {
        $ignore = $this->userIgnoredFiles($request, $server);
        if ($ignore->isEmpty()) {
            return $entries;
        }

        return array_values(array_filter($entries, static function ($entry) use ($ignore, $directory): bool {
            if (!is_array($entry)) {
                return true;
            }
            $path = null;
            if (isset($entry['original_root'], $entry['original_name']) && is_string($entry['original_root']) && is_string($entry['original_name'])) {
                $path = UserIgnoredFiles::join($entry['original_root'], $entry['original_name']);
            } elseif (isset($entry['path']) && is_string($entry['path']) && $entry['path'] !== '') {
                $path = $entry['path'];
            } elseif (isset($entry['name']) && is_string($entry['name'])) {
                $path = UserIgnoredFiles::join($directory, $entry['name']);
            } elseif (isset($entry['original_path']) && is_string($entry['original_path'])) {
                $path = $entry['original_path'];
            }
            if ($path !== null && $ignore->matches($path)) {
                return false;
            }
            if (isset($entry['original_path']) && is_string($entry['original_path']) && $ignore->matches($entry['original_path'])) {
                return false;
            }

            return true;
        }));
    }

    /**
     * Paths named by a file request.
     *
     * @return array{0: string[], 1: string[], 2: string[]} [absolute paths, entries relative to a root, roots]
     */
    private static function ignoredFilesTargets(Request $request): array
    {
        $query = array_merge($_GET, $request->query->all());
        $body = json_decode((string) $request->getContent(), true);
        if (!is_array($body)) {
            $body = [];
        }
        $body = array_merge($request->request->all(), $body);

        $paths = [];
        $items = [];
        $roots = [];
        foreach ([$query, $body] as $source) {
            foreach (['path', 'file', 'directory', 'location', 'destination', 'archive', 'from', 'to', 'source'] as $key) {
                if (isset($source[$key]) && is_string($source[$key]) && $source[$key] !== '') {
                    $paths[] = $source[$key];
                }
            }
            $root = isset($source['root']) && is_string($source['root']) ? $source['root'] : null;
            if ($root !== null) {
                $paths[] = $root;
                $roots[] = $root;
            }
            if (isset($source['paths']) && is_array($source['paths'])) {
                foreach ($source['paths'] as $p) {
                    if (is_string($p)) {
                        $paths[] = $p;
                    }
                }
            }
            if (isset($source['files'])) {
                $files = is_array($source['files']) ? $source['files'] : [$source['files']];
                foreach ($files as $f) {
                    $names = is_string($f) ? [$f] : (is_array($f) ? array_filter([$f['from'] ?? null, $f['to'] ?? null, $f['file'] ?? null, $f['name'] ?? null, $f['path'] ?? null], 'is_string') : []);
                    foreach ($names as $name) {
                        $items[] = UserIgnoredFiles::join($root ?? '/', $name);
                    }
                }
            }
            // Pull File names its target with root + fileName.
            foreach (['fileName', 'filename', 'file_name'] as $key) {
                if (isset($source[$key]) && is_string($source[$key]) && $source[$key] !== '') {
                    $paths[] = UserIgnoredFiles::join($root ?? (isset($source['directory']) && is_string($source['directory']) ? $source['directory'] : '/'), $source[$key]);
                }
            }
            if (isset($source['name']) && is_string($source['name']) && $source['name'] !== '') {
                $base = $root ?? (isset($source['path']) && is_string($source['path']) ? $source['path'] : null);
                if ($base !== null) {
                    $paths[] = UserIgnoredFiles::join($base, $source['name']);
                }
            }
            if (isset($source['entries']) && is_array($source['entries'])) {
                $base = isset($source['destination']) && is_string($source['destination']) ? $source['destination'] : ($root ?? '/');
                foreach ($source['entries'] as $entry) {
                    $name = is_string($entry) ? $entry : (is_array($entry) && isset($entry['path']) && is_string($entry['path']) ? $entry['path'] : null);
                    if ($name !== null) {
                        $paths[] = UserIgnoredFiles::join($base, $name);
                    }
                }
            }
        }
        foreach (['destination', 'location'] as $key) {
            if (isset($body[$key]) && is_string($body[$key])) {
                $roots[] = $body[$key];
            }
        }

        return [array_values(array_unique($paths)), array_values(array_unique($items)), array_values(array_unique($roots))];
    }
}
