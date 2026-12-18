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

use App\Services\Wings\Wings;
use PHPUnit\Framework\TestCase;
use App\Services\Wings\WingsResponse;
use App\Services\Wings\Services\ServerService;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Services\Server\LifecycleHookExecutorService;

/**
 * Database/network free tests for the container shell ("docker exec ... sh -c <command>")
 * lifecycle hook step. The daemon client is mocked, so no Docker or Wings is needed.
 */
class LifecycleHookContainerShellTest extends TestCase
{
    public function testSendsCommandVerbatimWithTimeoutAndCapturesOutput(): void
    {
        $command = 'echo example linux function executed from lifecycle hook; echo "$HOME" `id` $(whoami) > /dev/null';

        $serverService = $this->createMock(ServerService::class);
        $serverService->expects($this->once())
            ->method('execInContainer')
            ->with('uuid-1', $command, 15)
            ->willReturn(new WingsResponse([
                'exit_code' => 0,
                'stdout' => "example linux function executed from lifecycle hook\n",
                'stderr' => '',
                'duration_ms' => 42,
                'timed_out' => false,
            ]));

        $executor = $this->makeExecutor($serverService);
        $result = $executor->runShell(['command' => $command, 'timeout' => 15]);

        $this->assertSame(0, $result['exit_code']);
        $this->assertSame(42, $result['duration_ms']);
        $this->assertSame('example linux function executed from lifecycle hook', $result['stdout']);
        $this->assertSame('', $result['stderr']);
        $this->assertNotEmpty($executor->infoLog);
        $this->assertStringContainsString('exit=0', $executor->infoLog[0]);
    }

    public function testTimeoutIsClampedToAllowedRange(): void
    {
        $seen = [];
        $serverService = $this->createMock(ServerService::class);
        $serverService->method('execInContainer')->willReturnCallback(function (string $u, string $c, int $t) use (&$seen) {
            $seen[] = $t;

            return new WingsResponse(['exit_code' => 0]);
        });

        $executor = $this->makeExecutor($serverService);
        $executor->runShell(['command' => 'true', 'timeout' => 100000]);
        $executor->runShell(['command' => 'true', 'timeout' => 0]);
        $executor->runShell(['command' => 'true']);

        $this->assertSame([120, 30, 30], $seen);
    }

    public function testNonZeroExitCodeFailsStepWithStderrDetail(): void
    {
        $serverService = $this->createMock(ServerService::class);
        $serverService->method('execInContainer')->willReturn(new WingsResponse([
            'exit_code' => 3,
            'stdout' => 'ignored',
            'stderr' => 'sh: boom: not found',
        ]));

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('exited with code 3: sh: boom: not found');
        $this->makeExecutor($serverService)->runShell(['command' => 'boom']);
    }

    public function testTimedOutCommandFailsStep(): void
    {
        $serverService = $this->createMock(ServerService::class);
        $serverService->method('execInContainer')->willReturn(new WingsResponse([
            'exit_code' => -1,
            'timed_out' => true,
        ]));

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('timed out after 5 seconds');
        $this->makeExecutor($serverService)->runShell(['command' => 'sleep 99', 'timeout' => 5]);
    }

    public function testDaemonErrorFailsStep(): void
    {
        $serverService = $this->createMock(ServerService::class);
        $serverService->method('execInContainer')->willReturn(new WingsResponse(['error' => 'container not running'], 500));

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Failed to execute shell command in container');
        $this->makeExecutor($serverService)->runShell(['command' => 'true']);
    }

    public function testOutputIsTruncated(): void
    {
        $serverService = $this->createMock(ServerService::class);
        $serverService->method('execInContainer')->willReturn(new WingsResponse([
            'exit_code' => 0,
            'stdout' => str_repeat('a', LifecycleHookExecutorService::MAX_CAPTURED_OUTPUT_CHARS + 500),
        ]));

        $result = $this->makeExecutor($serverService)->runShell(['command' => 'yes | head -c 99999']);

        $this->assertStringEndsWith('[truncated]', $result['stdout']);
        $this->assertLessThanOrEqual(LifecycleHookExecutorService::MAX_CAPTURED_OUTPUT_CHARS + 20, mb_strlen($result['stdout']));
    }

