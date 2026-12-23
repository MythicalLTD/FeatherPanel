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

use App\Cli\Support\Output;
use PhpTui\Tui\Style\Style;
use PhpTui\Tui\Display\Area;
use PhpTui\Tui\Widget\Widget;
use PhpTui\Tui\Widget\Borders;
use PhpTui\Tui\Color\AnsiColor;
use PhpTui\Tui\Position\Position;
use PhpTui\Tui\Widget\BorderType;
use PhpTui\Tui\Extension\Core\Widget\BlockWidget;
use PhpTui\Tui\Extension\Core\Widget\Buffer\BufferContext;

/**
 * Drawing helpers over a php-tui buffer. Text is cleaned and clipped here, so no
 * database value can move the cursor or spill out of its area.
 */
class Canvas
{
    public readonly Area $area;

    public function __construct(private readonly BufferContext $context)
    {
        $this->area = $context->area;
    }

    public function widget(Widget $widget, Area $area): void
    {
        if ($area->width > 0 && $area->height > 0) {
            $this->context->draw($widget, $area);
        }
    }

    /** Write one line and return the column after it. */
    public function text(int $x, int $y, string $text, Style $style, int $width): int
    {
        $width = min($width, $this->area->right() - $x);
        if ($width <= 0 || $y < $this->area->top() || $y >= $this->area->bottom()) {
            return $x;
        }
        $text = Output::truncate(Output::clean($text), $width);
        $this->context->buffer->putString(Position::at($x, $y), $text, $style);

        return $x + mb_strwidth($text);
    }

    public function fill(Area $area, Style $style): void
    {
        for ($y = $area->top(); $y < min($area->bottom(), $this->area->bottom()); ++$y) {
            for ($x = $area->left(); $x < min($area->right(), $this->area->right()); ++$x) {
                $cell = $this->context->buffer->get(Position::at($x, $y));
                $cell->setChar(' ');
                $cell->fg = AnsiColor::Reset;
                $cell->bg = AnsiColor::Reset;
                $cell->modifiers = 0;
                $cell->setStyle($style);
            }
        }
    }

    /** Draw a titled box and return the area inside it, with one column of padding. */
    public function box(Area $area, string $title, ?Style $border = null): Area
    {
        $this->widget(
            BlockWidget::default()
                ->borders(Borders::ALL)
                ->borderType(BorderType::Rounded)
                ->borderStyle($border ?? Theme::border()),
            $area
        );
        $this->text($area->left() + 2, $area->top(), ' ' . $title . ' ', Theme::accent(), $area->width - 4);

        return Area::fromScalars($area->left() + 2, $area->top() + 1, max(0, $area->width - 4), max(0, $area->height - 2));
    }

    /** Clear a centred box for a dialog and return the area inside it. */
    public function dialog(string $title, int $width, int $height, ?Style $border = null): Area
    {
        $width = min($width, $this->area->width - 2);
        $height = min($height, $this->area->height - 2);
        $area = Area::fromScalars(
            intdiv($this->area->width - $width, 2),
            intdiv($this->area->height - $height, 2),
            $width,
            $height
        );
        $this->fill($area, Theme::text());

        return $this->box($area, $title, $border ?? Theme::accent());
    }

    /**
     * Key hints: `key label  key label`, dropping the ones that do not fit.
     *
     * @param array<string, string> $hints
     */
    public function hints(int $x, int $y, array $hints, int $width): void
    {
        $end = $x + $width;
        foreach ($hints as $key => $label) {
            $key = (string) $key;
            if ($x + mb_strwidth($key) + 1 + mb_strwidth($label) > $end) {
                break;
            }
            $x = $this->text($x, $y, $key, Theme::accent(), $end - $x);
            $x = $this->text($x + 1, $y, $label, Theme::muted(), $end - $x - 1) + 2;
        }
    }

    /**
     * @return list<string>
     */
    public static function wrap(string $text, int $width): array
    {
        $lines = [];
        $line = '';
        foreach (explode(' ', Output::clean($text)) as $word) {
            while (mb_strwidth($word) > $width) {
                $room = $line === '' ? $width : $width - mb_strwidth($line) - 1;
                if ($room > 0) {
                    $part = mb_strimwidth($word, 0, $room);
                    if ($part !== '') {
                        $line .= ($line === '' ? '' : ' ') . $part;
                        $word = mb_substr($word, mb_strlen($part));
                    }
                }
                $lines[] = $line;
                $line = '';
            }
            if ($line !== '' && mb_strwidth($line) + 1 + mb_strwidth($word) > $width) {
                $lines[] = $line;
                $line = '';
            }
            $line .= ($line === '' ? '' : ' ') . $word;
        }
        $lines[] = $line;

        return $lines;
    }
}
