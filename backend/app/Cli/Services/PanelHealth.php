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

namespace App\Cli\Services;

use App\App;
use App\Cli\Support\Output;
use App\Controllers\Admin\HealthController;

/**
 * The health checks of the admin area plus the async runner, as short rows.
 */
class PanelHealth
{
    /** Redis channels the async runner listens on. */
    private const RUNNER_CHANNELS = ['featherpanel:mail:pending', 'featherpanel:vm:pending'];

    /** @return list<array{check: string, status: string, message: string}> status is ok, warn or down */
    public static function checks(): array
    {
        $rows = [];
        foreach ((new HealthController())->panelChecks() as $name => $check) {
            $rows[] = [
                'check' => $name,
                'status' => (string) $check['status'],
                'message' => (string) ($check['message'] ?? self::summary($name, $check['details'] ?? [])),
            ];
        }
        $listeners = self::runnerListeners();
        $missing = array_keys(array_filter($listeners ?? [], static fn (int $count): bool => $count === 0));
        $rows[] = [
            'check' => 'runner',
            'status' => $listeners === null || $missing !== [] ? 'down' : 'ok',
            'message' => match (true) {
                $listeners === null => 'Redis is not connected',
                $missing !== [] => 'Not listening for ' . implode(', ', $missing) . ': mail and VDS tasks wait until it runs',
                default => 'Listening for mail and VDS tasks',
            },
        ];

        return $rows;
    }

    /** @return array<string, int>|null channel => listeners, null without Redis */
    public static function runnerListeners(): ?array
    {
        $app = App::getInstance(true);
        if (!$app->isRedisEnabled()) {
            return null;
        }
        $counts = $app->getRedisConnection()->pubsub('numsub', self::RUNNER_CHANNELS);

        return array_map(intval(...), is_array($counts) ? $counts : array_fill_keys(self::RUNNER_CHANNELS, 0));
    }

    /** @param array<string, mixed> $details */
    private static function summary(string $check, array $details): string
    {
        return match ($check) {
            'database' => Output::bytes((int) $details['size_bytes']) . ', ' . $details['connections'] . ' connections',
            'redis' => 'version ' . $details['version'] . ', ' . Output::bytes((int) $details['used_memory']),
            'crons' => $details['last_heartbeat_at'] === null
                ? 'No cron job has run yet'
                : sprintf('%d jobs, %d failed, %d stale, last run %s', $details['total'], $details['failed'], $details['stale'], $details['last_heartbeat_at']),
            'queue' => sprintf('%d mails waiting, %d failed', $details['mail_pending'], $details['mail_failed']),
            'disk' => implode(', ', array_map(
                static fn (array $volume): string => $volume['label'] . ' ' . $volume['used_percent'] . '% used',
                $details['volumes']
            )),
            default => '',
        };
    }
}
