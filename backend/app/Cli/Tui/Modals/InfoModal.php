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
use App\Cli\Support\Output;

/**
 * Scrollable list of labelled values.
 */
class InfoModal implements Modal
{
    private const WIDTH = 76;

    private int $scroll = 0;
    private int $maxScroll = 0;

    /** @param array<string, mixed> $values */
    public function __construct(private readonly string $title, private readonly array $values)
    {
    }

    public function draw(Canvas $canvas): void
    {
        $inner = min(self::WIDTH, $canvas->area->width - 2) - 4;
        $labelWidth = min(20, max(array_map(mb_strwidth(...), array_keys($this->values))) + 2);
        $lines = [];
        foreach ($this->values as $label => $value) {
            $text = Output::clean(is_bool($value) ? ($value ? 'yes' : 'no') : $value);
            foreach (Canvas::wrap($text === '' ? '-' : $text, max(8, $inner - $labelWidth)) as $i => $part) {
                $lines[] = [$i === 0 ? str_replace('_', ' ', (string) $label) : '', $part];
            }
        }

        $area = $canvas->dialog($this->title, self::WIDTH, count($lines) + 4);
        $visible = max(1, $area->height - 2);
        $this->maxScroll = max(0, count($lines) - $visible);
        $this->scroll = min($this->scroll, $this->maxScroll);
        foreach (array_slice($lines, $this->scroll, $visible) as $i => [$label, $text]) {
            $canvas->text($area->left(), $area->top() + $i, $label, Theme::muted(), $labelWidth);
            $canvas->text($area->left() + $labelWidth, $area->top() + $i, $text, Theme::text(), $area->width - $labelWidth);
        }
        $canvas->hints(
            $area->left(),
            $area->bottom() - 1,
            ($this->maxScroll > 0 ? ['↑↓' => 'scroll'] : []) + ['esc' => 'close'],
            $area->width
        );
    }

    public function handle(Key $key, Tui $tui): void
    {
        if ($key->is('esc', 'enter', 'q')) {
            $tui->close();
        } elseif ($key->is('down', 'j')) {
            $this->scroll = min($this->maxScroll, $this->scroll + 1);
        } elseif ($key->is('up', 'k')) {
            $this->scroll = max(0, $this->scroll - 1);
        }
    }
}
