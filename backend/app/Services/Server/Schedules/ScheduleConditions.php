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

namespace App\Services\Server\Schedules;

/**
 * Condition groups used by if / else_if steps and by schedule run conditions.
 *
 * A group is {"match": "all"|"any", "rules": [{"subject", "variable"?, "operator", "value", "case_insensitive"?}]}.
 * Subjects: a schedule variable, the server state or CPU / memory / disk usage in percent.
 */
final class ScheduleConditions
{
    public const SUBJECT_VARIABLE = 'variable';
    public const SUBJECT_STATE = 'state';
    public const RESOURCE_SUBJECTS = ['cpu_percent', 'memory_percent', 'disk_percent'];
    public const SUBJECTS = ['variable', 'state', 'cpu_percent', 'memory_percent', 'disk_percent'];
    public const OPERATORS = ['eq', 'neq', 'gt', 'gte', 'lt', 'lte', 'contains', 'not_contains', 'matches', 'not_matches', 'empty', 'not_empty'];
    public const NUMERIC_OPERATORS = ['gt', 'gte', 'lt', 'lte'];
    public const MAX_RULES = 20;

    /**
     * Validate and normalize a group.
     *
     * @param mixed $group decoded JSON
     * @param bool $allowVariables false for schedule run conditions (no variables exist before a run)
     *
     * @throws \InvalidArgumentException
     *
     * @return array{match: string, rules: list<array<string, mixed>>}
     */
    public static function normalize(mixed $group, bool $allowVariables = true): array
    {
        if (!is_array($group)) {
            throw new \InvalidArgumentException('Conditions must be an object with match and rules');
        }
        $match = (string) ($group['match'] ?? 'all');
        if (!in_array($match, ['all', 'any'], true)) {
            throw new \InvalidArgumentException('Condition match must be all or any');
        }
        $rules = $group['rules'] ?? null;
        if (!is_array($rules) || $rules === [] || !array_is_list($rules)) {
            throw new \InvalidArgumentException('Add at least one condition rule');
        }
        if (count($rules) > self::MAX_RULES) {
            throw new \InvalidArgumentException('A condition group can have at most ' . self::MAX_RULES . ' rules');
        }

        $out = [];
        foreach ($rules as $rule) {
            if (!is_array($rule)) {
                throw new \InvalidArgumentException('Invalid condition rule');
            }
            $subject = (string) ($rule['subject'] ?? '');
            if (!in_array($subject, self::SUBJECTS, true) || ($subject === self::SUBJECT_VARIABLE && !$allowVariables)) {
                throw new \InvalidArgumentException('Invalid condition subject: ' . $subject);
            }
            $operator = (string) ($rule['operator'] ?? '');
            if (!in_array($operator, self::OPERATORS, true)) {
                throw new \InvalidArgumentException('Invalid condition operator: ' . $operator);
            }
            $value = $rule['value'] ?? '';
            if (!is_scalar($value)) {
                throw new \InvalidArgumentException('Condition value must be text or a number');
            }
            $value = mb_substr(trim((string) $value), 0, 1024);
            $normalized = ['subject' => $subject, 'operator' => $operator, 'value' => $value];

            if ($subject === self::SUBJECT_VARIABLE) {
                $variable = trim((string) ($rule['variable'] ?? ''));
                if (!ScheduleSteps::isValidVariableName($variable)) {
                    throw new \InvalidArgumentException('Invalid variable name in condition: ' . $variable);
                }
                $normalized['variable'] = $variable;
            }
            if ($subject === self::SUBJECT_STATE) {
                if (!in_array($operator, ['eq', 'neq'], true)) {
                    throw new \InvalidArgumentException('Server state conditions support equals and not equals only');
                }
                if (!in_array(strtolower($value), ScheduleSteps::SERVER_STATES, true)) {
                    throw new \InvalidArgumentException('Invalid server state: ' . $value);
                }
                $normalized['value'] = strtolower($value);
            }
            if (in_array($subject, self::RESOURCE_SUBJECTS, true)) {
                if (!in_array($operator, ['eq', 'neq', 'gt', 'gte', 'lt', 'lte'], true)) {
                    throw new \InvalidArgumentException('Resource conditions support numeric comparisons only');
                }
                if (!is_numeric($value) || (float) $value < 0 || (float) $value > 10000) {
                    throw new \InvalidArgumentException('Resource condition value must be a percentage');
                }
            }
            if (in_array($operator, ['matches', 'not_matches'], true)) {
                if ($value === '') {
                    throw new \InvalidArgumentException('Enter a regular expression');
                }
                if (!ScheduleInterpolator::hasPlaceholder($value) && !self::isValidRegex($value)) {
                    throw new \InvalidArgumentException('Invalid regular expression: ' . $value);
                }
            }
            if (!empty($rule['case_insensitive'])) {
                $normalized['case_insensitive'] = true;
            }
            $out[] = $normalized;
        }

        return ['match' => $match, 'rules' => $out];
    }

