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

use App\Cli\Support\Output;
use App\Cli\Support\Arguments;
use PHPUnit\Framework\TestCase;
use App\Cli\Support\CliException;

class ArgumentsTest extends TestCase
{
    public function testParsesPositionalsValuesAndFlags(): void
    {
        $args = Arguments::parse(['alice', '--reason=a=b', '--role', 'admin', '--json', 'more', 'text'], ['reason', 'role'], ['json']);

        $this->assertSame('alice', $args->positional(0));
        $this->assertSame('more text', $args->rest(1));
        $this->assertSame('a=b', $args->get('reason'));
        $this->assertSame('admin', $args->get('role'));
        $this->assertTrue($args->has('json'));
        $this->assertNull($args->get('missing'));
    }

    public function testDoubleDashEndsOptions(): void
    {
        $this->assertSame('say --all', Arguments::parse(['--', 'say', '--all'], [], [])->rest(0));
    }

    /** @param list<string> $input */
    #[PHPUnit\Framework\Attributes\DataProvider('invalidInput')]
    public function testRejectsInvalidInput(array $input): void
    {
        $this->expectException(CliException::class);
        Arguments::parse($input, ['limit'], ['yes'])->int('limit', 1, 1, 10);
    }

    /** @return array<string, array{list<string>}> */
    public static function invalidInput(): array
    {
        return [
            'typo in an option' => [['--yess']],
            'value missing' => [['--limit']],
            'option instead of a value' => [['--limit', '--yes']],
            'flag with a value' => [['--yes=no']],
            'not a number' => [['--limit=1x']],
            'out of range' => [['--limit=11']],
        ];
    }

    public function testCleanRemovesTerminalControlCharacters(): void
    {
        $this->assertSame('a [31mb c', Output::clean("a\x1b[31mb\nc"));
    }
}
