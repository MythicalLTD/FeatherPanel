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

use App\Services\Server\Schedules\ScheduleStepGateway;

/**
 * In-memory daemon / network for schedule step tests. sleep() advances the clock.
 */
final class FakeScheduleStepGateway implements ScheduleStepGateway
{
    public int $clock = 1_800_000_000;
    /** @var list<string> states returned by successive resources() calls; the last one repeats */
    public array $states = ['running'];
    public ?float $cpu = 10.0;
    public ?float $memory = 50.0;
    public ?float $disk = 20.0;
    /** @var list<list<string>> console buffers returned by successive consoleLines() calls; the last one repeats */
    public array $consoleBuffers = [[]];
    /** @var array<string, string> */
    public array $files = [];
    /** @var list<array<string, mixed>> */
    public array $calls = [];
    /** @var array{status: int, body: string} */
    public array $httpResponse = ['status' => 200, 'body' => '{"ok":true}'];
    public ?string $failWith = null;
    /** @var array<string, string> */
    public array $startup = [];
    public int $resourceCalls = 0;
    private int $consoleCalls = 0;

    public function resources(): array
    {
        $state = $this->states[min($this->resourceCalls, count($this->states) - 1)];
        ++$this->resourceCalls;

        return ['state' => $state, 'cpu_percent' => $this->cpu, 'memory_percent' => $this->memory, 'disk_percent' => $this->disk];
    }

    public function consoleLines(): array
    {
        $buffer = $this->consoleBuffers[min($this->consoleCalls, count($this->consoleBuffers) - 1)];
        ++$this->consoleCalls;

        return $buffer;
    }

    public function readFile(string $path): ?string
    {
        $this->calls[] = ['read', $path];

        return $this->files[$path] ?? null;
    }

    public function writeFile(string $path, string $content): void
    {
        $this->maybeFail();
        $this->calls[] = ['write', $path, $content];
        $this->files[$path] = $content;
    }

    public function copyFile(string $source, string $destinationDirectory, string $name, bool $overwrite): void
    {
        $this->maybeFail();
        $this->calls[] = ['copy', $source, $destinationDirectory, $name, $overwrite];
        if (isset($this->files[$source])) {
            $this->files[rtrim($destinationDirectory, '/') . '/' . $name] = $this->files[$source];
        }
    }

    public function deleteFiles(string $root, array $files, bool $useTrash): void
    {
        $this->maybeFail();
        $this->calls[] = ['delete', $root, $files, $useTrash];
        foreach ($files as $file) {
            unset($this->files[rtrim($root, '/') . '/' . $file]);
        }
    }

    public function compressFiles(string $root, array $files, string $name, string $extension): ?string
    {
        $this->maybeFail();
        $this->calls[] = ['compress', $root, $files, $name, $extension];

        return ($name !== '' ? $name : 'archive') . '.' . $extension;
    }

    public function pullFile(string $url, string $directory, string $fileName): void
    {
        $this->maybeFail();
        $this->calls[] = ['pull', $url, $directory, $fileName];
    }

    public function httpRequest(string $method, string $url, array $headers, ?string $body, int $timeout): array
    {
        $this->maybeFail();
        $this->calls[] = ['http', $method, $url, $headers, $body, $timeout];

        return $this->httpResponse;
    }

    public function updateStartupVariable(string $envVariable, string $value): void
    {
        $this->maybeFail();
        $this->calls[] = ['startup', $envVariable, $value];
        $this->startup[$envVariable] = $value;
    }

    public function sleep(int $seconds): void
    {
        $this->clock += max(1, $seconds);
    }

    public function now(): int
    {
        return $this->clock;
    }

    private function maybeFail(): void
    {
        if ($this->failWith !== null) {
            throw new \RuntimeException($this->failWith);
        }
    }
}
