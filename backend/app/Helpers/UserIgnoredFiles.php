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

use App\Chat\Subuser;

/**
 * ignored_files patterns of a subuser: matching files and directories are hidden
 * from that subuser and every operation on them is refused. Same syntax and
 * matching as FeatherWings:
 *
 *  - "*" matches any characters except "/", "?" one character except "/",
 *    "**" any characters including "/", and [abc] a character set.
 *  - A pattern without a "/" (such as "*.env") matches a name at any depth.
 *  - A pattern with a "/" (such as "secrets/*" or "/plugins/Private/**") is
 *    matched from the server root; a leading "/" is optional.
 *  - A trailing "/" or "/**" also matches the directory itself, and a matching
 *    directory hides everything inside it.
 *  - Empty lines, lines starting with "#" and negations ("!") are ignored.
 */
final class UserIgnoredFiles
{
    public const MAX_PATTERNS = 200;

    public const MAX_PATTERN_LENGTH = 512;

    /** @var array<int, array{anchored: bool, literal: string, re: string}> */
    private array $patterns = [];

    /** @param string[] $patterns */
    public function __construct(array $patterns)
    {
        foreach (self::normalize($patterns) as $pattern) {
            $compiled = self::compile($pattern);
            if ($compiled !== null) {
                $this->patterns[] = $compiled;
            }
        }
    }

    /**
     * Trims the patterns and removes empty lines, comments, negations, duplicates,
     * parent references and patterns that are too long; at most MAX_PATTERNS are kept.
     *
     * @param array<mixed> $patterns
     *
     * @return string[]
     */
    public static function normalize(array $patterns): array
    {
        $out = [];
        foreach ($patterns as $raw) {
            if (!is_string($raw)) {
                continue;
            }
            $p = trim(str_replace('\\', '/', $raw));
            if ($p === '' || $p[0] === '#' || $p[0] === '!' || strlen($p) > self::MAX_PATTERN_LENGTH || str_contains($p, "\0")) {
                continue;
            }
            if (self::compile($p) === null || in_array($p, $out, true)) {
                continue;
            }
            $out[] = $p;
            if (count($out) >= self::MAX_PATTERNS) {
                break;
            }
        }

        return $out;
    }

    /**
     * Patterns from a stored ignored_files value (JSON array or one pattern per line).
     *
     * @return string[]
     */
    public static function decode(mixed $stored): array
    {
        if (is_array($stored)) {
            return self::normalize($stored);
        }
        if (!is_string($stored) || trim($stored) === '') {
            return [];
        }
        $decoded = json_decode($stored, true);
        if (is_array($decoded)) {
            return self::normalize($decoded);
        }

        return self::normalize(preg_split('/\r?\n/', $stored) ?: []);
    }

