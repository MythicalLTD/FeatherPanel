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

namespace App\Tests\Services\Server;

use PHPUnit\Framework\TestCase;
use App\Services\Server\ServerCrashRecorder;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Pure crash detection / reason / decode helpers (Wings log fetch skipped).
 */
class ServerCrashRecorderTest extends TestCase
{
    public function testConstants(): void
    {
        $this->assertSame(50, ServerCrashRecorder::LOG_LINES);
        $this->assertSame(['running', 'starting'], ServerCrashRecorder::ACTIVE_STATES);
    }

    /**
     * @return iterable<string, array{string, string, string, bool}>
     */
    public static function crashCases(): iterable
    {
        yield 'offline from running' => ['running', 'offline', 'running', true];
        yield 'offline from starting' => ['starting', 'offline', 'starting', true];
        yield 'explicit crashed' => ['running', 'crashed', '', true];
        yield 'crashed while starting' => ['starting', 'crashed', 'running', true];
        yield 'already offline' => ['offline', 'offline', 'running', false];
        yield 'stopping first' => ['running', 'stopping', 'running', false];
        yield 'offline without active previous' => ['running', 'offline', 'stopping', false];
        yield 'installing panel state' => ['installing', 'offline', 'running', false];
        yield 'empty previous' => ['running', 'offline', '', false];
    }

    #[DataProvider('crashCases')]
    public function testIsCrash(string $old, string $state, string $previous, bool $expected): void
    {
        $this->assertSame($expected, ServerCrashRecorder::isCrash($old, $state, $previous));
    }

    /**
     * @return iterable<string, array{?int, ?bool, ?string, string}>
     */
    public static function reasonCases(): iterable
    {
        yield 'oom' => [137, true, 'SIGKILL', 'out_of_memory'];
        yield 'signal' => [139, false, 'SIGSEGV', 'signal'];
        yield 'exit code' => [1, false, null, 'exit_code'];
        yield 'unexpected' => [null, null, null, 'unexpected_stop'];
        yield 'oom wins over signal' => [null, true, 'SIGKILL', 'out_of_memory'];
    }

    #[DataProvider('reasonCases')]
    public function testReason(?int $exitCode, ?bool $oom, ?string $signal, string $expected): void
    {
        $this->assertSame($expected, ServerCrashRecorder::reason($exitCode, $oom, $signal));
    }

    public function testDecodeFiltersNonStrings(): void
    {
        $this->assertSame([], ServerCrashRecorder::decode(null));
        $this->assertSame([], ServerCrashRecorder::decode('not-json'));
        $this->assertSame([], ServerCrashRecorder::decode('{"a":1}'));
        $this->assertSame(
            ['line a', 'line b'],
            ServerCrashRecorder::decode(json_encode(['line a', 2, null, 'line b']))
        );
    }
}
