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

use App\Chat\Task;
use App\Services\Wings\Wings;
use PHPUnit\Framework\TestCase;
use App\Services\Wings\WingsResponse;
use App\Services\Server\ContainerShellExec;
use App\Services\Wings\Services\ServerService;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Services\Server\ScheduleContainerShellService;

/**
 * Database/network free tests for the schedule `container_shell` task
 * (docker exec ... sh -c <command>). The daemon client is mocked.
 */
class ScheduleContainerShellServiceTest extends TestCase
{
    public function testActionIsRegisteredForTasks(): void
    {
        $this->assertTrue(Task::validateAction('container_shell'));
        $this->assertSame('container_shell', ScheduleContainerShellService::ACTION);
    }

    public function testJsonPayloadIsParsed(): void
    {
        $this->assertSame(
            ['command' => 'echo some example linux command executed by schedule', 'timeout' => 15],
            ScheduleContainerShellService::parsePayload('{"command":"  echo some example linux command executed by schedule ","timeout":15}')
        );
    }

    public function testPlainStringPayloadUsesDefaultTimeout(): void
    {
        $this->assertSame(
            ['command' => 'ls -la /home/container', 'timeout' => 30],
            ScheduleContainerShellService::parsePayload('ls -la /home/container')
        );
    }

    public function testMissingTimeoutDefaults(): void
    {
        $this->assertSame(30, ScheduleContainerShellService::parsePayload('{"command":"true"}')['timeout']);
    }

    #[DataProvider('invalidPayloads')]
    public function testInvalidPayloadsAreRejected(string $payload, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        ScheduleContainerShellService::parsePayload($payload);
    }

    public static function invalidPayloads(): array
    {
        return [
            'empty' => ['  ', 'command is required'],
            'json without command' => ['{"timeout":5}', 'command is required'],
            'blank command' => ['{"command":"   "}', 'command is required'],
            'non-string command' => ['{"command":["a"]}', 'command is required'],
            'list payload' => ['["echo"]', 'must be an object'],
            'unknown field' => ['{"command":"true","env":"X=1"}', 'Unsupported field'],
            'timeout too low' => ['{"command":"true","timeout":0}', 'between 1 and 120'],
            'timeout too high' => ['{"command":"true","timeout":121}', 'between 1 and 120'],
            'timeout not int' => ['{"command":"true","timeout":"abc"}', 'integer number of seconds'],
            'timeout fraction' => ['{"command":"true","timeout":1.5}', 'whole number'],
            'timeout bool' => ['{"command":"true","timeout":true}', 'integer number of seconds'],
            'too long' => ['{"command":"' . str_repeat('x', 4097) . '"}', 'exceeds max length'],
        ];
    }

    public function testCommandAtLimitIsAccepted(): void
    {
        $cmd = str_repeat('x', ContainerShellExec::COMMAND_MAX_LENGTH);
        $this->assertSame($cmd, ScheduleContainerShellService::parsePayload(json_encode(['command' => $cmd]))['command']);
    }

    public function testValidateTaskInputHonoursAdminSwitch(): void
    {
        $svc = new FakeScheduleShell($this->createMock(Wings::class));
        $svc->enabled = false;
        $this->assertStringContainsString('disabled by the administrator', $svc->validateTaskInput('{"command":"true"}'));

        $svc->enabled = true;
        $this->assertNull($svc->validateTaskInput('{"command":"true"}'));
        $this->assertSame('Container shell command is required', $svc->validateTaskInput(''));
    }

    public function testRunSendsCommandVerbatimAndRecordsOutput(): void
    {
        $command = 'echo some example linux command executed by schedule; echo "$HOME" `id` $(whoami) >/dev/null';
        $serverService = $this->createMock(ServerService::class);
        $serverService->expects($this->once())
            ->method('execInContainer')
            ->with('srv-uuid', $command, 20)
            ->willReturn(new WingsResponse([
                'exit_code' => 0,
                'stdout' => "some example linux command executed by schedule\n",
                'stderr' => '',
                'duration_ms' => 12,
            ]));

        $svc = $this->service($serverService);
        $result = $svc->run($this->server(), ['daemon_type' => 'featherwings'], json_encode(['command' => $command, 'timeout' => 20]), ['task_id' => 9, 'schedule_id' => 3]);

        $this->assertSame(0, $result['exit_code']);
        $this->assertSame('some example linux command executed by schedule', $result['stdout']);
        $this->assertSame(35, $svc->clientTimeout);

        $this->assertCount(1, $svc->activities);
        $activity = $svc->activities[0];
        $this->assertSame('schedule_container_shell_executed', $activity['event']);
        $this->assertSame(7, $activity['server_id']);
        $meta = json_decode($activity['metadata'], true);
        $this->assertSame(9, $meta['task_id']);
        $this->assertSame(3, $meta['schedule_id']);
        $this->assertSame(0, $meta['exit_code']);
        $this->assertSame('some example linux command executed by schedule', $meta['stdout']);
        $this->assertNull($meta['error']);
        $this->assertArrayNotHasKey('command', $meta);
        $this->assertStringContainsString('exit=0', $svc->infoLog[0]);
    }

