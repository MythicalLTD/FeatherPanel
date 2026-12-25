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

use App\Cli\Tui\Key;
use App\Cli\Tui\Tui;
use App\Cli\Tui\Action;
use App\Cli\Tui\Section;
use App\Cli\Tui\Modals\Field;
use PhpTui\Tui\DisplayBuilder;
use PHPUnit\Framework\TestCase;
use App\Cli\Tui\Modals\LogModal;
use App\Cli\Support\CliException;
use App\Cli\Tui\Modals\FormModal;
use App\Cli\Tui\Modals\ConfirmModal;
use PhpTui\Tui\Display\Backend\DummyBackend;

class TuiTest extends TestCase
{
    /** @var list<string> */
    public array $saved = [];
    private DummyBackend $backend;
    private Tui $tui;

    protected function setUp(): void
    {
        $test = $this;
        $section = new class ($test) extends Section {
            public function __construct(private TuiTest $test)
            {
            }

            public function id(): string
            {
                return 'items';
            }

            public function title(): string
            {
                return 'Items';
            }

            public function columns(): array
            {
                return ['ID' => 4, 'Name' => 0];
            }

            public function load(int $page, int $limit, string $search): array
            {
                $rows = array_values(array_filter(
                    array_map(static fn (int $id): array => ['id' => $id, 'name' => "item-$id"], range(1, 30)),
                    static fn (array $row): bool => $search === '' || str_contains($row['name'], $search)
                ));

                return ['rows' => array_slice($rows, ($page - 1) * $limit, $limit), 'total' => count($rows)];
            }

            public function cells(array $row): array
            {
                return [(string) $row['id'], $row['name']];
            }

            public function open(Tui $tui, array $row): void
            {
                $tui->open(new FormModal('Rename', [Field::text('name', 'Name', $row['name'])], function (array $values): string {
                    if ($values['name'] === '') {
                        throw new CliException('Name is required');
                    }
                    $this->test->saved[] = $values['name'];

                    return 'Renamed';
                }));
            }

            public function actions(?array $row): array
            {
                return [new Action('d', 'delete', function (Tui $tui, ?array $row): void {
                    $tui->open(new ConfirmModal('Delete', 'Sure?', function () use ($row): string {
                        $this->test->saved[] = 'deleted ' . $row['name'];

                        return 'Deleted';
                    }, $row['name']));
                })];
            }
        };
        $this->backend = DummyBackend::fromDimensions(80, 20);
        $this->tui = new Tui([$section], DisplayBuilder::default($this->backend)->fullscreen()->build(), 'items');
        $this->tui->draw();
    }

    public function testPagesAndSearches(): void
    {
        $this->assertStringContainsString('30 · page 1/3', $this->screen());
        $this->press('n');
        $this->assertStringContainsString('item-14', $this->screen());
        $this->press('/');
        $this->type('item-30');
        $this->press('enter');
        $this->assertStringContainsString('Items · 1 ', $this->screen());
        $this->press('esc');
        $this->assertStringContainsString('page 1/3', $this->screen());
    }

    public function testMovingPastTheLastRowOpensTheNextPage(): void
    {
        for ($i = 0; $i < 13; ++$i) {
            $this->press('down');
        }
        $this->assertStringContainsString('page 2/3', $this->screen());
        $this->press('up');
        $this->press('enter');
        $this->press('enter');
        $this->assertSame(['item-13'], $this->saved);
    }

    public function testRejectedFormStaysOpenAndCanBeCorrected(): void
    {
        $this->press('enter');
        $this->press('ctrl+u');
        $this->press('enter');
        $this->assertStringContainsString('Name is required', $this->screen());
        $this->assertSame([], $this->saved);

        // q and d are text inside a form, not commands.
        $this->type('qd');
        $this->press('left');
        $this->type('é');
        $this->press('enter');
        $this->assertSame(['qéd'], $this->saved);
        $this->assertTrue($this->tui->isRunning());
        $this->assertStringContainsString('✓ Renamed', $this->screen());
    }

    public function testDeleteNeedsTheExactName(): void
    {
        $this->press('d');
        $this->type('item');
        $this->press('enter');
        $this->assertSame([], $this->saved);
        $this->type('-1');
        $this->press('enter');
        $this->assertSame(['deleted item-1'], $this->saved);
    }

    public function testLogStartsAtTheNewestLineAndStripsEscapes(): void
    {
        $this->tui->open(new LogModal('Log', [...array_map(static fn (int $i): string => "line $i.", range(1, 50)), "\x1b[32mlast\x1b[0m"]));
        $this->tui->draw();
        $this->assertStringContainsString('│ last ', $this->screen());
        $this->press('home');
        $this->assertStringContainsString('line 1.', $this->screen());
        $this->press('esc');
        $this->assertStringContainsString('page 1/3', $this->screen());
    }

    public function testSmallTerminalAndQuit(): void
    {
        $this->backend->setDimensions(40, 10);
        $this->tui->draw();
        $this->assertStringContainsString('too small', $this->screen());
        $this->press('q');
        $this->assertFalse($this->tui->isRunning());
    }

    private function press(string $name): void
    {
        $this->tui->handle(mb_strlen($name) === 1 ? Key::char($name) : Key::named($name));
        if ($this->tui->isRunning()) {
            $this->tui->draw();
        }
    }

    private function type(string $text): void
    {
        foreach (mb_str_split($text) as $char) {
            $this->press($char);
        }
    }

    private function screen(): string
    {
        return $this->backend->toString();
    }
}
