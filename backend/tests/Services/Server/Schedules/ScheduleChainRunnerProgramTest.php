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

use App\Chat\ServerSchedule;
use PHPUnit\Framework\TestCase;
use App\Services\Server\Schedules\ScheduleProgram;
use App\Services\Server\ScheduleChain\ScheduleChainStore;
use App\Services\Server\ScheduleChain\ScheduleRunContext;
use App\Services\Server\ScheduleChain\ScheduleChainRunner as Runner;

/**
 * In-memory chain store (same claim rules as ServerSchedule::claimForTick()).
 */
final class ProgramChainStore implements ScheduleChainStore
{
    /** @var array<int, array<string, mixed>> */
    public array $rows = [];

    public function claim(int $scheduleId, int $now, int $leaseUntil, string $token): ?array
    {
        $row = $this->rows[$scheduleId] ?? null;
        if ($row === null || (int) $row['is_active'] !== 1) {
            return null;
        }
        if ($row['chain_locked_until'] !== null && Runner::parse($row['chain_locked_until']) > $now) {
            return null;
        }
        $due = (int) $row['is_processing'] === 0
            ? $row['next_run_at'] !== null && Runner::parse($row['next_run_at']) <= $now
            : $row['chain_next_at'] !== null && Runner::parse($row['chain_next_at']) <= $now;
        if (!$due) {
            return null;
        }
        $this->rows[$scheduleId]['chain_locked_until'] = Runner::format($leaseUntil);
        $this->rows[$scheduleId]['chain_claim'] = $token;

        return $this->rows[$scheduleId];
    }

    public function save(int $scheduleId, string $token, array $fields): bool
    {
        if (!isset($this->rows[$scheduleId]) || $this->rows[$scheduleId]['chain_claim'] !== $token) {
            return false;
        }
        $this->rows[$scheduleId] = array_merge($this->rows[$scheduleId], $fields);

        return true;
    }
}

final class ScheduleChainRunnerProgramTest extends TestCase
{
    private const ID = 3;

    private ProgramChainStore $store;
    private FakeScheduleStepGateway $gw;
    private Runner $runner;
    /** @var list<string> */
    private array $sent = [];
    /** @var list<array<string, mixed>> */
    private array $trace = [];

    protected function setUp(): void
    {
        $this->gw = new FakeScheduleStepGateway();
        $this->store = new ProgramChainStore();
        $this->runner = new Runner($this->store, fn (): int => $this->gw->clock);
        $this->sent = [];
        $this->trace = [];
        $this->store->rows[self::ID] = [
            'id' => self::ID, 'name' => 'Programmable', 'server_id' => 1,
            'cron_minute' => '0', 'cron_hour' => '3', 'cron_day_of_month' => '*', 'cron_month' => '*', 'cron_day_of_week' => '*',
            'is_active' => 1, 'is_processing' => 0, 'only_when_online' => 0, 'last_run_at' => null,
            'next_run_at' => Runner::format($this->gw->clock),
            'chain_next_at' => null, 'chain_done_tasks' => null, 'chain_executed' => 0, 'chain_failed' => 0,
            'chain_locked_until' => null, 'chain_claim' => null, 'chain_state' => null,
        ];
    }

    public function testProgrammableScheduleWithBranchesVariablesAndWait(): void
    {
        $this->gw->states = ['offline'];
        $tasks = [
            self::task(1, 'set_variable', ['name' => 'reason', 'value' => 'nightly']),
            self::task(2, 'if', ['conditions' => ['match' => 'all', 'rules' => [['subject' => 'state', 'operator' => 'eq', 'value' => 'running']]]]),
            self::task(3, 'command', 'say restarting ({{reason}})', 600),
            self::task(4, 'else', []),
            self::task(5, 'power', 'start'),
            self::task(6, 'wait_for_state', ['state' => 'running', 'timeout' => 300]),
            self::task(7, 'end_if', []),
            self::task(8, 'http_request', ['method' => 'POST', 'url' => 'https://example.com/{{reason}}', 'body_type' => 'text', 'body' => 'done']),
        ];

        $first = $this->tick($tasks);
        $this->assertSame(Runner::STATUS_WAITING, $first['status'], 'the wait step defers to the next tick');
        $this->assertSame(['power:start'], $this->sent, 'the skipped command and its 600 s offset are not waited for');
        $row = $this->store->rows[self::ID];
        $state = json_decode((string) $row['chain_state'], true);
        $this->assertSame('nightly', $state['vars']['reason']);
        $this->assertNotNull($state['pending']);
        $this->assertSame('[1,2,3,4,5]', $row['chain_done_tasks'], 'the waiting step is not marked done');

        // The server comes up before the next tick.
        $this->gw->states = ['running'];
        $this->gw->clock = Runner::parse((string) $row['chain_next_at']);
        $second = $this->tick($tasks);
        $this->assertSame(Runner::STATUS_FINISHED, $second['status']);
        $this->assertSame(0, $second['failed']);
        $this->assertSame('https://example.com/nightly', $this->gw->calls[0][2]);
        $this->assertNull($this->store->rows[self::ID]['chain_state'], 'the run state is cleared at the end');
        $this->assertSame(0, $this->store->rows[self::ID]['is_processing']);

        $statuses = array_column($this->trace, 'status', 'task_id');
        $this->assertSame('skipped', $statuses[3]);
        $this->assertSame('success', $statuses[6]);
        $this->assertSame('success', $statuses[8]);
        $this->assertSame('not_taken', $this->trace[1]['branch']);
    }

