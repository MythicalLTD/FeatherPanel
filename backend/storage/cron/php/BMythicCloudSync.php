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
use App\Helpers\DemoCloudHelper;
use App\Controllers\System\CloudV1Controller;
use App\Services\FeatherCloud\FeatherCloudClient;

class BMythicCloudSync implements TimeTask
{
    public function run(): void
    {
        $cron = new Cron('mythic-cloud-sync', '5M');
        $cron->runIfDue(static function (): void {
            try {
                if (DemoCloudHelper::isBlocked() || !(new FeatherCloudClient())->isConfigured()) {
                    return;
                }

                CloudV1Controller::runSync();
            } catch (\Throwable $e) {
                App::getInstance(false, true)->getLogger()->error('Scheduled Mythic Cloud sync failed: ' . $e->getMessage());
            }
        }, getenv('FP_CRON_FORCE') === '1');
    }
}
