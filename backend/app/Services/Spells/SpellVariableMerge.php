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

namespace App\Services\Spells;

/**
 * Works out what happens to every server's variable values when a spell moves to a new version.
 *
 * - variables that still exist keep each server's value,
 * - new variables are added with their default value,
 * - variables the new version drops are reported with the values servers had, never dropped silently,
 * - kept values that no longer pass the new rules are reported so the admin can fix them first.
 */
class SpellVariableMerge
{
    /**
     * @param list<array<string, mixed>> $current Current spell variables (need `id` and `env_variable`)
     * @param list<array<string, mixed>> $target Variables of the version being applied (snapshot shape)
     * @param array<int, array<int, string>> $serverValues server id => [spell variable id => stored value]
     * @param array<int, string> $serverNames server id => display name
     *
     * @return array{
     *     added: list<string>,
     *     removed: list<string>,
     *     changed: list<string>,
     *     unchanged: list<string>,
     *     rules_changed: list<string>,
     *     servers: list<array{server_id: int, name: string, keep: array<string, string>, add: array<string, string>, removed: array<string, string>, invalid: list<array{env_variable: string, value: string, rules: string, error: string}>}>,
     *     invalid_count: int
     * }
     */
    public static function plan(array $current, array $target, array $serverValues, array $serverNames = []): array
    {
        $old = [];
        foreach ($current as $variable) {
            $env = trim((string) ($variable['env_variable'] ?? ''));
            if ($env !== '' && !isset($old[$env])) {
                $old[$env] = $variable;
            }
        }
        $new = SpellSnapshot::indexVariables(SpellSnapshot::normalizeVariables($target));
        $oldNormalized = SpellSnapshot::indexVariables(SpellSnapshot::normalizeVariables(array_values($old)));

        $added = [];
        $changed = [];
        $unchanged = [];
        $rulesChanged = [];
        foreach ($new as $env => $variable) {
            if (!isset($old[$env])) {
                $added[] = $env;
                continue;
            }
            $before = $oldNormalized[$env];
            $differs = false;
            foreach (SpellSnapshot::VARIABLE_FIELDS as $field) {
                if (($before[$field] ?? null) !== ($variable[$field] ?? null)) {
                    $differs = true;
                }
            }
            if (trim((string) $before['rules']) !== trim((string) $variable['rules'])) {
                $rulesChanged[] = $env;
            }
            if ($differs) {
                $changed[] = $env;
            } else {
                $unchanged[] = $env;
            }
        }
        $removed = array_values(array_diff(array_keys($old), array_keys($new)));

        $servers = [];
        $invalidCount = 0;
        foreach ($serverValues as $serverId => $values) {
            $entry = [
                'server_id' => (int) $serverId,
                'name' => (string) ($serverNames[$serverId] ?? ('#' . $serverId)),
                'keep' => [],
                'add' => [],
                'removed' => [],
                'invalid' => [],
            ];
            foreach ($new as $env => $variable) {
                $oldId = isset($old[$env]['id']) ? (int) $old[$env]['id'] : null;
                if ($oldId !== null && array_key_exists($oldId, $values)) {
                    $value = (string) $values[$oldId];
                    $entry['keep'][$env] = $value;
                    if (in_array($env, $rulesChanged, true)) {
                        $error = VariableValidator::validate($value, (string) $variable['rules']);
                        if ($error !== null) {
                            $entry['invalid'][] = ['env_variable' => $env, 'value' => $value, 'rules' => (string) $variable['rules'], 'error' => $error];
                        }
                    }
                } else {
                    // New variable, or the server never stored a value: start from the default.
                    $entry['add'][$env] = (string) $variable['default_value'];
                }
            }
            foreach ($removed as $env) {
                $oldId = (int) ($old[$env]['id'] ?? 0);
                if (array_key_exists($oldId, $values)) {
                    $entry['removed'][$env] = (string) $values[$oldId];
                }
            }
            $invalidCount += count($entry['invalid']);
            $servers[] = $entry;
        }

        return [
            'added' => $added,
            'removed' => $removed,
            'changed' => $changed,
            'unchanged' => $unchanged,
            'rules_changed' => $rulesChanged,
            'servers' => $servers,
            'invalid_count' => $invalidCount,
        ];
    }
}
