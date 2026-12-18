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

require_once __DIR__ . '/FakeScheduleStepGateway.php';

use PHPUnit\Framework\TestCase;
use App\Helpers\UserIgnoredFiles;
use App\Services\Server\Schedules\ScheduleProgram;
use App\Services\Server\ScheduleChain\ScheduleRunContext;
use App\Services\Server\ScheduleChain\ScheduleStepDeferred;

final class ScheduleProgramTest extends TestCase
{
    private FakeScheduleStepGateway $gw;
    private ScheduleProgram $program;
    /** @var list<array<string, mixed>> classic tasks that ran */
    private array $classic = [];
    private int $nextId = 1;

    protected function setUp(): void
    {
        $this->gw = new FakeScheduleStepGateway();
        $this->program = new ScheduleProgram($this->gw, 40, 2);
        $this->classic = [];
        $this->nextId = 1;
    }

    public function testSetVariableModesAndInterpolation(): void
    {
        $ctx = new ScheduleRunContext();
        $this->step('set_variable', ['name' => 'greeting', 'value' => 'hello {{server_name}}'], $ctx);
        $this->assertSame('hello Alpha', $ctx->vars['greeting']);

        $this->step('set_variable', ['name' => 'greeting', 'mode' => 'append', 'value' => '!'], $ctx);
        $this->assertSame('hello Alpha!', $ctx->vars['greeting']);

        $this->step('set_variable', ['name' => 'count', 'mode' => 'increment'], $ctx);
        $this->step('set_variable', ['name' => 'count', 'mode' => 'increment', 'value' => '4'], $ctx);
        $this->step('set_variable', ['name' => 'count', 'mode' => 'decrement', 'value' => '2'], $ctx);
        $this->assertSame('3', $ctx->vars['count']);

        $this->step('set_variable', ['name' => 'version', 'mode' => 'regex_extract', 'value' => 'Paper 1.21.4 build 77', 'pattern' => 'build (\\d+)', 'group' => 1], $ctx);
        $this->assertSame('77', $ctx->vars['version']);

        $entry = $this->step('set_variable', ['name' => 'out', 'value' => '{{greeting}} x{{count}} {{missing}}'], $ctx);
        $this->assertSame('hello Alpha! x3 ', $ctx->vars['out']);
        $this->assertSame('success', $entry['status']);
        $this->assertSame('success', $ctx->vars['last_result']);
    }

    public function testIfElseIfElseTakesExactlyOneBranch(): void
    {
        foreach ([['5', 'low'], ['50', 'mid'], ['95', 'high']] as [$value, $expected]) {
            $ctx = new ScheduleRunContext();
            $ctx->setVar('load', $value);
            $ran = [];
            $steps = [
                ['if', ['conditions' => ['match' => 'all', 'rules' => [['subject' => 'variable', 'variable' => 'load', 'operator' => 'gte', 'value' => '90']]]]],
                ['command', 'say high'],
                ['else_if', ['conditions' => ['match' => 'all', 'rules' => [['subject' => 'variable', 'variable' => 'load', 'operator' => 'gte', 'value' => '20']]]]],
                ['command', 'say mid'],
                ['else', []],
                ['command', 'say low'],
                ['end_if', []],
                ['command', 'say always'],
            ];
            foreach ($steps as [$action, $payload]) {
                $entry = $this->step($action, $payload, $ctx);
                if ($action === 'command' && $entry['status'] === 'success') {
                    $ran[] = $payload;
                }
            }
            $this->assertSame(['say ' . $expected, 'say always'], $ran, 'load ' . $value);
            $this->assertSame([], $ctx->stack, 'the block is closed');
        }
    }

