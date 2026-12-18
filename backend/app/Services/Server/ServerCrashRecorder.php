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

namespace App\Services\Server;

use App\App;
use App\Chat\Server;
use App\Services\Wings\Wings;
use App\Chat\ServerCrashHistory;

/**
 * Keeps the console lines from just before a crash, so the server page can show why
 * it went down even after Wings restarted it (or when auto restart is turned off).
 */
class ServerCrashRecorder
{
    public const LOG_LINES = 50;

    /** Power states the panel must have stored for a drop to offline to count as a crash. */
    public const ACTIVE_STATES = ['running', 'starting'];

    private const WINGS_TIMEOUT = 4;

    /**
     * Wings never sends "crashed": a crash is running/starting straight to offline, since
     * intentional stops and kills always pass through "stopping" first. A report only counts
     * when the panel itself still had the server as running/starting, so a server the panel
     * already knows is offline, stopped, stopping or reset cannot raise a new crash from a
     * duplicate or late report.
     *
     * @param string $oldState status stored in the panel before this report
     * @param string $state state in this report
     * @param string $previousState previous_state sent by Wings (may be empty)
     */
    public static function isCrash(string $oldState, string $state, string $previousState): bool
    {
        if (!in_array($oldState, self::ACTIVE_STATES, true)) {
            return false;
        }

        return $state === 'crashed'
            || ($state === 'offline' && in_array($previousState, self::ACTIVE_STATES, true));
    }

    /**
     * Stores the console lines from before the crash on the server and adds a row to
     * its crash history.
     *
     * @param int|null $exitCode exit code of the process, when Wings reports it
     * @param bool|null $oomKilled whether the process was stopped for running out of memory
     */
    public static function record(array $server, array $node, ?int $exitCode = null, ?bool $oomKilled = null, string $previousState = ''): void
    {
        $lines = [];
        try {
            $response = Wings::fromNode($node, self::WINGS_TIMEOUT)->getServer()->getServerLogs((string) $server['uuid'], self::LOG_LINES);
            if ($response->isSuccessful()) {
                $data = $response->getData();
                $raw = is_array($data) ? ($data['data'] ?? $data) : $data;
                $lines = self::normalize($raw);
            }
        } catch (\Throwable $e) {
            App::getInstance(true)->getLogger()->warning('Could not read crash logs for server ' . ($server['uuid'] ?? '?') . ': ' . $e->getMessage());
        }

        $now = date('Y-m-d H:i:s');
        $log = json_encode(array_slice($lines, -self::LOG_LINES), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        Server::updateServerById((int) $server['id'], [
            'last_crash_at' => $now,
            'last_crash_log' => $log,
        ]);

        $signal = ServerCrashHistory::signalFromExitCode($exitCode);
        ServerCrashHistory::record((int) $server['id'], [
            'crashed_at' => $now,
            'exit_code' => $exitCode,
            'oom_killed' => $oomKilled === true,
            'signal' => $signal,
            'log_tail' => $log === false ? null : $log,
            'reason' => self::reason($exitCode, $oomKilled, $signal),
            'metadata' => array_filter(['previous_state' => $previousState !== '' ? $previousState : null], static fn ($v) => $v !== null) ?: null,
        ]);
    }

    /** Short reason key for a crash: out_of_memory, signal, exit_code or unexpected_stop. */
    public static function reason(?int $exitCode, ?bool $oomKilled, ?string $signal): string
    {
        if ($oomKilled === true) {
            return 'out_of_memory';
        }
        if ($signal !== null) {
            return 'signal';
        }

        return $exitCode !== null ? 'exit_code' : 'unexpected_stop';
    }

    /** @return string[] */
    public static function decode(?string $stored): array
    {
        $lines = json_decode((string) $stored, true);

        return is_array($lines) ? array_values(array_filter($lines, 'is_string')) : [];
    }

    /** @return string[] */
    private static function normalize(mixed $raw): array
    {
        if (is_string($raw)) {
            $raw = preg_split('/\r?\n/', $raw) ?: [];
        }
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $line) {
            if (!is_string($line)) {
                continue;
            }
            // Strip ANSI colour codes and cap very long lines.
            $line = (string) preg_replace('/\x1b\[[0-9;?]*[ -\/]*[@-~]/', '', $line);
            $out[] = mb_substr(rtrim($line), 0, 1000);
        }

        return $out;
    }
}
