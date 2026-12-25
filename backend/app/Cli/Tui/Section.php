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

namespace App\Cli\Tui;

/**
 * One tab of the TUI: a paged, searchable list with actions on the selected row.
 */
abstract class Section
{
    abstract public function id(): string;

    abstract public function title(): string;

    /**
     * Column label => fixed width, or 0 for the column that takes the remaining space.
     *
     * @return array<string, int>
     */
    abstract public function columns(): array;

    /**
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    abstract public function load(int $page, int $limit, string $search): array;

    /**
     * @param array<string, mixed> $row
     *
     * @return list<string|array{string, string}> cell text, or [text, Theme method]
     */
    abstract public function cells(array $row): array;

    /**
     * Actions for the selected row (or null when the list is empty).
     *
     * @param array<string, mixed>|null $row
     *
     * @return list<Action>
     */
    public function actions(?array $row): array
    {
        return [];
    }

    /**
     * What Enter does.
     *
     * @param array<string, mixed> $row
     */
    abstract public function open(Tui $tui, array $row): void;

    public function isSearchable(): bool
    {
        return true;
    }
}
