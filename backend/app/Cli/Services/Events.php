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

/**
 * Emits plugin events after a change made from the command line. A failing
 * listener is logged: the change itself is already saved.
 */
class Events
{
    /** @param array<string, mixed> $payload */
    public static function emit(string $event, array $payload): void
    {
        global $eventManager;
        if (!isset($eventManager)) {
            return;
        }
        try {
            $eventManager->emit($event, $payload);
        } catch (\Throwable $e) {
            App::getInstance(true)->getLogger()->error('CLI: event listener failed: ' . $e->getMessage());
        }
    }
}