    public function testNestedIfInsideSkippedBranchStaysSkipped(): void
    {
        $ctx = new ScheduleRunContext();
        $false = ['conditions' => ['match' => 'all', 'rules' => [['subject' => 'state', 'operator' => 'eq', 'value' => 'offline']]]];
        $true = ['conditions' => ['match' => 'all', 'rules' => [['subject' => 'state', 'operator' => 'eq', 'value' => 'running']]]];
        $this->assertSame('not_taken', $this->step('if', $false, $ctx)['branch']);
        $inner = $this->step('if', $true, $ctx);
        $this->assertSame('skipped', $inner['branch'], 'inner conditions are not evaluated in a skipped branch');
        $this->assertSame('skipped', $this->step('command', 'say no', $ctx)['status']);
        $this->assertSame('skipped', $this->step('else', [], $ctx)['status']);
        $this->assertSame('skipped', $this->step('command', 'say still no', $ctx)['status']);
        $this->step('end_if', [], $ctx);
        $this->assertSame('taken', $this->step('else', [], $ctx)['branch']);
        $this->assertSame('success', $this->step('command', 'say yes', $ctx)['status']);
        $this->step('end_if', [], $ctx);
        $this->assertSame(['say yes'], array_column($this->classic, 'payload'));
        $this->assertTrue(ScheduleProgram::skips(['action' => 'command'], self::inactive()));
        $this->assertFalse(ScheduleProgram::skips(['action' => 'end_if'], self::inactive()));
    }

    public function testResourcePercentageConditions(): void
    {
        $this->gw->cpu = 92.5;
        $this->gw->memory = 40.0;
        $ctx = new ScheduleRunContext();
        $any = ['conditions' => ['match' => 'any', 'rules' => [
            ['subject' => 'memory_percent', 'operator' => 'gt', 'value' => '80'],
            ['subject' => 'cpu_percent', 'operator' => 'gte', 'value' => '90'],
        ]]];
        $entry = $this->step('if', $any, $ctx);
        $this->assertSame('taken', $entry['branch']);
        $this->assertSame(1, $this->gw->resourceCalls, 'resources are read once per condition group');
        $this->step('end_if', [], $ctx);

        $all = ['conditions' => ['match' => 'all', 'rules' => [
            ['subject' => 'cpu_percent', 'operator' => 'gte', 'value' => '90'],
            ['subject' => 'disk_percent', 'operator' => 'lt', 'value' => '10'],
        ]]];
        $this->assertSame('not_taken', $this->step('if', $all, $ctx)['branch']);
        $this->step('end_if', [], $ctx);

        $this->gw->disk = null;
        $unknown = ['conditions' => ['match' => 'all', 'rules' => [['subject' => 'disk_percent', 'operator' => 'lt', 'value' => '99']]]];
        $this->assertSame('not_taken', $this->step('if', $unknown, $ctx)['branch'], 'an unknown metric never matches');
    }

    public function testRegexAndStringConditions(): void
    {
        $ctx = new ScheduleRunContext();
        $ctx->setVar('motd', 'Welcome to Alpha SMP');
        $rule = static fn (string $op, string $value, bool $ci = false): array => ['conditions' => ['match' => 'all', 'rules' => [array_filter(['subject' => 'variable', 'variable' => 'motd', 'operator' => $op, 'value' => $value, 'case_insensitive' => $ci])]]];
        $check = function (array $payload) use ($ctx): string {
            $branch = (string) $this->step('if', $payload, $ctx)['branch'];
            $this->step('end_if', [], $ctx);

            return $branch;
        };
        $this->assertSame('taken', $check($rule('matches', '^Welcome .* SMP$')));
        $this->assertSame('not_taken', $check($rule('matches', '^welcome')));
        $this->assertSame('taken', $check($rule('matches', '^welcome', true)));
        $this->assertSame('taken', $check($rule('not_matches', 'creative')));
        $this->assertSame('taken', $check($rule('contains', 'Alpha')));
        $this->assertSame('taken', $check($rule('not_contains', 'Beta')));
        $this->assertSame('taken', $check($rule('not_empty', '')));
        $this->assertSame('taken', $check($rule('eq', 'Welcome to {{server_name}} SMP')), 'values are interpolated');
    }

    public function testWaitForStateSucceedsWhenStateIsReached(): void
    {
        $this->gw->states = ['starting', 'starting', 'running'];
        $ctx = new ScheduleRunContext();
        $entry = $this->step('wait_for_state', ['state' => 'running', 'timeout' => 30], $ctx);
        $this->assertSame('success', $entry['status']);
        $this->assertSame('false', $ctx->vars['wait_timed_out']);
        $this->assertSame('running', $ctx->vars['last_state']);
        $this->assertNull($ctx->pending);
    }