    /**
     * Evaluate a normalized group.
     *
     * @param array{match?: string, rules?: list<array<string, mixed>>} $group
     * @param array<string, string> $vars
     * @param callable(): array{state: string, cpu_percent: float|null, memory_percent: float|null, disk_percent: float|null} $resources called at most once, only when a rule needs it
     *
     * @return array{result: bool, rules: list<array{subject: string, operator: string, expected: string, actual: string|null, result: bool}>}
     */
    public static function evaluate(array $group, array $vars, callable $resources): array
    {
        $cache = null;
        $loader = static function () use (&$cache, $resources): array {
            if ($cache === null) {
                try {
                    $cache = $resources();
                } catch (\Throwable) {
                    $cache = ['state' => 'unknown', 'cpu_percent' => null, 'memory_percent' => null, 'disk_percent' => null];
                }
            }

            return $cache;
        };

        $any = ($group['match'] ?? 'all') === 'any';
        $details = [];
        $final = !$any;
        foreach ($group['rules'] ?? [] as $rule) {
            $subject = (string) ($rule['subject'] ?? '');
            $actual = null;
            if ($subject === self::SUBJECT_VARIABLE) {
                $name = (string) ($rule['variable'] ?? '');
                $actual = array_key_exists($name, $vars) ? (string) $vars[$name] : '';
            } elseif ($subject === self::SUBJECT_STATE) {
                $actual = strtolower($loader()['state']);
            } elseif (in_array($subject, self::RESOURCE_SUBJECTS, true)) {
                $metric = $loader()[$subject] ?? null;
                $actual = $metric === null ? null : (string) round((float) $metric, 2);
            }
            $expected = ScheduleInterpolator::render((string) ($rule['value'] ?? ''), $vars);
            $ok = $actual !== null && self::compare((string) ($rule['operator'] ?? 'eq'), $actual, $expected, !empty($rule['case_insensitive']));
            $details[] = ['subject' => $subject === self::SUBJECT_VARIABLE ? 'variable:' . ($rule['variable'] ?? '') : $subject, 'operator' => (string) ($rule['operator'] ?? ''), 'expected' => $expected, 'actual' => $actual, 'result' => $ok];
            if ($any && $ok) {
                $final = true;
            }
            if (!$any && !$ok) {
                $final = false;
            }
        }

        return ['result' => $final, 'rules' => $details];
    }

    public static function compare(string $operator, string $actual, string $expected, bool $caseInsensitive = false): bool
    {
        $numeric = is_numeric($actual) && is_numeric($expected);
        if ($caseInsensitive && !$numeric) {
            $actual = mb_strtolower($actual);
            $expected = mb_strtolower($expected);
        }

        return match ($operator) {
            'eq' => $numeric ? (float) $actual === (float) $expected : $actual === $expected,
            'neq' => $numeric ? (float) $actual !== (float) $expected : $actual !== $expected,
            'gt' => $numeric && (float) $actual > (float) $expected,
            'gte' => $numeric && (float) $actual >= (float) $expected,
            'lt' => $numeric && (float) $actual < (float) $expected,
            'lte' => $numeric && (float) $actual <= (float) $expected,
            'contains' => $expected !== '' && str_contains($actual, $expected),
            'not_contains' => $expected === '' || !str_contains($actual, $expected),
            'matches' => self::regexMatch($expected, $actual, $caseInsensitive) !== null,
            'not_matches' => self::isValidRegex($expected) && self::regexMatch($expected, $actual, $caseInsensitive) === null,
            'empty' => trim($actual) === '',
            'not_empty' => trim($actual) !== '',
            default => false,
        };
    }

    /**
     * Wrap a user pattern (no delimiters) into a PCRE expression.
     */
    public static function toPcre(string $pattern, bool $caseInsensitive = false): string
    {
        return '~' . str_replace('~', '\\~', $pattern) . '~u' . ($caseInsensitive ? 'i' : '');
    }

    public static function isValidRegex(string $pattern): bool
    {
        if ($pattern === '' || strlen($pattern) > 1024) {
            return false;
        }

        return @preg_match(self::toPcre($pattern), '') !== false;
    }

    /**
     * @return array<int|string, string>|null the match groups, or null when there is no match / the pattern is invalid
     */
    public static function regexMatch(string $pattern, string $subject, bool $caseInsensitive = false): ?array
    {
        if (!self::isValidRegex($pattern)) {
            return null;
        }
        $matches = [];
        $result = @preg_match(self::toPcre($pattern, $caseInsensitive), $subject, $matches);

        return $result === 1 ? $matches : null;
    }
}
