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
use App\Chat\SpellGitRepository;
use App\Services\Spells\SpellGitSync;
use App\Cli\Utils\MinecraftColorCodeSupport;

/**
 * BSpellGitRepositorySync - every minute, syncs custom spell Git repositories that have auto
 * sync on and whose own interval (sync_interval_minutes) has passed since their last sync.
 */
class BSpellGitRepositorySync implements TimeTask
{
    /** At most this many repositories are synced in one run; the rest follow next minute. */
    private const MAX_PER_RUN = 5;

    public function run()
    {
        $cron = new Cron('spell-git-repository-sync', '1M');
        $force = getenv('FP_CRON_FORCE') === '1';
        try {
            $cron->runIfDue(function () {
                $this->processTask();
            }, $force);
        } catch (\Exception $e) {
            App::getInstance(false, true)->getLogger()->error('Failed to process SpellGitRepositorySync: ' . $e->getMessage());
        }
    }

    private function processTask(): void
    {
        $due = array_slice(SpellGitRepository::dueForAutoSync(), 0, self::MAX_PER_RUN);
        if ($due === []) {
            return;
        }
        foreach ($due as $repo) {
            $result = SpellGitSync::syncRepository($repo);
            MinecraftColorCodeSupport::sendOutputWithNewLine(
                '&7Spell Git repository &d' . $repo['name'] . '&7: ' . ($result['status'] === SpellGitRepository::STATUS_OK ? '&a' . $result['entries'] . ' eggs' : '&c' . $result['error'])
            );
        }
    }
}