    public function testWaitForStateTimeoutFailsOrContinues(): void
    {
        $this->gw->states = ['stopping'];
        $ctx = new ScheduleRunContext();
        $entry = $this->step('wait_for_state', ['state' => 'offline', 'timeout' => 10, 'on_timeout' => 'fail'], $ctx);
        $this->assertSame('failed', $entry['status']);
        $this->assertStringContainsString('Timed out', $entry['message']);
        $this->assertSame('true', $ctx->vars['wait_timed_out']);

        $entry = $this->step('wait_for_state', ['state' => 'offline', 'timeout' => 10, 'on_timeout' => 'continue'], $ctx);
        $this->assertSame('success', $entry['status']);
        $this->assertSame('true', $ctx->vars['wait_timed_out']);
    }

    public function testLongWaitIsDeferredToTheNextTickAndKeepsItsDeadline(): void
    {
        $this->gw->states = ['offline'];
        $ctx = new ScheduleRunContext();
        $task = $this->task('wait_for_state', ['state' => 'running', 'timeout' => 300]);
        $start = $this->gw->clock;
        try {
            $this->program->run($task, $ctx, fn () => null);
            $this->fail('expected the step to be deferred');
        } catch (ScheduleStepDeferred $deferred) {
            $this->assertGreaterThan($this->gw->clock - 1, $deferred->retryAt);
        }
        $this->assertSame($start + 300, $ctx->pending['deadline']);
        $this->assertLessThanOrEqual($start + 45, $this->gw->clock, 'one tick only blocks for its time slice');

        // Next tick: the server is up.
        $restored = ScheduleRunContext::fromJson($ctx->toJson());
        $this->gw->states = ['running'];
        $entry = $this->program->run($task, $restored, fn () => null);
        $this->assertSame('success', $entry['status']);
        $this->assertNull($restored->pending);
    }

    public function testWaitForConsoleLineCapturesRegexGroups(): void
    {
        $this->gw->consoleBuffers = [
            ['[10:00:00] Starting server', '[10:00:01] Loading world'],
            ['[10:00:00] Starting server', '[10:00:01] Loading world', "\x1b[32m[10:00:05] Done (4.25s)! For help, type \"help\"\x1b[0m"],
        ];
        $ctx = new ScheduleRunContext();
        $entry = $this->step('wait_for_console_line', ['mode' => 'regex', 'pattern' => 'Done \\((?<boot>[0-9.]+)s\\)', 'timeout' => 30], $ctx);
        $this->assertSame('success', $entry['status'], $entry['message']);
        $this->assertSame('Done (4.25s)', $ctx->vars['match']);
        $this->assertSame('4.25', $ctx->vars['match_1']);
        $this->assertSame('4.25', $ctx->vars['boot']);
        $this->assertStringStartsWith('[10:00:05] Done', $ctx->vars['console_line'], 'colour codes are removed');
    }

    public function testWaitForConsoleLineIgnoresOldLinesUnlessAsked(): void
    {
        $this->gw->consoleBuffers = [['Server stopped']];
        $ctx = new ScheduleRunContext();
        $entry = $this->step('wait_for_console_line', ['pattern' => 'stopped', 'timeout' => 6, 'on_timeout' => 'continue'], $ctx);
        $this->assertSame('success', $entry['status']);
        $this->assertSame('true', $ctx->vars['wait_timed_out'], 'a line that was already there does not count');

        $entry = $this->step('wait_for_console_line', ['pattern' => 'STOPPED', 'case_insensitive' => true, 'include_recent' => true, 'timeout' => 6], $ctx);
        $this->assertSame('success', $entry['status']);
        $this->assertSame('false', $ctx->vars['wait_timed_out']);
    }

    public function testNewLinesOverlap(): void
    {
        $this->assertSame(['c', 'd'], ScheduleProgram::newLines(['a', 'b'], ['a', 'b', 'c', 'd']));
        $this->assertSame(['d'], ScheduleProgram::newLines(['a', 'b', 'c'], ['b', 'c', 'd']), 'the buffer rolled over');
        $this->assertSame(['x', 'x'], ScheduleProgram::newLines(['a', 'x'], ['a', 'x', 'x', 'x']));
        $this->assertSame([], ScheduleProgram::newLines(['a'], ['a']));
    }

