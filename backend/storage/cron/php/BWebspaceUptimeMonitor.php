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

namespace App\Cron;

use App\App;
use App\Cli\Utils\MinecraftColorCodeSupport;
use App\Services\NodeAlerts\WebspaceUptimeService;

/**
 * BWebspaceUptimeMonitor - reads the website checks of every FeatherQuilld node once a minute,
 * keeps state and uptime, and raises or resolves the "website down" and "web node down" alerts.
 */
class BWebspaceUptimeMonitor implements TimeTask
{
    public function run()
    {
        $cron = new Cron('webspace-uptime-monitor', '1M');
        $force = getenv('FP_CRON_FORCE') === '1';
        try {
            $cron->runIfDue(function () {
                $stats = (new WebspaceUptimeService())->evaluate();
                MinecraftColorCodeSupport::sendOutputWithNewLine('&aWebspaceUptimeMonitor: ' . $stats['nodes'] . ' node(s), ' . $stats['checked'] . ' site(s), raised ' . $stats['raised'] . ', resolved ' . $stats['resolved']);
            }, $force);
        } catch (\Throwable $e) {
            App::getInstance(false, true)->getLogger()->error('Failed to process WebspaceUptimeMonitor: ' . $e->getMessage());
        }
    }
}
