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
use App\Chat\TimedTask;
use App\Cli\Utils\MinecraftColorCodeSupport;
use App\Services\Moderation\ExpiredModerationService;

/**
 * Lifts temporary bans and suspensions once their end date has passed.
 */
class AExpiredModerationProcessor implements TimeTask
{
    public function run()
    {
        $cron = new Cron('expired-moderation', '1M');
        $force = getenv('FP_CRON_FORCE') === '1';
        try {
            $cron->runIfDue(function () {
                $lifted = ExpiredModerationService::run();
                $summary = sprintf('users=%d servers=%d vds=%d', $lifted['users'], $lifted['servers'], $lifted['vds']);
                TimedTask::markRun('expired-moderation', true, $summary);
                if (array_sum($lifted) > 0) {
                    App::getInstance(false, true)->getLogger()->info('Lifted expired bans and suspensions: ' . $summary);
                    MinecraftColorCodeSupport::sendOutputWithNewLine('&aLifted expired bans and suspensions: ' . $summary);
                }
            }, $force);
        } catch (\Exception $e) {
            App::getInstance(false, true)->getLogger()->error('Failed to lift expired bans and suspensions: ' . $e->getMessage());
            TimedTask::markRun('expired-moderation', false, $e->getMessage());
        }
    }
}
