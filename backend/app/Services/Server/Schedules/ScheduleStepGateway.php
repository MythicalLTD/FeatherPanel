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

namespace App\Services\Server\Schedules;

/**
 * Everything a programmable step does outside the panel database goes through this
 * interface, so the step engine can be tested without a daemon or network.
 * Every method throws \RuntimeException on failure.
 */
interface ScheduleStepGateway
{
    /**
     * Current power state and resource usage in percent of the server limits (null when unknown).
     *
     * @return array{state: string, cpu_percent: float|null, memory_percent: float|null, disk_percent: float|null}
     */
    public function resources(): array;

    /**
     * Most recent console lines, oldest first.
     *
     * @return list<string>
     */
    public function consoleLines(): array;

    /** File contents, or null when the file does not exist. */
    public function readFile(string $path): ?string;

    public function writeFile(string $path, string $content): void;

    public function copyFile(string $source, string $destinationDirectory, string $name, bool $overwrite): void;

    /**
     * @param list<string> $files names relative to $root
     */
    public function deleteFiles(string $root, array $files, bool $useTrash): void;

    /**
     * @param list<string> $files names relative to $root
     *
     * @return string|null name of the archive when the daemon reports it
     */
    public function compressFiles(string $root, array $files, string $name, string $extension): ?string;

    public function pullFile(string $url, string $directory, string $fileName): void;

    /**
     * @param list<array{name: string, value: string}> $headers
     *
     * @return array{status: int, body: string}
     */
    public function httpRequest(string $method, string $url, array $headers, ?string $body, int $timeout): array;

    public function updateStartupVariable(string $envVariable, string $value): void;

    /** Pause between polls of a wait step. */
    public function sleep(int $seconds): void;

    /** Current Unix time. */
    public function now(): int;
}
