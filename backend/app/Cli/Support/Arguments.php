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

namespace App\Cli\Support;

/**
 * Parses `command sub positional --option=value --option value --flag`.
 */
class Arguments
{
    /**
     * @param list<string> $positionals
     * @param array<string, string|true> $options
     */
    private function __construct(private readonly array $positionals, private readonly array $options)
    {
    }

    /**
     * @param array<int, string> $args arguments after the command name
     * @param list<string> $valueOptions options that take a value
     * @param list<string> $flags options that do not take a value
     */
    public static function parse(array $args, array $valueOptions, array $flags): self
    {
        $positionals = [];
        $options = [];
        $args = array_values($args);

        for ($i = 0, $count = count($args); $i < $count; ++$i) {
            $arg = (string) $args[$i];
            if ($arg === '--') {
                array_push($positionals, ...array_slice($args, $i + 1));
                break;
            }
            if (!str_starts_with($arg, '--')) {
                $positionals[] = $arg;
                continue;
            }

            [$name, $value] = array_pad(explode('=', substr($arg, 2), 2), 2, null);
            if (in_array($name, $flags, true)) {
                if ($value !== null) {
                    throw new CliException("--$name does not take a value");
                }
                $options[$name] = true;
                continue;
            }
            if (!in_array($name, $valueOptions, true)) {
                throw new CliException("Unknown option --$name");
            }
            if ($value === null) {
                if (!isset($args[$i + 1]) || str_starts_with((string) $args[$i + 1], '--')) {
                    throw new CliException("--$name needs a value");
                }
                $value = (string) $args[++$i];
            }
            $options[$name] = $value;
        }

        return new self($positionals, $options);
    }

    public function positional(int $index): ?string
    {
        return $this->positionals[$index] ?? null;
    }

    public function requirePositional(int $index, string $label): string
    {
        $value = $this->positional($index);
        if ($value === null || trim($value) === '') {
            throw new CliException("Missing <$label>");
        }

        return $value;
    }

    /** Positional arguments from $index on, joined with spaces (for unquoted text). */
    public function rest(int $index): string
    {
        return implode(' ', array_slice($this->positionals, $index));
    }

    public function has(string $name): bool
    {
        return isset($this->options[$name]);
    }

    public function get(string $name): ?string
    {
        $value = $this->options[$name] ?? null;

        return is_string($value) ? $value : null;
    }

    public function int(string $name, int $default, int $min, int $max): int
    {
        $value = $this->get($name);
        if ($value === null) {
            return $default;
        }
        if (!ctype_digit($value) || (int) $value < $min || (int) $value > $max) {
            throw new CliException("--$name must be a whole number from $min to $max");
        }

        return (int) $value;
    }
}
