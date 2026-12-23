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

namespace App\Cli\Tui\Sections;

use App\Cli\Services\VdsManager;

class VdsSection extends WorkloadSection
{
    public function id(): string
    {
        return 'vds';
    }

    public function title(): string
    {
        return 'VDS';
    }

    public function load(int $page, int $limit, string $search): array
    {
        return VdsManager::search($page, $limit, $search);
    }

    protected function powerActions(): array
    {
        return ['s' => 'start', 'x' => 'stop', 't' => 'reboot'];
    }

    protected function power(array $row, string $action): void
    {
        VdsManager::power(VdsManager::find((string) $row['id']), $action);
    }

    protected function suspend(array $row, string $reason): void
    {
        VdsManager::suspend(VdsManager::find((string) $row['id']), $reason);
    }

    protected function unsuspend(array $row): void
    {
        VdsManager::unsuspend(VdsManager::find((string) $row['id']));
    }

    protected function hasLogs(): bool
    {
        return false;
    }

    protected function name(array $row): string
    {
        return (string) ($row['hostname'] ?? 'VDS ' . $row['id']);
    }
}
