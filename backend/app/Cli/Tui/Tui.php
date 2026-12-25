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

use App\App;
use PhpTui\Tui\Text\Line;
use PhpTui\Tui\Text\Span;
use App\Cli\Support\Output;
use PhpTui\Tui\Display\Area;
use PhpTui\Tui\Display\Display;
use App\Cli\Support\CliException;
use App\Cli\Tui\Modals\InfoModal;
use PhpTui\Tui\Layout\Constraint;
use PhpTui\Tui\Extension\Core\Widget\TableWidget;
use PhpTui\Tui\Extension\Core\Widget\BufferWidget;
use PhpTui\Tui\Extension\Core\Widget\Table\TableRow;
use PhpTui\Tui\Extension\Core\Widget\Table\TableCell;
use PhpTui\Tui\Extension\Core\Widget\Buffer\BufferContext;

/**
 * State and drawing of the full-screen UI. It knows nothing about the terminal
 * itself: TuiRunner feeds it keys, and tests can do the same.
 */
class Tui
{
    public const MIN_WIDTH = 60;
    public const MIN_HEIGHT = 16;

    private const COLUMN_GAP = 2;

    private int $active = 0;
    private int $page = 1;
    private int $selected = 0;
    private int $limit = 10;
    private string $search = '';
    private bool $searching = false;
    private bool $stale = true;
    private bool $running = true;

    /** @var list<array<string, mixed>> */
    private array $rows = [];
    private int $total = 0;

    /** @var list<Modal> */
    private array $modals = [];

    /** @var array{string, bool}|null message, is error */
    private ?array $notice = null;

    /** @param non-empty-list<Section> $sections */
    public function __construct(private readonly array $sections, private readonly Display $display, string $start = '')
    {
        $this->select($start);
    }

    public function isRunning(): bool
    {
        return $this->running;
    }

    public function open(Modal $modal): void
    {
        $this->modals[] = $modal;
    }

    public function close(): void
    {
        array_pop($this->modals);
    }

    /** Close one dialog, also when another was opened on top of it. */
    public function dismiss(Modal $modal): void
    {
        $this->modals = array_values(array_filter($this->modals, static fn (Modal $open): bool => $open !== $modal));
    }

    public function notify(string $message, bool $isError = false): void
    {
        $this->notice = [$message, $isError];
    }

    public function reload(): void
    {
        $this->stale = true;
    }

    /** Switch to a section by id. */
    public function select(string $id): void
    {
        foreach ($this->sections as $index => $section) {
            if ($section->id() === $id) {
                $this->activate($index);
            }
        }
    }

    /**
     * Run a change, then show its result and reload the list.
     *
     * @param \Closure(): string $run
     */
    public function attempt(\Closure $run): void
    {
        try {
            $this->notify($run());
        } catch (CliException $e) {
            $this->notify($e->getMessage(), true);
        }
        $this->reload();
    }

