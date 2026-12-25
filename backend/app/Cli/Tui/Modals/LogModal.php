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
 * Scrollable log text that starts at the newest line.
 */
class LogModal implements Modal
{
    private int $page = 1;

    /** First visible line, null until the size of the screen is known. */
    private ?int $scroll = null;

    private int $maxScroll = 0;

    /** @param list<string> $lines */
    public function __construct(private readonly string $title, private readonly array $lines)
    {
    }

    public function draw(Canvas $canvas): void
    {
        $area = $canvas->dialog($this->title, $canvas->area->width - 2, $canvas->area->height - 2);
        $lines = [];
        foreach ($this->lines as $line) {
            array_push($lines, ...Canvas::wrap(rtrim(Output::plain($line)), $area->width));
        }
        $this->page = max(1, $area->height - 2);
        $this->maxScroll = max(0, count($lines) - $this->page);
        $this->scroll = min($this->scroll ?? $this->maxScroll, $this->maxScroll);
        foreach (array_slice($lines === [] ? ['The log is empty.'] : $lines, $this->scroll, $this->page) as $i => $line) {
            $canvas->text($area->left(), $area->top() + $i, $line, Theme::text(), $area->width);
        }
        $canvas->hints(
            $area->left(),
            $area->bottom() - 1,
            ($this->maxScroll > 0 ? ['↑↓' => 'scroll', 'n p' => 'page'] : []) + ['esc' => 'close'],
            $area->width
        );
    }

    public function handle(Key $key, Tui $tui): void
    {
        $scroll = $this->scroll ?? $this->maxScroll;
        if ($key->is('esc', 'enter', 'q')) {
            $tui->close();

            return;
        }
        $this->scroll = max(0, min($this->maxScroll, match (true) {
            $key->is('down', 'j') => $scroll + 1,
            $key->is('up', 'k') => $scroll - 1,
            $key->is('pagedown', 'n') => $scroll + $this->page,
            $key->is('pageup', 'p') => $scroll - $this->page,
            $key->is('home') => 0,
            $key->is('end') => $this->maxScroll,
            default => $scroll,
        }));
    }
}
