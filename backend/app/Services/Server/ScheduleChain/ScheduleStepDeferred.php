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

namespace App\Services\Server\ScheduleChain;

/**
 * Thrown by a step that is not done yet (a wait step whose condition is not met
 * within this tick's time slice). The runner does not count the step, keeps it
 * as the next one and continues the chain at {@see $retryAt}.
 */
final class ScheduleStepDeferred extends \RuntimeException
{
    public function __construct(public readonly int $retryAt, string $message = 'Step continues on a later tick')
    {
        parent::__construct($message);
    }
}
