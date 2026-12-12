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
use App\Config\ConfigInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Admin-toggleable feature flags for viewer and inspection tools.
 *
 * Every flag is on by default; an admin can switch each one off under Admin -> Settings -> Servers.
 * A disabled feature keeps its data, and its endpoints answer 403 FEATURE_DISABLED.
 */
class FeatureFlags
{
    public const NODE_VIEWER = ConfigInterface::NODE_VIEWER_ENABLED;
    public const NODE_DAEMON_HEALTH = ConfigInterface::NODE_DAEMON_HEALTH_ENABLED;
    public const NODE_DIAGNOSTICS = ConfigInterface::NODE_DIAGNOSTICS_ENABLED;
    public const NODE_SYSTEM_LOGS = ConfigInterface::NODE_SYSTEM_LOGS_ENABLED;
    public const DATABASE_BROWSER = ConfigInterface::SERVER_DATABASE_BROWSER_ENABLED;
    public const FILE_HISTORY = ConfigInterface::SERVER_FILE_HISTORY_ENABLED;
    public const FILE_COLLABORATION = ConfigInterface::SERVER_FILE_COLLABORATION_ENABLED;
    public const USER_NODE_VIEWER = ConfigInterface::USER_NODE_VIEWER_ENABLED;
    public const COMMAND_SNIPPETS = ConfigInterface::SERVER_COMMAND_SNIPPETS_ENABLED;
    public const CRASH_HISTORY = ConfigInterface::SERVER_CRASH_HISTORY_ENABLED;
    public const TEAMS = ConfigInterface::TEAMS_ENABLED;
    public const SERVER_GROUPS = ConfigInterface::SERVER_GROUPS_ENABLED;

    /**
     * Every flag with its default value, in the order shown to admins.
     *
     * @return array<string, string>
     */
    public static function defaults(): array
    {
        return [
            self::NODE_VIEWER => 'true',
            self::NODE_DAEMON_HEALTH => 'true',
            self::NODE_DIAGNOSTICS => 'true',
            self::NODE_SYSTEM_LOGS => 'true',
            self::DATABASE_BROWSER => 'true',
            self::FILE_HISTORY => 'true',
            self::FILE_COLLABORATION => 'true',
            self::USER_NODE_VIEWER => 'true',
            self::COMMAND_SNIPPETS => 'true',
            self::CRASH_HISTORY => 'true',
            self::TEAMS => 'true',
            self::SERVER_GROUPS => 'true',
        ];
    }

    public static function isEnabled(string $flag): bool
    {
        $default = self::defaults()[$flag] ?? 'true';

        return App::getInstance(true)->getConfig()->getSetting($flag, $default) === 'true';
    }

    /**
     * Returns the 403 FEATURE_DISABLED response when the flag is off, or null when the request may proceed.
     */
    public static function check(string $flag): ?Response
    {
        if (self::isEnabled($flag)) {
            return null;
        }

        return ApiResponse::error('This feature is currently disabled.', 'FEATURE_DISABLED', 403);
    }
}
