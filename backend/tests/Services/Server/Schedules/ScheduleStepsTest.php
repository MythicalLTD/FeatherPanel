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

namespace Tests\Services\Server\Schedules;

use App\Chat\Task;
use App\SubuserPermissions;
use PHPUnit\Framework\TestCase;
use App\Helpers\ScheduleTaskPermissions;
use App\Services\Server\Schedules\ScheduleSteps;
use App\Services\Server\Schedules\ScheduleConditions;
use App\Services\Server\Schedules\ScheduleInterpolator;

final class ScheduleStepsTest extends TestCase
{
    public function testEveryClassicAndProgrammableActionIsValid(): void
    {
        foreach (['power', 'backup', 'command', 'restart', 'kill', 'install', 'update', 'start', 'stop', 'database_backup', 'container_shell'] as $legacy) {
            $this->assertTrue(Task::validateAction($legacy), $legacy);
            $this->assertFalse(ScheduleSteps::isProgrammable($legacy), $legacy . ' keeps its classic payload');
        }
        foreach (ScheduleSteps::PROGRAMMABLE as $action) {
            $this->assertTrue(Task::validateAction($action), $action);
        }
        $this->assertFalse(Task::validateAction('rm_rf'));
    }

    public function testClassicPermissionsAreUnchangedAndStepsAskForTheirOwn(): void
    {
        $this->assertSame([SubuserPermissions::CONTROL_RESTART], ScheduleTaskPermissions::required('power', 'restart'));
        $this->assertSame([SubuserPermissions::CONTROL_CONSOLE], ScheduleTaskPermissions::required('command', 'say hi'));
        $this->assertSame([SubuserPermissions::BACKUP_CREATE], ScheduleTaskPermissions::required('backup'));
        $this->assertSame([SubuserPermissions::SETTINGS_REINSTALL], ScheduleTaskPermissions::required('install'));
        $this->assertSame([], ScheduleTaskPermissions::required('set_variable'));
        $this->assertSame([], ScheduleTaskPermissions::required('if'));
        $this->assertSame([SubuserPermissions::CONTROL_CONSOLE], ScheduleTaskPermissions::required('wait_for_console_line'));
        $this->assertSame([SubuserPermissions::FILE_CREATE, SubuserPermissions::FILE_UPDATE], ScheduleTaskPermissions::required('file_write'));
        $this->assertSame([SubuserPermissions::FILE_DELETE], ScheduleTaskPermissions::required('file_delete'));
        $this->assertSame([SubuserPermissions::FILE_ARCHIVE], ScheduleTaskPermissions::required('file_compress'));
        $this->assertSame([SubuserPermissions::STARTUP_UPDATE], ScheduleTaskPermissions::required('update_startup_variable'));
    }

