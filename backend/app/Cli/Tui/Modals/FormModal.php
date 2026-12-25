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
use App\Cli\Tui\Tui;
use App\Cli\Tui\Modal;
use App\Cli\Tui\Theme;
use App\Cli\Tui\Canvas;
use App\Cli\Support\CliException;

/**
 * A form. A rejected submit keeps the form open with the reason, so nothing has
 * to be typed twice.
 */
class FormModal implements Modal
{
    private const WIDTH = 72;

    private int $focus = 0;
    private ?string $error = null;

    /**
     * @param non-empty-list<Field> $fields
     * @param \Closure(array<string, string>): string $submit returns the success message, throws CliException to reject
     */
    public function __construct(
        private readonly string $title,
        private readonly array $fields,
        private readonly \Closure $submit,
        private readonly string $note = '',
    ) {
    }

    public function draw(Canvas $canvas): void
    {
        $inner = min(self::WIDTH, $canvas->area->width - 2) - 4;
        $message = $this->error ?? $this->note;
        $lines = $message === '' ? [] : array_slice(Canvas::wrap($message, $inner), 0, 4);
        $labelWidth = max(array_map(static fn (Field $field): int => mb_strwidth($field->label), $this->fields)) + 2;

        $area = $canvas->dialog($this->title, self::WIDTH, count($this->fields) + count($lines) + ($lines === [] ? 4 : 5));
        $y = $area->top();
        foreach ($this->fields as $i => $field) {
            $focused = $i === $this->focus;
            $canvas->text($area->left(), $y, $field->label, $focused ? Theme::accent() : Theme::muted(), $labelWidth);
            $field->draw($canvas, $area->left() + $labelWidth, $y, $area->width - $labelWidth, $focused);
            ++$y;
        }
        if ($lines !== []) {
            ++$y;
            foreach ($lines as $line) {
                $canvas->text($area->left(), $y++, $line, $this->error === null ? Theme::muted() : Theme::danger(), $area->width);
            }
        }
        $hints = count($this->fields) > 1 ? ['tab' => 'next'] : [];
        if ($this->fields[$this->focus]->isChoice()) {
            $hints['←→'] = 'choose';
        }
        $canvas->hints($area->left(), $area->bottom() - 1, $hints + [
            $this->isLast() ? 'enter' : 'ctrl+s' => 'save',
            'esc' => 'cancel',
        ], $area->width);
    }

    public function handle(Key $key, Tui $tui): void
    {
        $count = count($this->fields);
        if ($key->is('esc')) {
            $tui->close();
        } elseif ($key->is('ctrl+s') || ($key->is('enter') && $this->isLast())) {
            $this->save($tui);
        } elseif ($key->is('tab', 'down', 'enter')) {
            $this->focus = ($this->focus + 1) % $count;
        } elseif ($key->is('backtab', 'up')) {
            $this->focus = ($this->focus + $count - 1) % $count;
        } else {
            $this->fields[$this->focus]->handle($key);
        }
    }

    private function isLast(): bool
    {
        return $this->focus === count($this->fields) - 1;
    }

    private function save(Tui $tui): void
    {
        $values = [];
        foreach ($this->fields as $field) {
            $values[$field->name] = $field->value();
        }
        try {
            $message = ($this->submit)($values);
        } catch (CliException $e) {
            $this->error = $e->getMessage();

            return;
        }
        $tui->dismiss($this);
        if ($message !== '') {
            $tui->notify($message);
        }
        $tui->reload();
    }
}
