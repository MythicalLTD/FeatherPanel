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
use App\Services\Server\Schedules\ScheduleConditions;

/**
 * Dedicated edges for ScheduleConditions beyond the smoke coverage in ScheduleStepsTest.
 */
class ScheduleConditionsTest extends TestCase
{
    public function testNormalizeRejectsStructuralProblems(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ScheduleConditions::normalize('not-an-object');
    }

    public function testNormalizeRejectsBadMatchAndEmptyRules(): void
    {
        try {
            ScheduleConditions::normalize(['match' => 'xor', 'rules' => [['subject' => 'state', 'operator' => 'eq', 'value' => 'running']]]);
            $this->fail('bad match');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('all or any', $e->getMessage());
        }

        try {
            ScheduleConditions::normalize(['match' => 'all', 'rules' => []]);
            $this->fail('empty rules');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('at least one', $e->getMessage());
        }

        try {
            ScheduleConditions::normalize(['match' => 'all', 'rules' => ['not-a-list' => ['subject' => 'state', 'operator' => 'eq', 'value' => 'running']]]);
            $this->fail('assoc rules');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('at least one', $e->getMessage());
        }
    }

    public function testNormalizeEnforcesMaxRulesAndScalarValue(): void
    {
        $rules = [];
        for ($i = 0; $i < ScheduleConditions::MAX_RULES + 1; ++$i) {
            $rules[] = ['subject' => 'state', 'operator' => 'eq', 'value' => 'running'];
        }
        try {
            ScheduleConditions::normalize(['match' => 'all', 'rules' => $rules]);
            $this->fail('too many rules');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString((string) ScheduleConditions::MAX_RULES, $e->getMessage());
        }

        $this->expectException(\InvalidArgumentException::class);
        ScheduleConditions::normalize(['rules' => [['subject' => 'state', 'operator' => 'eq', 'value' => ['nested']]]]);
    }

    public function testNormalizeValidatesSubjectsOperatorsAndState(): void
    {
        try {
            ScheduleConditions::normalize(['rules' => [['subject' => 'uptime', 'operator' => 'eq', 'value' => '1']]]);
            $this->fail('bad subject');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('Invalid condition subject', $e->getMessage());
        }

        try {
            ScheduleConditions::normalize(['rules' => [['subject' => 'state', 'operator' => 'gt', 'value' => 'running']]]);
            $this->fail('state operator');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('equals and not equals', $e->getMessage());
        }

        try {
            ScheduleConditions::normalize(['rules' => [['subject' => 'state', 'operator' => 'eq', 'value' => 'crashed']]]);
            $this->fail('bad state');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('Invalid server state', $e->getMessage());
        }

        $ok = ScheduleConditions::normalize([
            'match' => 'any',
            'rules' => [
                ['subject' => 'state', 'operator' => 'neq', 'value' => 'OFFLINE', 'case_insensitive' => true],
                ['subject' => 'variable', 'variable' => 'player_count', 'operator' => 'gte', 'value' => ' 10 '],
            ],
        ]);
        $this->assertSame('any', $ok['match']);
        $this->assertSame('offline', $ok['rules'][0]['value']);
        $this->assertTrue($ok['rules'][0]['case_insensitive']);
        $this->assertSame('player_count', $ok['rules'][1]['variable']);
        $this->assertSame('10', $ok['rules'][1]['value']);
    }

    public function testNormalizeResourceAndRegexEdges(): void
    {
        try {
            ScheduleConditions::normalize(['rules' => [['subject' => 'cpu_percent', 'operator' => 'contains', 'value' => '50']]]);
            $this->fail('resource op');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('numeric comparisons', $e->getMessage());
        }

        try {
            ScheduleConditions::normalize(['rules' => [['subject' => 'memory_percent', 'operator' => 'lt', 'value' => '10001']]]);
            $this->fail('resource range');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('percentage', $e->getMessage());
        }

        try {
            ScheduleConditions::normalize(['rules' => [['subject' => 'variable', 'variable' => 'msg', 'operator' => 'matches', 'value' => '']]]);
            $this->fail('empty regex');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('regular expression', $e->getMessage());
        }

        try {
            ScheduleConditions::normalize(['rules' => [['subject' => 'variable', 'variable' => 'msg', 'operator' => 'matches', 'value' => '(unclosed']]]);
            $this->fail('bad regex');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('Invalid regular expression', $e->getMessage());
        }

        // Placeholders defer regex validation until interpolation.
        $deferred = ScheduleConditions::normalize([
            'rules' => [['subject' => 'variable', 'variable' => 'msg', 'operator' => 'matches', 'value' => '{{pattern}}']],
        ]);
        $this->assertSame('{{pattern}}', $deferred['rules'][0]['value']);
    }

