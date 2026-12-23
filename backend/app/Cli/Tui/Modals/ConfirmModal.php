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

/**
 * Yes/no question. With `$phrase` the exact text has to be typed first, for
 * changes that cannot be undone.
 */
class ConfirmModal implements Modal
{
    private const WIDTH = 64;

    private string $typed = '';

    /** @param \Closure(): string $run returns the success message */
    public function __construct(
        private readonly string $title,
        private readonly string $question,
        private readonly \Closure $run,
        private readonly ?string $phrase = null,
    ) {
    }

    public function draw(Canvas $canvas): void
    {
        $lines = Canvas::wrap($this->question, min(self::WIDTH, $canvas->area->width - 2) - 4);
        $area = $canvas->dialog($this->title, self::WIDTH, count($lines) + ($this->phrase === null ? 4 : 6), Theme::warning());
        $y = $area->top();
        foreach ($lines as $line) {
            $canvas->text($area->left(), $y++, $line, Theme::text(), $area->width);
        }
        ++$y;
        if ($this->phrase !== null) {
            $x = $canvas->text($area->left(), $y, "Type {$this->phrase} to confirm: ", Theme::muted(), $area->width);
            $x = $canvas->text($x, $y, $this->typed, Theme::accent(), $area->right() - $x);
            $canvas->text($x, $y, ' ', Theme::selected(), 1);
            $y += 2;
            $canvas->hints($area->left(), $y, ['enter' => 'confirm', 'esc' => 'cancel'], $area->width);

            return;
        }
        $canvas->hints($area->left(), $y, ['y' => 'yes', 'n' => 'no'], $area->width);
    }

    public function handle(Key $key, Tui $tui): void
    {
        if ($key->is('esc') || ($this->phrase === null && $key->is('n', 'q'))) {
            $tui->close();

            return;
        }
        if ($this->phrase === null) {
            if ($key->is('y')) {
                $this->confirm($tui);
            }

            return;
        }
        if ($key->is('enter')) {
            if ($this->typed === $this->phrase) {
                $this->confirm($tui);
            }
        } elseif ($key->is('backspace')) {
            $this->typed = mb_substr($this->typed, 0, -1);
        } elseif ($key->char !== null && mb_strlen($this->typed) < 64) {
            $this->typed .= $key->char;
        }
    }

    private function confirm(Tui $tui): void
    {
        $tui->close();
        $tui->attempt($this->run);
    }
}