    public function testHttpRequestStoresStatusAndBody(): void
    {
        $ctx = new ScheduleRunContext();
        $ctx->setVar('players', '12');
        $this->gw->httpResponse = ['status' => 201, 'body' => '{"id":5}'];
        $entry = $this->step('http_request', [
            'method' => 'POST',
            'url' => 'https://example.com/hook/{{server_uuid}}',
            'headers' => [['name' => 'X-Token', 'value' => 'abc-{{players}}']],
            'body_type' => 'json',
            'body' => '{"players": {{players}}}',
            'timeout' => 5,
        ], $ctx);
        $this->assertSame('success', $entry['status'], $entry['message']);
        $call = $this->gw->calls[0];
        $this->assertSame(['http', 'POST', 'https://example.com/hook/uuid-1'], array_slice($call, 0, 3));
        $this->assertContains(['name' => 'X-Token', 'value' => 'abc-12'], $call[3]);
        $this->assertContains(['name' => 'Content-Type', 'value' => 'application/json'], $call[3]);
        $this->assertSame('{"players": 12}', $call[4]);
        $this->assertSame(5, $call[5]);
        $this->assertSame('201', $ctx->vars['http_status']);
        $this->assertSame('201', $ctx->vars['last_status']);
        $this->assertSame('true', $ctx->vars['http_ok']);
        $this->assertSame('{"id":5}', $ctx->vars['http_body']);
    }

    public function testHttpErrorStatusFailsUnlessDisabled(): void
    {
        $this->gw->httpResponse = ['status' => 503, 'body' => 'down'];
        $ctx = new ScheduleRunContext();
        $this->assertSame('failed', $this->step('http_request', ['url' => 'https://example.com'], $ctx)['status']);
        $this->assertSame('503', $ctx->vars['http_status']);
        $this->assertSame('failed', $ctx->vars['last_result']);
        $this->assertSame('success', $this->step('http_request', ['url' => 'https://example.com', 'fail_on_error' => false], $ctx)['status']);
        $this->assertSame('false', $ctx->vars['http_ok']);
    }

    public function testInvalidJsonBodyAfterInterpolationFails(): void
    {
        $ctx = new ScheduleRunContext();
        $ctx->setVar('broken', '"oops');
        $entry = $this->step('http_request', ['method' => 'POST', 'url' => 'https://example.com', 'body_type' => 'json', 'body' => '{"a": {{broken}}}'], $ctx);
        $this->assertSame('failed', $entry['status']);
        $this->assertSame([], $this->gw->calls, 'nothing is sent');
    }

    public function testFileSteps(): void
    {
        $ctx = new ScheduleRunContext();
        $ctx->setVar('motd', 'Hello');
        $this->assertSame('success', $this->step('file_write', ['path' => 'config/motd.txt', 'content' => '{{motd}} from {{server_name}}'], $ctx)['status']);
        $this->assertSame('Hello from Alpha', $this->gw->files['/config/motd.txt']);
        $this->step('file_write', ['path' => '/config/motd.txt', 'content' => "\nline 2", 'mode' => 'append'], $ctx);
        $this->assertSame("Hello from Alpha\nline 2", $this->gw->files['/config/motd.txt']);

        $this->step('file_copy', ['source' => '/config/motd.txt', 'destination' => '/backup', 'name' => 'motd-{{date}}.txt'], $ctx);
        $this->assertSame(['copy', '/config/motd.txt', '/backup', 'motd-2027-01-15.txt', false], $this->gw->calls[count($this->gw->calls) - 1]);

        $this->gw->files['/server.properties'] = "pvp=true\nmax-players=20\n";
        $entry = $this->step('file_patch', ['path' => '/server.properties', 'search' => 'pvp=true', 'replace' => 'pvp=false'], $ctx);
        $this->assertSame('success', $entry['status']);
        $this->assertSame("pvp=false\nmax-players=20\n", $this->gw->files['/server.properties']);
        $this->step('file_patch', ['path' => '/server.properties', 'mode' => 'regex', 'search' => 'max-players=\\d+', 'replace' => 'max-players=50'], $ctx);
        $this->assertStringContainsString('max-players=50', $this->gw->files['/server.properties']);
        $this->assertSame('1', $ctx->vars['patch_replacements']);
        $this->assertSame('success', $this->step('file_patch', ['path' => '/server.properties', 'search' => 'nope', 'replace' => 'x'], $ctx)['status']);
        $this->assertSame('failed', $this->step('file_patch', ['path' => '/server.properties', 'search' => 'nope', 'replace' => 'x', 'fail_if_unchanged' => true], $ctx)['status']);
        $this->assertSame('failed', $this->step('file_patch', ['path' => '/missing.txt', 'search' => 'a', 'replace' => 'b'], $ctx)['status']);

        $this->step('file_compress', ['root' => '/world', 'files' => ['region', '/level.dat'], 'name' => 'world-{{date}}', 'extension' => 'zip'], $ctx);
        $this->assertSame(['compress', '/world', ['region', 'level.dat'], 'world-2027-01-15', 'zip'], $this->gw->calls[count($this->gw->calls) - 1]);
        $this->assertSame('world-2027-01-15.zip', $ctx->vars['archive_name']);

        $this->step('file_delete', ['paths' => ['/logs/a.log', '/logs/b.log', '/crash.txt']], $ctx);
        $deletes = array_values(array_filter($this->gw->calls, static fn (array $c): bool => $c[0] === 'delete'));
        $this->assertSame([['delete', '/logs', ['a.log', 'b.log'], true], ['delete', '/', ['crash.txt'], true]], $deletes);

        $this->step('file_pull', ['url' => 'https://example.com/plugin.jar', 'directory' => '/plugins', 'file_name' => 'plugin.jar'], $ctx);
        $this->assertSame(['pull', 'https://example.com/plugin.jar', '/plugins', 'plugin.jar'], $this->gw->calls[count($this->gw->calls) - 1]);
    }