    public function testNormalizeProducesCanonicalJsonWithDefaults(): void
    {
        $this->assertSame('{}', ScheduleSteps::normalize('else', ''));
        $this->assertSame('{}', ScheduleSteps::normalize('end_if', '{}'));
        $wait = json_decode(ScheduleSteps::normalize('wait_for_state', '{"state":"RUNNING"}'), true);
        $this->assertSame(['state' => 'running', 'timeout' => 60, 'on_timeout' => 'fail'], $wait);
        $http = json_decode(ScheduleSteps::normalize('http_request', '{"url":"https://example.com","headers":{"X-A":"1"}}'), true);
        $this->assertSame('GET', $http['method']);
        $this->assertSame([['name' => 'X-A', 'value' => '1']], $http['headers']);
        $this->assertTrue($http['fail_on_error']);
        $delete = json_decode(ScheduleSteps::normalize('file_delete', '{"paths":"/a.log\n\n/b.log"}'), true);
        $this->assertSame(['/a.log', '/b.log'], $delete['paths']);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function invalidPayloads(): array
    {
        return [
            'not json' => ['set_variable', '{nope'],
            'bad variable name' => ['set_variable', '{"name":"1abc","value":"x"}'],
            'reserved variable' => ['set_variable', '{"name":"server_name","value":"x"}'],
            'increment needs number' => ['set_variable', '{"name":"a","mode":"increment","value":"abc"}'],
            'invalid regex extract' => ['set_variable', '{"name":"a","mode":"regex_extract","value":"x","pattern":"(unclosed"}'],
            'if without rules' => ['if', '{"conditions":{"match":"all","rules":[]}}'],
            'bad operator' => ['if', '{"conditions":{"rules":[{"subject":"variable","variable":"a","operator":"like","value":"x"}]}}'],
            'state with gt' => ['else_if', '{"conditions":{"rules":[{"subject":"state","operator":"gt","value":"running"}]}}'],
            'unknown state' => ['if', '{"conditions":{"rules":[{"subject":"state","operator":"eq","value":"sleeping"}]}}'],
            'percent not numeric' => ['if', '{"conditions":{"rules":[{"subject":"cpu_percent","operator":"gt","value":"lots"}]}}'],
            'bad condition regex' => ['if', '{"conditions":{"rules":[{"subject":"variable","variable":"a","operator":"matches","value":"[a-"}]}}'],
            'wait unknown state' => ['wait_for_state', '{"state":"flying"}'],
            'wait timeout too long' => ['wait_for_state', '{"state":"running","timeout":100000}'],
            'console regex invalid' => ['wait_for_console_line', '{"mode":"regex","pattern":"(("}'],
            'console pattern empty' => ['wait_for_console_line', '{"pattern":""}'],
            'http bad method' => ['http_request', '{"method":"TRACE","url":"https://example.com"}'],
            'http bad scheme' => ['http_request', '{"url":"ftp://example.com"}'],
            'http host header' => ['http_request', '{"url":"https://example.com","headers":[{"name":"Host","value":"internal"}]}'],
            'http header newline' => ['http_request', '{"url":"https://example.com","headers":[{"name":"X-A","value":"a\r\nb: c"}]}'],
            'http invalid json body' => ['http_request', '{"method":"POST","url":"https://example.com","body_type":"json","body":"{bad"}'],
            'http timeout' => ['http_request', '{"url":"https://example.com","timeout":99}'],
            'write traversal' => ['file_write', '{"path":"../etc/passwd","content":"x"}'],
            'write no path' => ['file_write', '{"content":"x"}'],
            'delete nothing' => ['file_delete', '{"paths":[]}'],
            'compress bad extension' => ['file_compress', '{"files":["a"],"extension":"rar"}'],
            'pull bad url' => ['file_pull', '{"url":"file:///etc/passwd"}'],
            'patch bad regex' => ['file_patch', '{"path":"/a","mode":"regex","search":"(","replace":""}'],
            'startup bad name' => ['update_startup_variable', '{"variable":"rm -rf","value":"x"}'],
            'unknown step' => ['teleport', '{}'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidPayloads')]
    public function testInvalidPayloadsAreRejected(string $action, string $payload): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ScheduleSteps::normalize($action, $payload);
    }

    public function testPlaceholdersSkipValidationThatNeedsTheFinalValue(): void
    {
        $this->assertNotEmpty(ScheduleSteps::normalize('http_request', '{"url":"{{webhook_url}}"}'));
        $this->assertNotEmpty(ScheduleSteps::normalize('file_write', '{"path":"{{dir}}/x.txt","content":""}'));
        $this->assertNotEmpty(ScheduleSteps::normalize('set_variable', '{"name":"n","mode":"increment","value":"{{step}}"}'));
    }

    public function testRunConditionsRejectVariables(): void
    {
        $group = ['match' => 'all', 'rules' => [['subject' => 'cpu_percent', 'operator' => 'lt', 'value' => '50']]];
        $this->assertSame($group, ScheduleConditions::normalize($group, false));
        $this->expectException(\InvalidArgumentException::class);
        ScheduleConditions::normalize(['rules' => [['subject' => 'variable', 'variable' => 'a', 'operator' => 'eq', 'value' => '1']]], false);
    }

    public function testConditionEvaluationAllAndAny(): void
    {
        $resources = static fn (): array => ['state' => 'running', 'cpu_percent' => 75.0, 'memory_percent' => 30.0, 'disk_percent' => null];
        $all = ScheduleConditions::evaluate(['match' => 'all', 'rules' => [
            ['subject' => 'state', 'operator' => 'eq', 'value' => 'running'],
            ['subject' => 'cpu_percent', 'operator' => 'gt', 'value' => '70'],
        ]], [], $resources);
        $this->assertTrue($all['result']);
        $this->assertSame('75', $all['rules'][1]['actual']);

        $any = ScheduleConditions::evaluate(['match' => 'any', 'rules' => [
            ['subject' => 'memory_percent', 'operator' => 'gt', 'value' => '90'],
            ['subject' => 'disk_percent', 'operator' => 'lt', 'value' => '90'],
        ]], [], $resources);
        $this->assertFalse($any['result'], 'an unknown disk usage never matches');

        $failing = ScheduleConditions::evaluate(['match' => 'all', 'rules' => [['subject' => 'state', 'operator' => 'eq', 'value' => 'running']]], [], static function (): array {
            throw new \RuntimeException('daemon down');
        });
        $this->assertFalse($failing['result'], 'an unreachable daemon does not run the branch');
    }

    public function testCompareSemantics(): void
    {
        $this->assertTrue(ScheduleConditions::compare('eq', '10', '10.0'));
        $this->assertFalse(ScheduleConditions::compare('gt', 'abc', '1'), 'numeric operators need numbers');
        $this->assertTrue(ScheduleConditions::compare('eq', 'ABC', 'abc', true));
        $this->assertFalse(ScheduleConditions::compare('matches', 'x', '(bad'));
        $this->assertFalse(ScheduleConditions::compare('not_matches', 'x', '(bad'), 'an invalid pattern is never true');
    }

    public function testInterpolator(): void
    {
        $vars = ['a' => '1', 'b' => 'two'];
        $this->assertSame('1-two-', ScheduleInterpolator::render('{{a}}-{{ b }}-{{c}}', $vars));
        $this->assertSame('1-two-{{c}}', ScheduleInterpolator::render('{{a}}-{{b}}-{{c}}', $vars, true));
        $this->assertSame(['x' => '1', 'y' => ['z' => 'two']], ScheduleInterpolator::renderArray(['x' => '{{a}}', 'y' => ['z' => '{{b}}']], $vars));
        $this->assertSame('{{ not a var }}', ScheduleInterpolator::render('{{ not a var }}', $vars));
    }

    public function testCleanPath(): void
    {
        $this->assertSame('/a/b.txt', ScheduleSteps::cleanPath('a//b.txt'));
        $this->assertSame('/', ScheduleSteps::cleanPath(''));
        $this->assertSame('/logs', ScheduleSteps::cleanPath('\\logs\\'));
        $this->expectException(\RuntimeException::class);
        ScheduleSteps::cleanPath('/a/../../b');
    }
}
