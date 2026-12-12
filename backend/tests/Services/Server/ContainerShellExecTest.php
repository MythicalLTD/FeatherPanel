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
use App\Services\Server\ContainerShellExec;

/**
 * Pure validation / summarization edges beyond ScheduleContainerShellServiceTest smoke cases.
 */
class ContainerShellExecTest extends TestCase
{
    public function testNormalizeTimeoutRejectsNonNumericShapes(): void
    {
        $this->assertSame(ContainerShellExec::TIMEOUT_DEFAULT, ContainerShellExec::normalizeTimeout(true));
        $this->assertSame(ContainerShellExec::TIMEOUT_DEFAULT, ContainerShellExec::normalizeTimeout(false));
        $this->assertSame(ContainerShellExec::TIMEOUT_DEFAULT, ContainerShellExec::normalizeTimeout([]));
        $this->assertSame(ContainerShellExec::TIMEOUT_DEFAULT, ContainerShellExec::normalizeTimeout((object) ['t' => 10]));
        $this->assertSame(ContainerShellExec::TIMEOUT_DEFAULT, ContainerShellExec::normalizeTimeout(-3));
        $this->assertSame(1, ContainerShellExec::normalizeTimeout(1));
        $this->assertSame(ContainerShellExec::TIMEOUT_MAX, ContainerShellExec::normalizeTimeout(ContainerShellExec::TIMEOUT_MAX));
    }

    public function testTruncateOutputAppendsMarker(): void
    {
        $short = "  hello  \n";
        $this->assertSame('hello', ContainerShellExec::truncateOutput($short));

        $marker = '… [truncated]';
        $long = str_repeat('あ', ContainerShellExec::MAX_OUTPUT_CHARS + 5);
        $out = ContainerShellExec::truncateOutput($long);
        $this->assertStringEndsWith($marker, $out);
        $this->assertSame(ContainerShellExec::MAX_OUTPUT_CHARS, mb_strlen(mb_substr($out, 0, -mb_strlen($marker))));
    }

    public function testSummarizeTimeoutAndErrorDetailPreferStderr(): void
    {
        $timed = ContainerShellExec::summarize([
            'exit_code' => 0,
            'timed_out' => true,
            'duration_ms' => -10,
            'stdout' => 'still running',
            'stderr' => '',
        ], 12);
        $this->assertTrue($timed['timed_out']);
        $this->assertSame(0, $timed['duration_ms']);
        $this->assertSame('Container shell command timed out after 12 seconds', $timed['error']);

        $detail = str_repeat('e', ContainerShellExec::MAX_ERROR_DETAIL_CHARS + 40);
        $failed = ContainerShellExec::summarize([
            'exit_code' => 7,
            'stdout' => 'ignored when stderr present',
            'stderr' => $detail,
            'duration_ms' => 15,
        ], 30);
        $this->assertSame(7, $failed['exit_code']);
        $this->assertSame(15, $failed['duration_ms']);
        $this->assertStringStartsWith('Container shell command exited with code 7: ', $failed['error']);
        $this->assertSame(
            ContainerShellExec::MAX_ERROR_DETAIL_CHARS,
            mb_strlen(substr($failed['error'], strlen('Container shell command exited with code 7: ')))
        );

        $stdoutOnly = ContainerShellExec::summarize(['exit_code' => 1, 'stdout' => 'boom'], 30);
        $this->assertStringContainsString('boom', (string) $stdoutOnly['error']);
    }
}