    public function testFileStepsRefuseTraversalAfterInterpolation(): void
    {
        $ctx = new ScheduleRunContext();
        $ctx->setVar('dir', '../../etc');
        $entry = $this->step('file_write', ['path' => '{{dir}}/passwd', 'content' => 'x'], $ctx);
        $this->assertSame('failed', $entry['status']);
        $this->assertSame([], $this->gw->files);
        $this->assertSame('failed', $this->step('file_delete', ['paths' => ['{{nothing}}/']], $ctx)['status'], 'deleting the root is refused');
    }

    public function testFileStepsRespectTheCreatorsHiddenFiles(): void
    {
        $seen = [];
        $program = new ScheduleProgram($this->gw, 40, 2, static function (array $task) use (&$seen): UserIgnoredFiles {
            $seen[] = $task['created_by'] ?? null;

            return new UserIgnoredFiles(['/secrets', '*.env']);
        });
        $run = fn (string $action, array $payload): array => $program->run(
            $this->task($action, $payload) + ['created_by' => 7],
            new ScheduleRunContext(),
            static function (): void {
            },
            $this->builtins()
        );
        $this->gw->files['/secrets/key.txt'] = 'top secret';
        $this->gw->files['/config/app.env'] = 'TOKEN=1';

        $denied = [
            ['file_copy', ['source' => '/secrets/key.txt', 'destination' => '/public']],
            ['file_copy', ['source' => '/', 'destination' => '/public', 'name' => 'all']],
            ['file_copy', ['source' => '/motd.txt', 'destination' => '/secrets']],
            ['file_write', ['path' => '/config/app.env', 'content' => 'x']],
            ['file_patch', ['path' => '/secrets/key.txt', 'search' => 'top', 'replace' => 'no']],
            ['file_delete', ['paths' => ['/secrets']]],
            ['file_compress', ['root' => '/', 'files' => ['config'], 'name' => 'c', 'extension' => 'zip']],
            ['file_pull', ['url' => 'https://example.com/x', 'directory' => '/secrets', 'file_name' => 'x']],
            ['file_pull', ['url' => 'https://example.com/x.env', 'directory' => '/', 'file_name' => '']],
        ];
        foreach ($denied as [$action, $payload]) {
            $this->assertSame('failed', $run($action, $payload)['status'], $action . ' ' . json_encode($payload));
        }
        $this->assertSame([], $this->gw->calls, 'no hidden path reached the daemon');
        $this->assertSame('top secret', $this->gw->files['/secrets/key.txt']);
        $this->assertSame([7], array_values(array_unique($seen)));

        $this->assertSame('success', $run('file_write', ['path' => '/motd.txt', 'content' => 'hi'])['status']);
        $this->assertSame('success', $run('file_delete', ['paths' => ['/logs/a.log']])['status']);
        $this->assertSame('success', $run('file_pull', ['url' => 'https://example.com/p.jar', 'directory' => '/plugins', 'file_name' => 'p.jar'])['status']);
    }