    public function testNonZeroExitFailsButStillRecordsOutput(): void
    {
        $serverService = $this->createMock(ServerService::class);
        $serverService->method('execInContainer')->willReturn(new WingsResponse([
            'exit_code' => 2, 'stdout' => 'partial', 'stderr' => 'sh: x: not found',
        ]));
        $svc = $this->service($serverService);

        try {
            $svc->run($this->server(), [], '{"command":"x"}');
            $this->fail('Expected exception');
        } catch (Exception $e) {
            $this->assertStringContainsString('exited with code 2: sh: x: not found', $e->getMessage());
        }

        $meta = json_decode($svc->activities[0]['metadata'], true);
        $this->assertSame(2, $meta['exit_code']);
        $this->assertSame('sh: x: not found', $meta['stderr']);
        $this->assertStringContainsString('exited with code 2', $meta['error']);
    }

    public function testTimeoutFails(): void
    {
        $serverService = $this->createMock(ServerService::class);
        $serverService->method('execInContainer')->willReturn(new WingsResponse(['exit_code' => -1, 'timed_out' => true]));

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('timed out after 5 seconds');
        $this->service($serverService)->run($this->server(), [], '{"command":"sleep 99","timeout":5}');
    }

    public function testDaemonErrorFailsAndIsRecorded(): void
    {
        $serverService = $this->createMock(ServerService::class);
        $serverService->method('execInContainer')->willReturn(new WingsResponse(['error' => 'container not running'], 500));
        $svc = $this->service($serverService);

        try {
            $svc->run($this->server(), [], '{"command":"true"}');
            $this->fail('Expected exception');
        } catch (Exception $e) {
            $this->assertStringContainsString('Failed to execute shell command in container', $e->getMessage());
        }
        $this->assertNotEmpty($svc->activities);
    }

    public function testOutputIsTruncatedInResultAndActivity(): void
    {
        $serverService = $this->createMock(ServerService::class);
        $serverService->method('execInContainer')->willReturn(new WingsResponse([
            'exit_code' => 0,
            'stdout' => str_repeat('a', ContainerShellExec::MAX_OUTPUT_CHARS + 1000),
        ]));
        $svc = $this->service($serverService);
        $result = $svc->run($this->server(), [], '{"command":"yes"}');

        $this->assertStringEndsWith('[truncated]', $result['stdout']);
        $meta = json_decode($svc->activities[0]['metadata'], true);
        $this->assertLessThanOrEqual(ContainerShellExec::MAX_OUTPUT_CHARS + 20, mb_strlen($meta['stdout']));
    }

    public function testDisabledNeverReachesDaemon(): void
    {
        $serverService = $this->createMock(ServerService::class);
        $serverService->expects($this->never())->method('execInContainer');
        $svc = $this->service($serverService);
        $svc->enabled = false;

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('disabled by the administrator');
        $svc->run($this->server(), [], '{"command":"true"}');
    }

    public function testDaemonWithoutContainerExecIsSkipped(): void
    {
        $serverService = $this->createMock(ServerService::class);
        $serverService->expects($this->never())->method('execInContainer');
        $svc = $this->service($serverService);

        $result = $svc->run($this->server(), ['daemon_type' => 'wings_rs'], '{"command":"true"}');

        $this->assertTrue($result['skipped']);
        $this->assertSame('container_exec_unsupported', $result['reason']);
        $this->assertNotEmpty($svc->warningLog);
        $this->assertSame('container_exec_unsupported', json_decode($svc->activities[0]['metadata'], true)['reason']);
    }

    public function testInvalidStoredPayloadFailsBeforeDaemonCall(): void
    {
        $serverService = $this->createMock(ServerService::class);
        $serverService->expects($this->never())->method('execInContainer');

        $this->expectException(InvalidArgumentException::class);
        $this->service($serverService)->run($this->server(), [], '{"command":"true","timeout":999}');
    }

    public function testSummarizeHelper(): void
    {
        $ok = ContainerShellExec::summarize(['exit_code' => 0, 'stdout' => " hi \n"], 30);
        $this->assertNull($ok['error']);
        $this->assertSame('hi', $ok['stdout']);

        $bad = ContainerShellExec::summarize([], 30);
        $this->assertSame(-1, $bad['exit_code']);
        $this->assertNotNull($bad['error']);

        $this->assertSame(30, ContainerShellExec::normalizeTimeout(null));
        $this->assertSame(30, ContainerShellExec::normalizeTimeout(0));
        $this->assertSame(120, ContainerShellExec::normalizeTimeout(5000));
        $this->assertSame(45, ContainerShellExec::normalizeTimeout('45'));
    }

    private function service(ServerService $serverService): FakeScheduleShell
    {
        $wings = $this->createMock(Wings::class);
        $wings->method('getServer')->willReturn($serverService);

        return new FakeScheduleShell($wings);
    }

    private function server(): array
    {
        return ['id' => 7, 'node_id' => 2, 'uuid' => 'srv-uuid', 'name' => 'srv'];
    }
}

class FakeScheduleShell extends ScheduleContainerShellService
{
    public bool $enabled = true;
    public ?int $clientTimeout = null;
    /** @var list<array<string, mixed>> */
    public array $activities = [];
    /** @var list<string> */
    public array $infoLog = [];
    /** @var list<string> */
    public array $warningLog = [];

    public function __construct(private Wings $wings)
    {
    }

    protected function isEnabled(): bool
    {
        return $this->enabled;
    }

    protected function createWingsClient(array $node, int $timeout): Wings
    {
        $this->clientTimeout = $timeout;

        return $this->wings;
    }

    protected function logInfo(string $message): void
    {
        $this->infoLog[] = $message;
    }

    protected function logWarning(string $message): void
    {
        $this->warningLog[] = $message;
    }

    protected function createActivity(array $data): void
    {
        $this->activities[] = $data;
    }
}
