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

namespace App\Services\Server\ScheduleChain;

/**
 * State of one schedule run that has to survive between cron ticks: runtime
 * variables, the if / else nesting, the run log row and a step that is still
 * waiting (wait_for_state / wait_for_console_line). Stored as JSON in the
 * schedule's chain_state column while the run is in progress.
 */
final class ScheduleRunContext
{
    /** Hard caps so a run can never grow the stored state without bound. */
    public const MAX_VARIABLES = 64;
    public const MAX_VALUE_LENGTH = 4096;
    public const MAX_DEPTH = 32;

    /** @var array<string, string> user and step variables usable as {{name}} */
    public array $vars = [];

    /**
     * If / else frames, innermost last.
     *
     * @var list<array{parent: bool, taken: bool, active: bool}>
     */
    public array $stack = [];

    public ?int $runId = null;

    /**
     * A step that waits across ticks.
     *
     * @var array<string, mixed>|null
     */
    public ?array $pending = null;

    /** Whether the steps run so far are in a branch that runs (no frame, or the innermost frame is active). */
    public function isActive(): bool
    {
        if ($this->stack === []) {
            return true;
        }

        return $this->stack[count($this->stack) - 1]['active'];
    }

    public function setVar(string $name, mixed $value): void
    {
        if (!isset($this->vars[$name]) && count($this->vars) >= self::MAX_VARIABLES) {
            return;
        }
        $string = is_bool($value) ? ($value ? 'true' : 'false') : (is_scalar($value) || $value === null ? (string) $value : (string) json_encode($value));
        $this->vars[$name] = mb_substr($string, 0, self::MAX_VALUE_LENGTH);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'vars' => $this->vars,
            'stack' => $this->stack,
            'run_id' => $this->runId,
            'pending' => $this->pending,
        ];
    }

    public function toJson(): string
    {
        return (string) json_encode($this->toArray(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    public static function fromJson(mixed $raw): self
    {
        $ctx = new self();
        $data = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        if (!is_array($data)) {
            return $ctx;
        }
        if (is_array($data['vars'] ?? null)) {
            foreach ($data['vars'] as $name => $value) {
                if (is_string($name) && (is_scalar($value) || $value === null)) {
                    $ctx->setVar($name, $value);
                }
            }
        }
        if (is_array($data['stack'] ?? null)) {
            foreach (array_slice($data['stack'], 0, self::MAX_DEPTH) as $frame) {
                if (is_array($frame)) {
                    $ctx->stack[] = [
                        'parent' => (bool) ($frame['parent'] ?? true),
                        'taken' => (bool) ($frame['taken'] ?? false),
                        'active' => (bool) ($frame['active'] ?? false),
                    ];
                }
            }
        }
        $ctx->runId = isset($data['run_id']) && is_numeric($data['run_id']) ? (int) $data['run_id'] : null;
        $ctx->pending = is_array($data['pending'] ?? null) ? $data['pending'] : null;

        return $ctx;
    }
}
