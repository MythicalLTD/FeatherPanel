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

use App\Cli\Services\WebspaceManager;

class WebspacesSection extends WorkloadSection
{
    public function id(): string
    {
        return 'webspaces';
    }

    public function title(): string
    {
        return 'Web';
    }

    public function load(int $page, int $limit, string $search): array
    {
        return WebspaceManager::search($page, $limit, $search);
    }

    protected function powerActions(): array
    {
        return ['s' => 'start', 'x' => 'stop', 't' => 'restart', 'K' => 'kill'];
    }

    protected function power(array $row, string $action): void
    {
        WebspaceManager::power(WebspaceManager::find((string) $row['uuid']), $action);
    }

    protected function suspend(array $row, string $reason): void
    {
        WebspaceManager::suspend(WebspaceManager::find((string) $row['uuid']));
    }

    protected function unsuspend(array $row): void
    {
        WebspaceManager::unsuspend(WebspaceManager::find((string) $row['uuid']));
    }

    protected function logs(array $row): array
    {
        return WebspaceManager::logs(WebspaceManager::find((string) $row['uuid']), 200, false);
    }

    protected function isSuspended(array $row): bool
    {
        return $row['status'] === 'suspended';
    }

    protected function asksReason(): bool
    {
        return false;
    }
}
