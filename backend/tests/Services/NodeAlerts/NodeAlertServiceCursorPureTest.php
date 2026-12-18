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

namespace App\Tests\Services\NodeAlerts;

use PHPUnit\Framework\TestCase;
use App\Services\NodeAlerts\NodeAlertService;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Failed-backup watermark cursor encoding (no DB).
 */
class NodeAlertServiceCursorPureTest extends TestCase
{
    /**
     * @return iterable<string, array{mixed, ?array{0: string, 1: int}}>
     */
    public static function parseCases(): iterable
    {
        yield 'valid' => ['2025-01-02 03:04:05|42', ['2025-01-02 03:04:05', 42]];
        yield 'id only legacy' => ['42', null];
        yield 'empty' => ['', null];
        yield 'null' => [null, null];
        yield 'int' => [99, null];
        yield 'bad date' => ['2025/01/02 03:04:05|1', null];
        yield 'missing pipe' => ['2025-01-02 03:04:05', null];
        yield 'trailing junk' => ['2025-01-02 03:04:05|7x', null];
    }

    /**
     * @param array{0: string, 1: int}|null $expected
     */
    #[DataProvider('parseCases')]
    public function testParseBackupCursor(mixed $raw, ?array $expected): void
    {
        $this->assertSame($expected, NodeAlertService::parseBackupCursor($raw));
    }

    public function testFormatBackupCursorTruncatesAndClamps(): void
    {
        $this->assertSame('2025-06-15 12:00:00|9', NodeAlertService::formatBackupCursor('2025-06-15 12:00:00.123456', 9));
        $this->assertSame('2025-06-15 12:00:00|0', NodeAlertService::formatBackupCursor('2025-06-15 12:00:00', -3));
        $this->assertSame(
            ['2025-06-15 12:00:00', 9],
            NodeAlertService::parseBackupCursor(NodeAlertService::formatBackupCursor('2025-06-15 12:00:00', 9))
        );
    }
}