    public function handle(Key $key): void
    {
        if ($key->is('ctrl+c')) {
            $this->running = false;

            return;
        }
        $this->notice = null;
        try {
            $this->dispatch($key);
        } catch (CliException $e) {
            $this->notify($e->getMessage(), true);
        } catch (\Throwable $e) {
            App::getInstance(true)->getLogger()->error('TUI: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
            $this->notify('Something went wrong: ' . $e->getMessage(), true);
        }
    }

    public function draw(): void
    {
        $this->display->draw(BufferWidget::new(function (BufferContext $context): void {
            $canvas = new Canvas($context);
            $area = $canvas->area;
            if ($area->width < self::MIN_WIDTH || $area->height < self::MIN_HEIGHT) {
                $canvas->text(0, 0, sprintf('Terminal too small: needs %dx%d', self::MIN_WIDTH, self::MIN_HEIGHT), Theme::warning(), $area->width);
                $canvas->text(0, 1, 'Enlarge it, or press q to quit', Theme::muted(), $area->width);

                return;
            }
            $this->drawTabs($canvas);
            $this->drawList($canvas, Area::fromScalars(0, 2, $area->width, $area->height - 4));
            $this->drawFooter($canvas, $area->bottom() - 2);
            foreach ($this->modals as $modal) {
                $modal->draw($canvas);
            }
        }));
    }

    private function dispatch(Key $key): void
    {
        if ($this->modals !== []) {
            $this->modals[count($this->modals) - 1]->handle($key, $this);

            return;
        }
        if ($this->searching) {
            $this->handleSearch($key);

            return;
        }

        $row = $this->rows[$this->selected] ?? null;
        foreach ($this->section()->actions($row) as $action) {
            if ($key->is($action->key)) {
                ($action->run)($this, $row);

                return;
            }
        }

        $pages = $this->pages();
        if ($key->is('q')) {
            $this->running = false;
        } elseif ($key->is('down', 'j')) {
            $this->move(1);
        } elseif ($key->is('up', 'k')) {
            $this->move(-1);
        } elseif ($key->is('pagedown', 'n') && $this->page < $pages) {
            $this->goToPage($this->page + 1);
        } elseif ($key->is('pageup', 'p') && $this->page > 1) {
            $this->goToPage($this->page - 1);
        } elseif ($key->is('home')) {
            $this->goToPage(1);
        } elseif ($key->is('end')) {
            $this->goToPage($pages);
        } elseif ($key->is('tab', 'right')) {
            $this->activate(($this->active + 1) % count($this->sections));
        } elseif ($key->is('backtab', 'left')) {
            $this->activate(($this->active + count($this->sections) - 1) % count($this->sections));
        } elseif ($key->char !== null && ctype_digit($key->char) && isset($this->sections[(int) $key->char - 1])) {
            $this->activate((int) $key->char - 1);
        } elseif ($key->is('/') && $this->section()->isSearchable()) {
            $this->searching = true;
        } elseif ($key->is('esc') && $this->search !== '') {
            $this->search = '';
            $this->goToPage(1);
        } elseif ($key->is('r')) {
            $this->reload();
        } elseif ($key->is('?')) {
            $this->open($this->help($row));
        } elseif ($key->is('enter') && $row !== null) {
            $this->section()->open($this, $row);
        }
    }

    private function handleSearch(Key $key): void
    {
        if ($key->is('enter')) {
            $this->searching = false;

            return;
        }
        if ($key->is('esc')) {
            $this->searching = false;
            $this->search = '';
        } elseif ($key->is('backspace')) {
            $this->search = mb_substr($this->search, 0, -1);
        } elseif ($key->char !== null && mb_strlen($this->search) < 100) {
            $this->search .= $key->char;
        } else {
            return;
        }
        $this->goToPage(1);
    }

    private function section(): Section
    {
        return $this->sections[$this->active];
    }

    private function activate(int $index): void
    {
        $this->active = $index;
        $this->search = '';
        $this->goToPage(1);
    }

    private function goToPage(int $page): void
    {
        $this->page = $page;
        $this->selected = 0;
        $this->stale = true;
    }

    /** Move the selection, continuing on the next or previous page at the ends. */
    private function move(int $step): void
    {
        $target = $this->selected + $step;
        if ($target >= 0 && $target < count($this->rows)) {
            $this->selected = $target;
        } elseif ($target > 0 && $this->page < $this->pages()) {
            $this->goToPage($this->page + 1);
        } elseif ($target < 0 && $this->page > 1) {
            $this->goToPage($this->page - 1);
            $this->selected = $this->limit - 1;
        }
    }

    private function pages(): int
    {
        return max(1, (int) ceil($this->total / $this->limit));
    }

    private function load(int $limit): void
    {
        if ($limit !== $this->limit) {
            // After a resize, stay on the page that holds the selected row.
            $offset = ($this->page - 1) * $this->limit + $this->selected;
            $this->limit = $limit;
            $this->page = intdiv($offset, $limit) + 1;
            $this->selected = $offset % $limit;
            $this->stale = true;
        }
        if (!$this->stale) {
            return;
        }
        $this->stale = false;
        try {
            ['rows' => $this->rows, 'total' => $this->total] = $this->section()->load($this->page, $limit, $this->search);
            if ($this->rows === [] && $this->page > 1) {
                $this->page = $this->pages();
                ['rows' => $this->rows, 'total' => $this->total] = $this->section()->load($this->page, $limit, $this->search);
            }
        } catch (\Throwable $e) {
            $this->rows = [];
            $this->total = 0;
            $this->notify('Could not load the list: ' . $e->getMessage(), true);
        }
        $this->selected = max(0, min($this->selected, count($this->rows) - 1));
    }

    private function drawTabs(Canvas $canvas): void
    {
        $tabs = array_sum(array_map(static fn (Section $section): int => mb_strwidth($section->title()) + 4, $this->sections));
        // The tabs matter more than the name when both do not fit.
        $x = $canvas->area->width >= $tabs + 16 ? $canvas->text(1, 0, 'FeatherPanel', Theme::accent(), 14) + 2 : 0;
        foreach ($this->sections as $index => $section) {
            $style = $index === $this->active ? Theme::selected() : Theme::muted();
            $x = $canvas->text($x, 0, ' ' . ($index + 1) . ' ' . $section->title() . ' ', $style, $canvas->area->width - $x);
        }
    }

    private function drawList(Canvas $canvas, Area $area): void
    {
        $section = $this->section();
        $this->load(max(1, $area->height - 3));

        $title = $section->title();
        if ($this->total > 0) {
            $title .= ' · ' . $this->total . ($this->pages() > 1 ? " · page {$this->page}/{$this->pages()}" : '');
        }
        $inner = $canvas->box($area, $title);
        if ($this->rows === []) {
            $canvas->text($inner->left(), $inner->top(), $this->search === '' ? 'Nothing here yet.' : 'No matches.', Theme::muted(), $inner->width);

            return;
        }

        $columns = $section->columns();
        $fixed = array_sum($columns) + self::COLUMN_GAP * (count($columns) - 1);
        $widths = array_map(static fn (int $width): int => $width === 0 ? max(8, $inner->width - $fixed) : $width, array_values($columns));

        $rows = array_map(static function (array $row) use ($section, $widths): TableRow {
            $cells = [];
            foreach ($section->cells($row) as $i => $cell) {
                [$text, $tone] = is_array($cell) ? $cell : [$cell, 'text'];
                $cells[] = TableCell::fromLine(Line::fromSpan(Span::styled(Output::truncate(Output::clean($text), $widths[$i]), Theme::$tone())));
            }

            return TableRow::fromCells(...$cells);
        }, $this->rows);

        $table = TableWidget::default()
            ->header(TableRow::fromCells(...array_map(
                static fn (string $label): TableCell => TableCell::fromLine(Line::fromSpan(Span::styled($label, Theme::muted()))),
                array_keys($columns)
            )))
            ->widths(...array_map(static fn (int $width): Constraint => Constraint::length($width), $widths))
            ->rows(...$rows);
        $table->columnSpacing = self::COLUMN_GAP;
        $canvas->widget($table, $inner);
        // Drawn here rather than by the table, so the highlight also replaces the cell colours.
        $y = $inner->top() + 1 + $this->selected;
        $canvas->fill(Area::fromScalars($inner->left() - 1, $y, $inner->width + 2, 1), Theme::selected());
        $x = $inner->left();
        foreach ($section->cells($this->rows[$this->selected]) as $i => $cell) {
            $canvas->text($x, $y, is_array($cell) ? $cell[0] : $cell, Theme::selected(), $widths[$i]);
            $x += $widths[$i] + self::COLUMN_GAP;
        }
    }

    private function drawFooter(Canvas $canvas, int $y): void
    {
        $width = $canvas->area->width - 2;
        if ($this->searching || $this->search !== '') {
            $x = $canvas->text(1, $y, 'Search: ', Theme::accent(), $width);
            $x = $canvas->text($x, $y, $this->search, Theme::text(), $width - $x);
            if ($this->searching) {
                $canvas->text($x, $y, ' ', Theme::selected(), 1);
            } else {
                $canvas->text($x + 2, $y, 'esc to clear', Theme::muted(), $width - $x - 2);
            }
        }
        if ($this->notice !== null) {
            [$message, $isError] = $this->notice;
            $canvas->fill(Area::fromScalars(0, $y, $canvas->area->width, 1), Theme::text());
            $canvas->text(1, $y, ($isError ? '✗ ' : '✓ ') . $message, $isError ? Theme::danger() : Theme::success(), $width);
        }

        $hints = $this->rows === [] ? [] : ['enter' => 'open'];
        foreach ($this->section()->actions($this->rows[$this->selected] ?? null) as $action) {
            $hints[$action->key] = $action->label;
        }
        $general = ['?' => 'help', 'q' => 'quit'] + ($this->section()->isSearchable() ? ['/' => 'search'] : []);
        $generalWidth = array_sum(array_map(static fn (string $key, string $label): int => mb_strwidth($key . $label) + 3, array_keys($general), $general)) - 2;
        $canvas->hints(1, $y + 1, $hints, $width - $generalWidth - 2);
        $canvas->hints($canvas->area->width - 1 - $generalWidth, $y + 1, $general, $generalWidth);
    }

    /** @param array<string, mixed>|null $row */
    private function help(?array $row): InfoModal
    {
        $keys = [];
        foreach ($this->section()->actions($row) as $action) {
            $keys[$action->key] = $action->label;
        }

        return new InfoModal('Keys', $keys + [
            'enter' => 'open the selected row',
            '↑↓ or j k' => 'move',
            'n p' => 'next / previous page (also page down / page up)',
            '←→ or tab' => 'switch tab (also 1-' . count($this->sections) . ')',
            '/' => 'search, esc clears it',
            'r' => 'refresh',
            'q' => 'quit (also ctrl+c)',
        ]);
    }
}