    public function testFailedStepStopsTheRunUnlessContinueOnFailure(): void
    {
        $this->gw->httpResponse = ['status' => 500, 'body' => ''];
        $tasks = [
            self::task(1, 'http_request', ['url' => 'https://example.com']),
            self::task(2, 'command', 'say after'),
        ];
        $result = $this->tick($tasks);
        $this->assertSame(Runner::STATUS_ABORTED, $result['status']);
        $this->assertSame(1, $result['failed_task_id']);
        $this->assertSame([], $this->sent);

        $this->store->rows[self::ID]['next_run_at'] = Runner::format($this->gw->clock);
        $tasks[0]['continue_on_failure'] = 1;
        $tasks[1]['payload'] = 'say {{last_result}} {{http_status}}';
        $result = $this->tick($tasks);
        $this->assertSame(Runner::STATUS_FINISHED, $result['status']);
        $this->assertSame(['command:say failed 500'], $this->sent);
    }

    public function testClassicScheduleWithoutHooksBehavesAsBefore(): void
    {
        $tasks = [
            self::task(1, 'command', 'say {{x}}'),
            self::task(2, 'restart', '', 60),
        ];
        $result = $this->runner->tick(
            self::ID,
            fn (): array => $tasks,
            function (array $task): void {
                $this->sent[] = $task['action'] . ':' . $task['payload'];
            },
            static fn (array $row, string $ref): string => Runner::format(Runner::parse($ref) + 86400)
        );
        $this->assertSame(Runner::STATUS_WAITING, $result['status']);
        $this->assertSame(['command:say {{x}}'], $this->sent);
        $this->assertNull($this->store->rows[self::ID]['chain_state'], 'no run state is written without hooks');
        $this->assertSame(Runner::format($this->gw->clock + 60), $this->store->rows[self::ID]['chain_next_at']);
    }

    public function testWeeklyCronIncludesSundayAsSevenOrName(): void
    {
        // Next-run times never fall in the past, so use a Saturday that is still ahead
        // of the real clock instead of fixed dates that go stale once they pass.
        $utc = new \DateTimeZone('UTC');
        $saturday = (new \DateTimeImmutable('now', $utc))->modify('+7 days')->modify('next saturday')->setTime(12, 0);
        $reference = $saturday->format('Y-m-d H:i:s');
        $sunday = $saturday->modify('+1 day')->setTime(3, 0)->format('Y-m-d H:i:s');
        $monday = $saturday->modify('+2 days')->setTime(3, 0)->format('Y-m-d H:i:s');
        $mondayVienna = (new \DateTimeImmutable($saturday->modify('+2 days')->format('Y-m-d') . ' 03:00:00', new \DateTimeZone('Europe/Vienna')))
            ->setTimezone($utc)->format('Y-m-d H:i:s');

        $this->assertSame('0', ServerSchedule::normalizeDayOfWeek('7'));
        $this->assertSame('0', ServerSchedule::normalizeDayOfWeek('sun'));
        $this->assertSame('1-5', ServerSchedule::normalizeDayOfWeek('MON-FRI'));
        $this->assertSame('5-6,0', ServerSchedule::normalizeDayOfWeek('5-7'));
        $this->assertSame('6,0', ServerSchedule::normalizeDayOfWeek('SAT,SUN'));
        $this->assertSame('*', ServerSchedule::normalizeDayOfWeek('*'));
        foreach (['7', 'SUN', '0', '5-7', 'sat,sun'] as $dow) {
            $this->assertTrue(ServerSchedule::validateCronExpression($dow, '*', '*', '3', '0'), $dow);
            $this->assertSame($sunday, ServerSchedule::calculateNextRunTime($dow, '*', '*', '3', '0', $reference, 'UTC'), $dow);
        }
        $this->assertSame($monday, ServerSchedule::calculateNextRunTime('MON', '*', '*', '3', '0', $reference, 'UTC'));
        $this->assertSame($mondayVienna, ServerSchedule::calculateNextRunTime('1', '*', '*', '3', '0', $reference, 'Europe/Vienna'), 'weekly schedules honour the schedule timezone');
        $this->assertFalse(ServerSchedule::validateCronExpression('8', '*', '*', '3', '0'));
        $this->assertFalse(ServerSchedule::validateCronExpression('funday', '*', '*', '3', '0'));
    }

    /**
     * @param list<array<string, mixed>> $tasks
     *
     * @return array<string, mixed>
     */
    private function tick(array $tasks): array
    {
        $program = new ScheduleProgram($this->gw, 40, 2);
        $builtins = ScheduleProgram::builtins(['name' => 'Alpha', 'uuid' => 'u'], ['name' => 'Programmable'], $this->gw->clock);

        return $this->runner->tick(
            self::ID,
            fn (): array => $tasks,
            function (array $task, ScheduleRunContext $ctx) use ($program, $builtins): void {
                $entry = $program->run($task, $ctx, function (array $classic): void {
                    $this->sent[] = $classic['action'] . ':' . $classic['payload'];
                }, $builtins);
                $this->trace[] = $entry;
                if ($entry['status'] === 'failed') {
                    throw new \RuntimeException($entry['message']);
                }
            },
            static fn (array $row, string $ref): string => Runner::format(Runner::parse($ref) + 86400),
            null,
            [
                'start' => static fn (array $row): ScheduleRunContext => new ScheduleRunContext(),
                'skips' => static fn (array $task, ScheduleRunContext $ctx): bool => ScheduleProgram::skips($task, $ctx),
            ]
        );
    }

    /**
     * @param array<mixed>|string $payload
     *
     * @return array<string, mixed>
     */
    private static function task(int $id, string $action, array | string $payload, int $offset = 0): array
    {
        return [
            'id' => $id,
            'sequence_id' => $id,
            'action' => $action,
            'payload' => is_array($payload) ? (string) json_encode($payload) : $payload,
            'time_offset' => $offset,
            'continue_on_failure' => 0,
        ];
    }
}