    public function testDisabledByAdministratorNeverReachesTheDaemon(): void
    {
        $serverService = $this->createMock(ServerService::class);
        $serverService->expects($this->never())->method('execInContainer');

        $executor = $this->makeExecutor($serverService);
        $executor->shellEnabled = false;

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('disabled by the administrator');
        $executor->runShell(['command' => 'true']);
    }

    public function testDaemonWithoutContainerExecIsSkipped(): void
    {
        $serverService = $this->createMock(ServerService::class);
        $serverService->expects($this->never())->method('execInContainer');

        $result = $this->makeExecutor($serverService)->runShell(['command' => 'true'], ['daemon_type' => 'wings_rs']);

        $this->assertTrue($result['skipped']);
        $this->assertSame('container_exec_unsupported', $result['reason']);
    }

    #[DataProvider('invalidCommandProvider')]
    public function testInvalidCommandsAreRejectedBeforeDaemonCall(string $command, string $message): void
    {
        $serverService = $this->createMock(ServerService::class);
        $serverService->expects($this->never())->method('execInContainer');

        $this->expectException(Exception::class);
        $this->expectExceptionMessage($message);
        $this->makeExecutor($serverService)->runShell(['command' => $command]);
    }

    public static function invalidCommandProvider(): array
    {
        return [
            'empty' => ['   ', 'Missing shell command'],
            'too long' => [str_repeat('x', 4097), 'Shell command too long'],
        ];
    }

    public function testContainerStepsAreRejectedForPostStopHook(): void
    {
        $this->assertFalse(LifecycleHookExecutorService::isTaskTypeAllowedForHookType('container_shell', 'post_stop'));
        $this->assertFalse(LifecycleHookExecutorService::isTaskTypeAllowedForHookType('container_command', 'post_stop'));
        $this->assertTrue(LifecycleHookExecutorService::isTaskTypeAllowedForHookType('discord_webhook', 'post_stop'));
        $this->assertTrue(LifecycleHookExecutorService::isTaskTypeAllowedForHookType('http_request', 'post_stop'));
        $this->assertTrue(LifecycleHookExecutorService::isTaskTypeAllowedForHookType('sleep', 'post_stop'));
        foreach (['pre_start', 'pre_stop', 'post_start', 'server_crash'] as $hookType) {
            $this->assertTrue(LifecycleHookExecutorService::isTaskTypeAllowedForHookType('container_shell', $hookType));
        }
    }

    private function makeExecutor(ServerService $serverService): TestableLifecycleHookExecutor
    {
        $wings = $this->createMock(Wings::class);
        $wings->method('getServer')->willReturn($serverService);

        return new TestableLifecycleHookExecutor($wings);
    }
}

/**
 * Executor with the App/config/daemon seams replaced so it runs without a database.
 */
class TestableLifecycleHookExecutor extends LifecycleHookExecutorService
{
    public bool $shellEnabled = true;
    /** @var list<string> */
    public array $infoLog = [];
    /** @var list<string> */
    public array $warningLog = [];

    public function __construct(private Wings $wings)
    {
        parent::__construct();
    }

    public function runShell(array $payload, array $nodeOverrides = []): array
    {
        $node = array_merge(['daemon_type' => 'featherwings'], $nodeOverrides);

        return $this->executeContainerShell($payload, ['uuid' => 'uuid-1'], $node);
    }

    protected function isContainerShellEnabled(): bool
    {
        return $this->shellEnabled;
    }

    protected function createWingsClient(array $node, int $timeout): Wings
    {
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
}
