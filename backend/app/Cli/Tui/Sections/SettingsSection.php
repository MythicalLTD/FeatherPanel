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

use App\Cli\Tui\Tui;
use App\Cli\Tui\Section;
use App\Cli\Tui\Modals\Field;
use App\Cli\Support\CliException;
use App\Cli\Tui\Modals\FormModal;
use App\Cli\Services\SettingManager;

class SettingsSection extends Section
{
    public function id(): string
    {
        return 'settings';
    }

    public function title(): string
    {
        return 'Settings';
    }

    public function columns(): array
    {
        return ['Setting' => 40, 'Value' => 0, 'Category' => 12];
    }

    public function load(int $page, int $limit, string $search): array
    {
        $rows = SettingManager::all($search);

        return ['rows' => array_slice($rows, ($page - 1) * $limit, $limit), 'total' => count($rows)];
    }

    public function cells(array $row): array
    {
        return [$row['key'], $row['value'], [$row['category'], 'muted']];
    }

    public function open(Tui $tui, array $row): void
    {
        $key = (string) $row['key'];
        $value = (string) $row['value'];
        if (str_contains($value, "\n")) {
            throw new CliException("$key has several lines. Change it with: settings set $key --file=path");
        }

        $field = match (true) {
            $row['sensitive'] => Field::password('value', 'New value'),
            $row['options'] !== [] => Field::choice('value', 'Value', array_combine($row['options'], $row['options']), $value),
            default => Field::text('value', 'Value', $value),
        };
        $tui->open(new FormModal($key, [$field], static function (array $values) use ($key, $row): string {
            if ($row['sensitive'] && $values['value'] === '') {
                throw new CliException('Enter a new value, or press esc to keep the current one');
            }
            SettingManager::set($key, $values['value']);

            return "Saved $key";
        }, (string) $row['description']));
    }
}