    public function testNormalizeRejectsInvalidVariableName(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ScheduleConditions::normalize([
            'rules' => [['subject' => 'variable', 'variable' => '1bad', 'operator' => 'eq', 'value' => 'x']],
        ]);
    }

    public function testEvaluateVariablesAndCachesResourcesOnce(): void
    {
        $calls = 0;
        $resources = static function () use (&$calls): array {
            ++$calls;

            return ['state' => 'Starting', 'cpu_percent' => 12.345, 'memory_percent' => 50.0, 'disk_percent' => 1.0];
        };

        $result = ScheduleConditions::evaluate([
            'match' => 'all',
            'rules' => [
                ['subject' => 'variable', 'variable' => 'greeting', 'operator' => 'contains', 'value' => '{{needle}}'],
                ['subject' => 'state', 'operator' => 'eq', 'value' => 'starting'],
                ['subject' => 'cpu_percent', 'operator' => 'lt', 'value' => '20'],
            ],
        ], ['greeting' => 'hello world', 'needle' => 'world'], $resources);

        $this->assertTrue($result['result']);
        $this->assertSame(1, $calls, 'resources() is cached across rules');
        $this->assertSame('variable:greeting', $result['rules'][0]['subject']);
        $this->assertSame('12.35', $result['rules'][2]['actual']);
        $this->assertSame('', ScheduleConditions::evaluate(
            ['match' => 'all', 'rules' => [['subject' => 'variable', 'variable' => 'missing', 'operator' => 'empty', 'value' => '']]],
            [],
            $resources
        )['rules'][0]['actual']);
    }

    public function testCompareRemainingOperators(): void
    {
        $this->assertTrue(ScheduleConditions::compare('contains', 'abcdef', 'cd'));
        $this->assertFalse(ScheduleConditions::compare('contains', 'abcdef', ''));
        $this->assertTrue(ScheduleConditions::compare('not_contains', 'abcdef', 'zz'));
        $this->assertTrue(ScheduleConditions::compare('not_contains', 'abcdef', ''));
        $this->assertTrue(ScheduleConditions::compare('matches', 'abc123', '^[a-z]+\\d+$'));
        $this->assertTrue(ScheduleConditions::compare('not_matches', 'abc', '^\\d+$'));
        $this->assertTrue(ScheduleConditions::compare('empty', '  ', ''));
        $this->assertTrue(ScheduleConditions::compare('not_empty', 'x', ''));
        $this->assertTrue(ScheduleConditions::compare('gte', '5', '5'));
        $this->assertTrue(ScheduleConditions::compare('lte', '5', '5'));
        $this->assertTrue(ScheduleConditions::compare('neq', 'a', 'b'));
        $this->assertFalse(ScheduleConditions::compare('unknown', 'a', 'a'));
        $this->assertTrue(ScheduleConditions::compare('matches', 'AbC', 'abc', true));
    }

    public function testRegexHelpers(): void
    {
        $this->assertSame('~a\\~b~ui', ScheduleConditions::toPcre('a~b', true));
        $this->assertFalse(ScheduleConditions::isValidRegex(''));
        $this->assertFalse(ScheduleConditions::isValidRegex(str_repeat('a', 1025)));
        $this->assertFalse(ScheduleConditions::isValidRegex('(bad'));
        $this->assertSame(['hello', 'el'], ScheduleConditions::regexMatch('h(el)lo', 'hello'));
        $this->assertNull(ScheduleConditions::regexMatch('nope', 'hello'));
        $this->assertNull(ScheduleConditions::regexMatch('(bad', 'hello'));
    }
}
