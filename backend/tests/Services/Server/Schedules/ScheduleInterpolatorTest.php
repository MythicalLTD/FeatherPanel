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

namespace App\Tests\Services\Server\Schedules;

use PHPUnit\Framework\TestCase;
use App\Services\Server\Schedules\ScheduleInterpolator;

/**
 * Placeholder edges not covered by the brief ScheduleStepsTest smoke cases.
 */
class ScheduleInterpolatorTest extends TestCase
{
    public function testRenderSkipsWhenNoBraces(): void
    {
        $this->assertSame('plain text', ScheduleInterpolator::render('plain text', ['a' => '1']));
    }

    public function testRenderLeavesMalformedPlaceholdersAlone(): void
    {
        $this->assertSame('{{9bad}} {{ spaced name }}', ScheduleInterpolator::render('{{9bad}} {{ spaced name }}', [
            '9bad' => 'no',
            'spaced name' => 'no',
        ]));
    }

    public function testHasPlaceholderDetectsValidNamesOnly(): void
    {
        $this->assertTrue(ScheduleInterpolator::hasPlaceholder('cmd {{name}}'));
        $this->assertTrue(ScheduleInterpolator::hasPlaceholder('{{ _x }}'));
        $this->assertFalse(ScheduleInterpolator::hasPlaceholder('no braces'));
        $this->assertFalse(ScheduleInterpolator::hasPlaceholder('{{1bad}}'));
        $this->assertFalse(ScheduleInterpolator::hasPlaceholder('{{ too many words }}'));
    }

    public function testRenderArrayLeavesNonStringsUntouched(): void
    {
        $out = ScheduleInterpolator::renderArray([
            'cmd' => '{{name}}',
            'n' => 42,
            'flag' => true,
            'nested' => ['path' => '/{{dir}}/x', 'count' => 3],
            'list' => ['{{name}}', 7],
        ], ['name' => 'say', 'dir' => 'logs']);

        $this->assertSame([
            'cmd' => 'say',
            'n' => 42,
            'flag' => true,
            'nested' => ['path' => '/logs/x', 'count' => 3],
            'list' => ['say', 7],
        ], $out);
    }

    public function testKeepUnknownPreservesOnlyMissingKeys(): void
    {
        $this->assertSame(
            'hi {{missing}} world',
            ScheduleInterpolator::render('{{greet}} {{missing}} world', ['greet' => 'hi'], true)
        );
        $this->assertSame(
            'hi  world',
            ScheduleInterpolator::render('{{greet}} {{missing}} world', ['greet' => 'hi'], false)
        );
    }
}