    /** Stored form of patterns, or null when there are none. */
    public static function encode(array $patterns): ?string
    {
        $patterns = self::normalize($patterns);

        return $patterns === [] ? null : json_encode($patterns, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Patterns that apply to a user on a server: none for the owner and for staff with
     * server access, the subuser's patterns otherwise.
     *
     * @return string[]
     */
    public static function forUser(int $userId, int $serverId): array
    {
        if ($userId <= 0 || $serverId <= 0 || SubuserPermissionChecker::hasFullAccess($userId, $serverId)) {
            return [];
        }
        $subuser = Subuser::getSubuserByUserAndServer($userId, $serverId);
        if (!$subuser) {
            return [];
        }

        return self::decode($subuser['ignored_files'] ?? null);
    }

    public function isEmpty(): bool
    {
        return $this->patterns === [];
    }

    /** Whether $path, or a directory containing it, matches a pattern. */
    public function matches(string $path): bool
    {
        if ($this->patterns === []) {
            return false;
        }
        $rel = self::cleanPath($path);
        if ($rel === '') {
            return false;
        }
        $segments = explode('/', $rel);
        foreach ($this->patterns as $pattern) {
            if ($pattern['anchored']) {
                for ($i = 1, $n = count($segments); $i <= $n; ++$i) {
                    if (preg_match($pattern['re'], implode('/', array_slice($segments, 0, $i))) === 1) {
                        return true;
                    }
                }
                continue;
            }
            foreach ($segments as $segment) {
                if (preg_match($pattern['re'], $segment) === 1) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether something inside directory $dir could match. Patterns without a "/"
     * can match at any depth, so they make every directory a possible match.
     */
    public function mayContain(string $dir): bool
    {
        return $this->mayContainImpl($dir, false);
    }

    /**
     * mayContain for patterns with a "/" only: moving or changing a directory keeps
     * the names inside it, so only patterns matched from the root are affected.
     */
    public function mayContainAnchored(string $dir): bool
    {
        return $this->mayContainImpl($dir, true);
    }

    /** Joins a directory and a name the way the file manager does. */
    public static function join(string $dir, string $name): string
    {
        return rtrim(str_replace('\\', '/', $dir), '/') . '/' . ltrim(str_replace('\\', '/', $name), '/');
    }

    /** Path relative to the server root without leading or trailing slashes; ".." cannot leave the root. */
    public static function cleanPath(string $path): string
    {
        $out = [];
        foreach (explode('/', str_replace('\\', '/', $path)) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                array_pop($out);
                continue;
            }
            $out[] = $segment;
        }

        return implode('/', $out);
    }

    private function mayContainImpl(string $dir, bool $anchoredOnly): bool
    {
        if ($this->patterns === []) {
            return false;
        }
        if ($this->matches($dir)) {
            return true;
        }
        $rel = self::cleanPath($dir);
        foreach ($this->patterns as $pattern) {
            if (!$pattern['anchored']) {
                if ($anchoredOnly) {
                    continue;
                }

                return true;
            }
            $literal = $pattern['literal'];
            if ($rel === '' || $literal === '' || $literal === $rel || str_starts_with($literal, $rel . '/')) {
                return true;
            }
        }

        return false;
    }

    /** @return array{anchored: bool, literal: string, re: string}|null */
    private static function compile(string $p): ?array
    {
        $anchored = str_starts_with($p, '/');
        $p = ltrim($p, '/');
        if (str_ends_with($p, '/**')) {
            $p = substr($p, 0, -3);
        } elseif (str_ends_with($p, '/')) {
            $p = rtrim($p, '/');
        }
        if ($p === '' || $p === '**') {
            $p = '**';
            $anchored = true;
        }
        $clean = [];
        foreach (explode('/', $p) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                return null;
            }
            $clean[] = $segment;
        }
        if ($clean === []) {
            return null;
        }
        $p = implode('/', $clean);
        if (str_contains($p, '/')) {
            $anchored = true;
        }
        $re = '#^' . self::globToRegex($p) . '$#u';
        if (@preg_match($re, '') === false) {
            return null;
        }
        $literal = '';
        if ($anchored) {
            $wild = strcspn($p, '*?[');
            if ($wild < strlen($p)) {
                $prefix = substr($p, 0, $wild);
                $slash = strrpos($prefix, '/');
                $literal = $slash === false ? '' : substr($prefix, 0, $slash);
            } else {
                $literal = $p;
            }
        }

        return ['anchored' => $anchored, 'literal' => $literal, 're' => $re];
    }

    private static function globToRegex(string $p): string
    {
        $out = '';
        $len = strlen($p);
        for ($i = 0; $i < $len; ++$i) {
            $c = $p[$i];
            if ($c === '*') {
                if ($i + 1 < $len && $p[$i + 1] === '*') {
                    ++$i;
                    if ($i + 1 < $len && $p[$i + 1] === '/') {
                        ++$i;
                        $out .= '(?:.*/)?';
                    } else {
                        $out .= '.*';
                    }
                } else {
                    $out .= '[^/]*';
                }
            } elseif ($c === '?') {
                $out .= '[^/]';
            } elseif ($c === '[') {
                $end = strpos($p, ']', $i + 1);
                if ($end === false) {
                    $out .= preg_quote('[', '#');
                    continue;
                }
                $class = substr($p, $i + 1, $end - $i - 1);
                $i = $end;
                $neg = false;
                if ($class !== '' && ($class[0] === '!' || $class[0] === '^')) {
                    $neg = true;
                    $class = substr($class, 1);
                }
                $body = '';
                foreach (mb_str_split($class) as $ch) {
                    if ($ch === '/') {
                        continue;
                    }
                    $body .= $ch === '-' ? '-' : preg_quote($ch, '#');
                }
                if ($body === '') {
                    $out .= preg_quote('[' . $class . ']', '#');
                    continue;
                }
                $out .= $neg ? '[^/' . $body . ']' : '[' . $body . ']';
            } else {
                $out .= preg_quote($c, '#');
            }
        }

        return $out;
    }
}
