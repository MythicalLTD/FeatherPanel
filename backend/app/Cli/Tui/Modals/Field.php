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

namespace App\Cli\Tui\Modals;

use App\Cli\Tui\Key;
use App\Cli\Tui\Theme;
use App\Cli\Tui\Canvas;

/**
 * One form input: free text, a password, or a choice from a fixed list.
 */
class Field
{
    private int $cursor;

    /** @param array<int|string, string> $options value => label; makes the field a choice */
    private function __construct(
        public readonly string $name,
        public readonly string $label,
        private string $value,
        private readonly bool $secret = false,
        private readonly array $options = [],
    ) {
        $this->cursor = mb_strlen($value);
    }

    public static function text(string $name, string $label, string $value = ''): self
    {
        return new self($name, $label, $value);
    }

    public static function password(string $name, string $label): self
    {
        return new self($name, $label, '', true);
    }

    /** @param array<int|string, string> $options value => label */
    public static function choice(string $name, string $label, array $options, string $value): self
    {
        if (!isset($options[$value])) {
            $options = [$value => $value === '' ? '-' : $value] + $options;
        }

        return new self($name, $label, $value, false, $options);
    }

    public function value(): string
    {
        return $this->value;
    }

    public function isChoice(): bool
    {
        return $this->options !== [];
    }

    public function handle(Key $key): void
    {
        if ($this->options !== []) {
            $values = array_map(strval(...), array_keys($this->options));
            $index = (int) array_search($this->value, $values, true);
            $step = $key->is('right', ' ') ? 1 : ($key->is('left') ? -1 : 0);
            $this->value = $values[($index + $step + count($values)) % count($values)];

            return;
        }

        $length = mb_strlen($this->value);
        if ($key->char !== null) {
            $this->replace($this->cursor, 0, $key->char);
            ++$this->cursor;
        } elseif ($key->is('backspace') && $this->cursor > 0) {
            $this->replace(--$this->cursor, 1);
        } elseif ($key->is('delete')) {
            $this->replace($this->cursor, 1);
        } elseif ($key->is('left')) {
            $this->cursor = max(0, $this->cursor - 1);
        } elseif ($key->is('right')) {
            $this->cursor = min($length, $this->cursor + 1);
        } elseif ($key->is('home')) {
            $this->cursor = 0;
        } elseif ($key->is('end')) {
            $this->cursor = $length;
        } elseif ($key->is('ctrl+u')) {
            $this->value = '';
            $this->cursor = 0;
        }
    }

    public function draw(Canvas $canvas, int $x, int $y, int $width, bool $focused): void
    {
        if ($this->options !== []) {
            $label = $this->options[$this->value];
            $canvas->text($x, $y, $focused ? "‹ $label ›" : "  $label", $focused ? Theme::accent() : Theme::text(), $width);

            return;
        }

        $shown = $this->secret ? str_repeat('•', mb_strlen($this->value)) : $this->value;
        // Keep the cursor in view when the value is wider than the field.
        $start = 0;
        while (mb_strwidth(mb_substr($shown, $start, $this->cursor - $start)) >= $width - 1) {
            ++$start;
        }
        if (!$focused) {
            $canvas->text($x, $y, $shown === '' ? '-' : $shown, $shown === '' ? Theme::muted() : Theme::text(), $width);

            return;
        }
        $end = $canvas->text($x, $y, mb_substr($shown, $start, $this->cursor - $start), Theme::text(), $width);
        $under = mb_substr($shown, $this->cursor, 1);
        $end = $canvas->text($end, $y, $under === '' ? ' ' : $under, Theme::selected(), $x + $width - $end);
        $canvas->text($end, $y, mb_substr($shown, $this->cursor + 1), Theme::text(), $x + $width - $end);
    }

    private function replace(int $offset, int $length, string $insert = ''): void
    {
        $this->value = mb_substr($this->value, 0, $offset) . $insert . mb_substr($this->value, $offset + $length);
    }
}
