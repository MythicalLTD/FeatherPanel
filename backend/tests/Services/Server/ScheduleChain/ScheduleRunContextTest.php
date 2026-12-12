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

namespace App\Tests\Services\Server\ScheduleChain;

use PHPUnit\Framework\TestCase;
use App\Services\Server\ScheduleChain\ScheduleRunContext;

/**
 * Pure tests for ScheduleRunContext state helpers and JSON round-trip.
 */
class ScheduleRunContextTest extends TestCase
{
    public function testIsActiveWhenStackEmpty(): void
    {
        $ctx = new ScheduleRunContext();
        $this->assertTrue($ctx->isActive());
    }

    public function testIsActiveFollowsInnermostFrame(): void
    {
        $ctx = new ScheduleRunContext();
        $ctx->stack = [
            ['parent' => true, 'taken' => true, 'active' => true],
            ['parent' => true, 'taken' => false, 'active' => false],
        ];
        $this->assertFalse($ctx->isActive());

        $ctx->stack[1]['active'] = true;
        $this->assertTrue($ctx->isActive());
    }

    public function testSetVarStringifiesScalarsAndBools(): void
    {
        $ctx = new ScheduleRunContext();
        $ctx->setVar('a', 'hello');
        $ctx->setVar('b', 42);
        $ctx->setVar('c', true);
        $ctx->setVar('d', false);
        $ctx->setVar('e', null);
        $ctx->setVar('f', ['x' => 1]);

        $this->assertSame('hello', $ctx->vars['a']);
        $this->assertSame('42', $ctx->vars['b']);
        $this->assertSame('true', $ctx->vars['c']);
        $this->assertSame('false', $ctx->vars['d']);
        $this->assertSame('', $ctx->vars['e']);
        $this->assertSame('{"x":1}', $ctx->vars['f']);
    }

    public function testSetVarTruncatesLongValues(): void
    {
        $ctx = new ScheduleRunContext();
        $ctx->setVar('long', str_repeat('x', ScheduleRunContext::MAX_VALUE_LENGTH + 50));
        $this->assertSame(ScheduleRunContext::MAX_VALUE_LENGTH, mb_strlen($ctx->vars['long']));
    }

    public function testSetVarRespectsMaxVariablesForNewKeys(): void
    {
        $ctx = new ScheduleRunContext();
        for ($i = 0; $i < ScheduleRunContext::MAX_VARIABLES; ++$i) {
            $ctx->setVar('v' . $i, (string) $i);
        }
        $this->assertCount(ScheduleRunContext::MAX_VARIABLES, $ctx->vars);

        $ctx->setVar('overflow', 'nope');
        $this->assertArrayNotHasKey('overflow', $ctx->vars);

        // Existing keys may still be updated.
        $ctx->setVar('v0', 'updated');
        $this->assertSame('updated', $ctx->vars['v0']);
    }

    public function testToArrayAndToJson(): void
    {
        $ctx = new ScheduleRunContext();
        $ctx->setVar('k', 'v');
        $ctx->stack = [['parent' => true, 'taken' => true, 'active' => true]];
        $ctx->runId = 99;
        $ctx->pending = ['step' => 3];

        $this->assertSame(
            [
                'vars' => ['k' => 'v'],
                'stack' => [['parent' => true, 'taken' => true, 'active' => true]],
                'run_id' => 99,
                'pending' => ['step' => 3],
            ],
            $ctx->toArray()
        );

        $decoded = json_decode($ctx->toJson(), true);
        $this->assertSame($ctx->toArray(), $decoded);
    }

    public function testFromJsonEmptyOrInvalidReturnsFreshContext(): void
    {
        $this->assertSame([], ScheduleRunContext::fromJson(null)->vars);
        $this->assertSame([], ScheduleRunContext::fromJson('')->vars);
        $this->assertSame([], ScheduleRunContext::fromJson('not-json')->vars);
        $this->assertSame([], ScheduleRunContext::fromJson('[]')->vars);
    }

    public function testFromJsonRoundTrip(): void
    {
        $raw = json_encode([
            'vars' => ['name' => 'alpha', 7 => 'ignored-int-key', 'bad' => ['nested']],
            'stack' => [
                ['parent' => 1, 'taken' => 0, 'active' => 1],
                'skip-me',
            ],
            'run_id' => '42',
            'pending' => ['kind' => 'wait_for_state'],
        ]);

        $ctx = ScheduleRunContext::fromJson($raw);

        $this->assertSame(['name' => 'alpha'], $ctx->vars);
        $this->assertSame(
            [['parent' => true, 'taken' => false, 'active' => true]],
            $ctx->stack
        );
        $this->assertSame(42, $ctx->runId);
        $this->assertSame(['kind' => 'wait_for_state'], $ctx->pending);
    }

    public function testFromJsonCapsStackDepth(): void
    {
        $frames = array_fill(0, ScheduleRunContext::MAX_DEPTH + 10, [
            'parent' => true,
            'taken' => false,
            'active' => true,
        ]);
        $ctx = ScheduleRunContext::fromJson(json_encode(['stack' => $frames]));
        $this->assertCount(ScheduleRunContext::MAX_DEPTH, $ctx->stack);
    }
}