    public function testUpdateStartupVariable(): void
    {
        $ctx = new ScheduleRunContext();
        $ctx->setVar('jar', 'paper-1.21.4.jar');
        $this->assertSame('success', $this->step('update_startup_variable', ['variable' => 'SERVER_JARFILE', 'value' => '{{jar}}'], $ctx)['status']);
        $this->assertSame(['SERVER_JARFILE' => 'paper-1.21.4.jar'], $this->gw->startup);
        $this->gw->failWith = 'Startup variable is not editable: SERVER_JARFILE';
        $entry = $this->step('update_startup_variable', ['variable' => 'SERVER_JARFILE', 'value' => 'x'], $ctx);
        $this->assertSame('failed', $entry['status']);
        $this->assertSame('Startup variable is not editable: SERVER_JARFILE', $ctx->vars['last_error']);
    }

    public function testClassicTasksRunUnchanged(): void
    {
        $ctx = new ScheduleRunContext();
        foreach (['power' => 'restart', 'command' => 'say {{server_name}} {{x}}', 'backup' => '', 'restart' => '', 'kill' => '', 'start' => '', 'stop' => '', 'install' => '', 'update' => '', 'database_backup' => '{"type":"databases"}', 'container_shell' => '{"command":"ls"}'] as $action => $payload) {
            $entry = $this->program->run($this->task($action, $payload), $ctx, function (array $task): void {
                $this->classic[] = $task;
            }, $this->builtins());
            $this->assertSame('success', $entry['status'], $action);
        }
        $this->assertSame('say {{server_name}} {{x}}', $this->classic[1]['payload'], 'without schedule variables a classic command is sent exactly as typed');

        $ctx->setVar('x', '42');
        $this->program->run($this->task('command', 'say {{server_name}} {{x}}'), $ctx, function (array $task): void {
            $this->classic[] = $task;
        }, $this->builtins());
        $this->assertSame('say {{server_name}} 42', $this->classic[count($this->classic) - 1]['payload'], 'only variables set by steps are filled in');

        $entry = $this->program->run($this->task('restart', ''), $ctx, static function (): void {
            throw new \RuntimeException('Wings API error: offline');
        });
        $this->assertSame('failed', $entry['status']);
        $this->assertSame('Wings API error: offline', $entry['message']);
    }

    public function testContextRoundTripsThroughJson(): void
    {
        $ctx = new ScheduleRunContext();
        $ctx->setVar('a', 'b');
        $ctx->stack[] = ['parent' => true, 'taken' => false, 'active' => false];
        $ctx->runId = 9;
        $copy = ScheduleRunContext::fromJson($ctx->toJson());
        $this->assertSame($ctx->toArray(), $copy->toArray());
        $this->assertFalse($copy->isActive());
        $this->assertSame([], ScheduleRunContext::fromJson('not json')->vars);
    }

    private static function inactive(): ScheduleRunContext
    {
        $ctx = new ScheduleRunContext();
        $ctx->stack[] = ['parent' => true, 'taken' => false, 'active' => false];

        return $ctx;
    }

    /**
     * @return array<string, string>
     */
    private function builtins(): array
    {
        return ScheduleProgram::builtins(['name' => 'Alpha', 'uuid' => 'uuid-1'], ['name' => 'Nightly'], 1_800_000_000);
    }

    /**
     * @param array<mixed>|string $payload
     *
     * @return array<string, mixed>
     */
    private function task(string $action, array | string $payload): array
    {
        return [
            'id' => $this->nextId++,
            'sequence_id' => $this->nextId,
            'action' => $action,
            'payload' => is_array($payload) ? (string) json_encode($payload) : $payload,
            'time_offset' => 0,
            'continue_on_failure' => 0,
        ];
    }

    /**
     * @param array<mixed>|string $payload
     *
     * @return array<string, mixed>
     */
    private function step(string $action, array | string $payload, ScheduleRunContext $ctx): array
    {
        return $this->program->run($this->task($action, $payload), $ctx, function (array $task): void {
            $this->classic[] = $task;
        }, $this->builtins());
    }
}
