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

use App\Helpers\UserIgnoredFiles;
use App\Services\Server\ScheduleChain\ScheduleRunContext;
use App\Services\Server\ScheduleChain\ScheduleStepDeferred;

/**
 * Runs one schedule step: control flow (if / else_if / else / end_if), variables,
 * wait steps, HTTP, file and startup steps, and classic tasks through a callback.
 *
 * Steps in a branch that does not run are skipped. A wait step polls for at most
 * {@see $sliceSeconds} per cron tick and then defers itself to the next tick, so
 * one schedule never holds the cron runner for long.
 */
final class ScheduleProgram
{
    public const SLICE_SECONDS = 40;
    public const POLL_SECONDS = 2;
    public const RETRY_SECONDS = 5;
    public const HTTP_BODY_VARIABLE_BYTES = 2048;
    public const STATUS_SUCCESS = 'success';
    public const STATUS_FAILED = 'failed';
    public const STATUS_SKIPPED = 'skipped';

    public function __construct(
        private ScheduleStepGateway $gateway,
        private int $sliceSeconds = self::SLICE_SECONDS,
        private int $pollSeconds = self::POLL_SECONDS,
        private ?\Closure $hiddenFilesFor = null,
    ) {
    }

    /**
     * Built-in variables for a run.
     *
     * @return array<string, string>
     */
    public static function builtins(array $server, array $schedule, int $now): array
    {
        return [
            'server_name' => (string) ($server['name'] ?? ''),
            'server_uuid' => (string) ($server['uuid'] ?? ''),
            'schedule_name' => (string) ($schedule['name'] ?? ''),
            'now' => gmdate('c', $now),
            'timestamp' => (string) $now,
            'date' => gmdate('Y-m-d', $now),
            'time' => gmdate('H:i:s', $now),
        ];
    }

    /** Whether the task is skipped because it sits in a branch that does not run. */
    public static function skips(array $task, ScheduleRunContext $ctx): bool
    {
        return !ScheduleSteps::isControlFlow((string) ($task['action'] ?? '')) && !$ctx->isActive();
    }

    /**
     * Run a task and return its trace entry. Failures are returned with status failed (never thrown).
     *
     * @param callable(array): void $classic runs a classic task action, throws on failure
     * @param array<string, string> $builtins
     *
     * @throws ScheduleStepDeferred when a wait step continues on a later tick
     *
     * @return array{task_id: int, sequence_id: int, action: string, status: string, message: string, branch: string|null, started_at: string, duration_ms: int, details?: array<mixed>}
     */
    public function run(array $task, ScheduleRunContext $ctx, callable $classic, array $builtins = []): array
    {
        $started = microtime(true);
        $action = (string) ($task['action'] ?? '');
        $entry = [
            'task_id' => (int) ($task['id'] ?? 0),
            'sequence_id' => (int) ($task['sequence_id'] ?? 0),
            'action' => $action,
            'status' => self::STATUS_SUCCESS,
            'message' => '',
            'branch' => null,
            'started_at' => gmdate('Y-m-d H:i:s', $this->gateway->now()),
            'duration_ms' => 0,
        ];

        try {
            if (ScheduleSteps::isControlFlow($action)) {
                $this->controlFlow($action, $task, $ctx, $builtins, $entry);
            } elseif (!$ctx->isActive()) {
                $entry['status'] = self::STATUS_SKIPPED;
                $entry['message'] = 'Skipped: the branch this step is in does not run';
            } elseif (ScheduleSteps::isProgrammable($action)) {
                $payload = ScheduleSteps::normalizeArray($action, ScheduleSteps::decode((string) ($task['payload'] ?? '')));
                $entry['message'] = $this->step($action, $payload, $task, $ctx, array_merge($ctx->vars, $builtins));
            } else {
                if ($action === 'command' && $ctx->vars !== []) {
                    // Classic commands only see variables set by earlier steps; anything else stays as typed.
                    $task['payload'] = ScheduleInterpolator::render((string) ($task['payload'] ?? ''), $ctx->vars, true);
                }
                $classic($task);
                $entry['message'] = 'Done';
            }
        } catch (ScheduleStepDeferred $deferred) {
            throw $deferred;
        } catch (\Throwable $e) {
            $entry['status'] = self::STATUS_FAILED;
            $entry['message'] = mb_substr($e->getMessage(), 0, 1000);
            $ctx->pending = null;
        }

        if (!ScheduleSteps::isControlFlow($action) && $entry['status'] !== self::STATUS_SKIPPED) {
            $ctx->setVar('last_result', $entry['status']);
            $ctx->setVar('last_error', $entry['status'] === self::STATUS_FAILED ? $entry['message'] : '');
        }
        $entry['duration_ms'] = (int) round((microtime(true) - $started) * 1000);

        return $entry;
    }

    /**
     * Lines of $current that came after $previous (both oldest first).
     *
     * @param list<string> $previous
     * @param list<string> $current
     *
     * @return list<string>
     */
    public static function newLines(array $previous, array $current): array
    {
        if ($previous === []) {
            return $current;
        }
        $max = min(count($previous), count($current));
        for ($k = $max; $k > 0; --$k) {
            if (array_slice($previous, -$k) === array_slice($current, 0, $k)) {
                return array_values(array_slice($current, $k));
            }
        }

        return $current;
    }

    public static function stripAnsi(string $line): string
    {
        return rtrim((string) preg_replace('/\x1b\[[0-9;?]*[A-Za-z]|\x1b\][^\x07]*\x07/', '', $line), "\r\n");
    }

    /**
     * @param array<string, string> $builtins
     * @param array<string, mixed> $entry
     */
    private function controlFlow(string $action, array $task, ScheduleRunContext $ctx, array $builtins, array &$entry): void
    {
        $vars = array_merge($ctx->vars, $builtins);
        $evaluate = function () use ($task, $action, $vars, &$entry): bool {
            $payload = ScheduleSteps::normalizeArray($action, ScheduleSteps::decode((string) ($task['payload'] ?? '')));
            $result = ScheduleConditions::evaluate($payload['conditions'], $vars, fn (): array => $this->gateway->resources());
            $entry['details'] = ['rules' => $result['rules']];

            return $result['result'];
        };

        switch ($action) {
            case ScheduleSteps::IF:
                if (count($ctx->stack) >= ScheduleRunContext::MAX_DEPTH) {
                    throw new \RuntimeException('Too many nested if steps');
                }
                $parent = $ctx->isActive();
                $result = $parent && $evaluate();
                $ctx->stack[] = ['parent' => $parent, 'taken' => $result, 'active' => $result];
                $entry['branch'] = $parent ? ($result ? 'taken' : 'not_taken') : 'skipped';
                $entry['message'] = $parent ? ($result ? 'Condition met' : 'Condition not met') : 'Skipped: the outer branch does not run';
                if (!$parent) {
                    $entry['status'] = self::STATUS_SKIPPED;
                }

                return;
            case ScheduleSteps::ELSE_IF:
                if ($ctx->stack === []) {
                    throw new \RuntimeException('else if without a matching if');
                }
                $top = array_pop($ctx->stack);
                if (!$top['parent']) {
                    $top['active'] = false;
                    $entry['branch'] = 'skipped';
                    $entry['status'] = self::STATUS_SKIPPED;
                    $entry['message'] = 'Skipped: the outer branch does not run';
                } elseif ($top['taken']) {
                    $top['active'] = false;
                    $entry['branch'] = 'not_evaluated';
                    $entry['message'] = 'An earlier branch already ran';
                } else {
                    $result = $evaluate();
                    $top['active'] = $result;
                    $top['taken'] = $result;
                    $entry['branch'] = $result ? 'taken' : 'not_taken';
                    $entry['message'] = $result ? 'Condition met' : 'Condition not met';
                }
                $ctx->stack[] = $top;

                return;
            case ScheduleSteps::ELSE:
                if ($ctx->stack === []) {
                    throw new \RuntimeException('else without a matching if');
                }
                $top = array_pop($ctx->stack);
                $top['active'] = $top['parent'] && !$top['taken'];
                $top['taken'] = true;
                $ctx->stack[] = $top;
                $entry['branch'] = $top['parent'] ? ($top['active'] ? 'taken' : 'not_taken') : 'skipped';
                $entry['message'] = $top['active'] ? 'Running the else branch' : 'An earlier branch already ran';
                if (!$top['parent']) {
                    $entry['status'] = self::STATUS_SKIPPED;
                }

                return;
            case ScheduleSteps::END_IF:
                if ($ctx->stack !== []) {
                    array_pop($ctx->stack);
                    $entry['message'] = 'End of if block';
                } else {
                    $entry['message'] = 'No open if block';
                }

                return;
        }
    }

    /**
     * @param array<string, mixed> $p normalized payload
     * @param array<string, string> $vars
     *
     * @return string trace message
     */
    private function step(string $action, array $p, array $task, ScheduleRunContext $ctx, array $vars): string
    {
        $r = static fn (string $value): string => ScheduleInterpolator::render($value, $vars);
        $hidden = $this->hiddenFiles($task);

        switch ($action) {
            case ScheduleSteps::SET_VARIABLE:
                $name = (string) $p['name'];
                $value = $r((string) $p['value']);
                switch ($p['mode']) {
                    case 'append':
                        $value = ($ctx->vars[$name] ?? '') . $value;
                        break;
                    case 'increment':
                    case 'decrement':
                        $current = $ctx->vars[$name] ?? '0';
                        $current = is_numeric($current) ? $current + 0 : 0;
                        $amount = $value === '' ? 1 : (is_numeric($value) ? $value + 0 : null);
                        if ($amount === null) {
                            throw new \RuntimeException('Increment and decrement need a number, got: ' . mb_substr($value, 0, 100));
                        }
                        $value = (string) ($p['mode'] === 'increment' ? $current + $amount : $current - $amount);
                        break;
                    case 'regex_extract':
                        $matches = ScheduleConditions::regexMatch($r((string) $p['pattern']), $value);
                        $group = (int) ($p['group'] ?? 1);
                        $value = $matches !== null ? (string) ($matches[$group] ?? '') : '';
                        break;
                }
                $ctx->setVar($name, $value);

                return 'Set ' . $name . ' = ' . mb_substr($value, 0, 200);

            case ScheduleSteps::WAIT_FOR_STATE:
                return $this->waitForState($p, $task, $ctx);

            case ScheduleSteps::WAIT_FOR_CONSOLE_LINE:
                return $this->waitForConsoleLine($p, $task, $ctx, $vars);

            case ScheduleSteps::HTTP_REQUEST:
                $headers = [];
                $hasContentType = false;
                foreach ($p['headers'] as $header) {
                    $value = $r((string) $header['value']);
                    if (preg_match('/[\r\n]/', $value)) {
                        throw new \RuntimeException('Header ' . $header['name'] . ' contains a line break');
                    }
                    $headers[] = ['name' => (string) $header['name'], 'value' => $value];
                    $hasContentType = $hasContentType || strtolower((string) $header['name']) === 'content-type';
                }
                $body = null;
                if ($p['body_type'] !== 'none' && $p['method'] !== 'GET') {
                    $body = $r((string) $p['body']);
                    if ($p['body_type'] === 'json' && $body !== '') {
                        json_decode($body);
                        if (json_last_error() !== JSON_ERROR_NONE) {
                            throw new \RuntimeException('The JSON body is not valid JSON after filling in variables');
                        }
                    }
                    if (!$hasContentType) {
                        $headers[] = ['name' => 'Content-Type', 'value' => $p['body_type'] === 'json' ? 'application/json' : 'text/plain; charset=utf-8'];
                    }
                }
                $response = $this->gateway->httpRequest((string) $p['method'], $r((string) $p['url']), $headers, $body, (int) $p['timeout']);
                $status = (int) $response['status'];
                $ctx->setVar('http_status', (string) $status);
                $ctx->setVar('last_status', (string) $status);
                $ctx->setVar('http_ok', $status >= 200 && $status < 300);
                $ctx->setVar('http_body', mb_substr((string) $response['body'], 0, self::HTTP_BODY_VARIABLE_BYTES));
                if ($p['fail_on_error'] && ($status < 200 || $status >= 400)) {
                    throw new \RuntimeException('HTTP ' . $p['method'] . ' returned status ' . $status);
                }

                return 'HTTP ' . $p['method'] . ' returned status ' . $status;

            case ScheduleSteps::FILE_WRITE:
                $path = ScheduleSteps::cleanPath($r((string) $p['path']));
                self::guardHidden($hidden, $path);
                $content = $r((string) $p['content']);
                if ($p['mode'] === 'append') {
                    $content = ($this->gateway->readFile($path) ?? '') . $content;
                }
                if (strlen($content) > ScheduleSteps::MAX_CONTENT_BYTES) {
                    throw new \RuntimeException('The file content is larger than 1 MiB');
                }
                $this->gateway->writeFile($path, $content);

                return ($p['mode'] === 'append' ? 'Appended to ' : 'Wrote ') . $path . ' (' . strlen($content) . ' bytes)';

            case ScheduleSteps::FILE_COPY:
                $source = ScheduleSteps::cleanPath($r((string) $p['source']));
                $destination = trim($r((string) $p['destination'])) !== '' ? ScheduleSteps::cleanPath($r((string) $p['destination'])) : self::dirname($source);
                $name = trim($r((string) $p['name']));
                if ($name !== '' && (str_contains($name, '/') || str_contains($name, '\\') || $name === '..' || $name === '.')) {
                    throw new \RuntimeException('The copy name cannot contain slashes');
                }
                self::guardHidden($hidden, $source, true);
                self::guardHidden($hidden, UserIgnoredFiles::join($destination, $name !== '' ? $name : basename($source)));
                $this->gateway->copyFile($source, $destination, $name !== '' ? $name : basename($source), (bool) $p['overwrite']);

                return 'Copied ' . $source . ' to ' . rtrim($destination, '/') . '/' . ($name !== '' ? $name : basename($source));

            case ScheduleSteps::FILE_DELETE:
                $groups = [];
                foreach ($p['paths'] as $raw) {
                    $path = ScheduleSteps::cleanPath($r((string) $raw));
                    if ($path === '/') {
                        throw new \RuntimeException('Deleting the server root is not allowed');
                    }
                    self::guardHidden($hidden, $path, true);
                    $groups[self::dirname($path)][] = basename($path);
                }
                $count = 0;
                foreach ($groups as $root => $files) {
                    $this->gateway->deleteFiles($root, $files, (bool) $p['use_trash']);
                    $count += count($files);
                }

                return 'Deleted ' . $count . ' path(s)';

            case ScheduleSteps::FILE_COMPRESS:
                $root = ScheduleSteps::cleanPath($r((string) $p['root']));
                $files = [];
                foreach ($p['files'] as $raw) {
                    $name = ltrim(str_replace('\\', '/', $r((string) $raw)), '/');
                    if ($name === '' || ScheduleSteps::hasTraversal($name)) {
                        throw new \RuntimeException('Invalid file name to compress: ' . $name);
                    }
                    // The daemon is not told about hidden paths here, so nothing hidden may end up inside.
                    if ($hidden !== null && $hidden->mayContain(UserIgnoredFiles::join($root, $name))) {
                        throw new \RuntimeException(self::hiddenMessage(UserIgnoredFiles::join($root, $name)));
                    }
                    $files[] = $name;
                }
                $archive = $this->gateway->compressFiles($root, $files, trim($r((string) $p['name'])), (string) $p['extension']);
                if ($archive !== null && $archive !== '') {
                    $ctx->setVar('archive_name', $archive);
                }

                return 'Compressed ' . count($files) . ' item(s) in ' . $root . ($archive ? ' into ' . $archive : '');

            case ScheduleSteps::FILE_PULL:
                $directory = ScheduleSteps::cleanPath($r((string) $p['directory']));
                $fileName = trim($r((string) $p['file_name']));
                if ($fileName !== '' && (str_contains($fileName, '/') || str_contains($fileName, '\\') || $fileName === '..')) {
                    throw new \RuntimeException('The file name cannot contain slashes');
                }
                if ($hidden !== null) {
                    // Without a name the daemon picks one from the URL or response headers, which cannot be checked first.
                    if ($fileName === '') {
                        throw new \RuntimeException('Set a file name for this download');
                    }
                    self::guardHidden($hidden, UserIgnoredFiles::join($directory, $fileName));
                }
                $this->gateway->pullFile($r((string) $p['url']), $directory, $fileName);

                return 'Started download into ' . $directory;

            case ScheduleSteps::FILE_PATCH:
                $path = ScheduleSteps::cleanPath($r((string) $p['path']));
                self::guardHidden($hidden, $path);
                $content = $this->gateway->readFile($path);
                if ($content === null) {
                    throw new \RuntimeException('File not found: ' . $path);
                }
                $search = $r((string) $p['search']);
                $replace = $r((string) $p['replace']);
                $count = 0;
                if ($p['mode'] === 'regex') {
                    if (!ScheduleConditions::isValidRegex($search)) {
                        throw new \RuntimeException('Invalid regular expression');
                    }
                    $patched = @preg_replace(ScheduleConditions::toPcre($search), $replace, $content, -1, $count);
                    if ($patched === null) {
                        throw new \RuntimeException('The regular expression could not be applied');
                    }
                } else {
                    if ($search === '') {
                        throw new \RuntimeException('The search text is empty');
                    }
                    $count = substr_count($content, $search);
                    $patched = str_replace($search, $replace, $content);
                }
                $ctx->setVar('patch_replacements', (string) $count);
                if ($count === 0) {
                    if ($p['fail_if_unchanged']) {
                        throw new \RuntimeException('Nothing to replace in ' . $path);
                    }

                    return 'No match in ' . $path . ', file left unchanged';
                }
                if (strlen($patched) > ScheduleSteps::MAX_CONTENT_BYTES * 8) {
                    throw new \RuntimeException('The patched file would be too large');
                }
                $this->gateway->writeFile($path, $patched);

                return 'Replaced ' . $count . ' match(es) in ' . $path;

            case ScheduleSteps::UPDATE_STARTUP_VARIABLE:
                $value = $r((string) $p['value']);
                $this->gateway->updateStartupVariable((string) $p['variable'], $value);

                return 'Set startup variable ' . $p['variable'];
        }

        throw new \RuntimeException('Unknown step type: ' . $action);
    }

    /**
     * @param array<string, mixed> $p
     */
    private function waitForState(array $p, array $task, ScheduleRunContext $ctx): string
    {
        $target = (string) $p['state'];
        $sliceStart = $this->gateway->now();
        $deadline = $this->pendingDeadline($task, $ctx, $sliceStart, (int) $p['timeout']);
        $state = 'unknown';

        while (true) {
            try {
                $state = strtolower($this->gateway->resources()['state']);
            } catch (\Throwable) {
                $state = 'unknown';
            }
            $ctx->setVar('last_state', $state);
            if ($state === $target) {
                $ctx->pending = null;
                $ctx->setVar('wait_timed_out', false);

                return 'Server reached state ' . $target;
            }
            $now = $this->gateway->now();
            if ($now >= $deadline) {
                $ctx->pending = null;
                $ctx->setVar('wait_timed_out', true);
                if ($p['on_timeout'] === 'continue') {
                    return 'Timed out waiting for state ' . $target . ' (last state ' . $state . '), continuing';
                }

                throw new \RuntimeException('Timed out waiting for state ' . $target . ' (last state ' . $state . ')');
            }
            if ($now - $sliceStart >= $this->sliceSeconds) {
                $ctx->pending = ['task_id' => (int) ($task['id'] ?? 0), 'deadline' => $deadline];
                throw new ScheduleStepDeferred($now + self::RETRY_SECONDS);
            }
            $this->gateway->sleep(max(1, min($this->pollSeconds, $deadline - $now)));
        }
    }

    /**
     * @param array<string, mixed> $p
     * @param array<string, string> $vars
     */
    private function waitForConsoleLine(array $p, array $task, ScheduleRunContext $ctx, array $vars): string
    {
        $pattern = ScheduleInterpolator::render((string) $p['pattern'], $vars);
        $regex = $p['mode'] === 'regex';
        $caseInsensitive = (bool) $p['case_insensitive'];
        if ($regex && !ScheduleConditions::isValidRegex($pattern)) {
            throw new \RuntimeException('Invalid regular expression');
        }
        $sliceStart = $this->gateway->now();
        $resuming = is_array($ctx->pending) && (int) ($ctx->pending['task_id'] ?? 0) === (int) ($task['id'] ?? 0);
        $deadline = $this->pendingDeadline($task, $ctx, $sliceStart, (int) $p['timeout']);

        $seen = $resuming && is_array($ctx->pending['seen'] ?? null) ? array_values(array_map('strval', $ctx->pending['seen'])) : null;
        $lines = $this->consoleLines();
        $candidates = $seen === null ? ($p['include_recent'] ? $lines : []) : self::newLines($seen, $lines);

        while (true) {
            foreach ($candidates as $line) {
                if ($regex) {
                    $matches = ScheduleConditions::regexMatch($pattern, $line, $caseInsensitive);
                    if ($matches === null) {
                        continue;
                    }
                    $ctx->setVar('match', (string) ($matches[0] ?? ''));
                    foreach ($matches as $key => $value) {
                        if (is_int($key) && $key > 0 && $key <= 20) {
                            $ctx->setVar('match_' . $key, (string) $value);
                        } elseif (is_string($key) && ScheduleSteps::isValidVariableName($key) && !in_array($key, ScheduleSteps::BUILTIN_VARIABLES, true)) {
                            $ctx->setVar($key, (string) $value);
                        }
                    }
                } else {
                    $found = $caseInsensitive ? mb_stripos($line, $pattern) !== false : str_contains($line, $pattern);
                    if (!$found) {
                        continue;
                    }
                    $ctx->setVar('match', $pattern);
                }
                $ctx->setVar('console_line', $line);
                $ctx->setVar('wait_timed_out', false);
                $ctx->pending = null;

                return 'Matched console line: ' . mb_substr($line, 0, 200);
            }

            $now = $this->gateway->now();
            if ($now >= $deadline) {
                $ctx->pending = null;
                $ctx->setVar('wait_timed_out', true);
                if ($p['on_timeout'] === 'continue') {
                    return 'No matching console line before the timeout, continuing';
                }

                throw new \RuntimeException('No matching console line before the timeout');
            }
            if ($now - $sliceStart >= $this->sliceSeconds) {
                $ctx->pending = ['task_id' => (int) ($task['id'] ?? 0), 'deadline' => $deadline, 'seen' => array_slice($lines, -100)];
                throw new ScheduleStepDeferred($now + self::RETRY_SECONDS);
            }
            $this->gateway->sleep(max(1, min($this->pollSeconds, $deadline - $now)));
            $previous = $lines;
            $lines = $this->consoleLines();
            $candidates = self::newLines($previous, $lines);
        }
    }

    /**
     * @return list<string>
     */
    private function consoleLines(): array
    {
        try {
            return array_values(array_map(static fn ($line): string => self::stripAnsi((string) $line), $this->gateway->consoleLines()));
        } catch (\Throwable) {
            return [];
        }
    }

    private function pendingDeadline(array $task, ScheduleRunContext $ctx, int $now, int $timeout): int
    {
        if (is_array($ctx->pending) && (int) ($ctx->pending['task_id'] ?? 0) === (int) ($task['id'] ?? 0) && isset($ctx->pending['deadline'])) {
            return (int) $ctx->pending['deadline'];
        }
        $ctx->pending = null;

        return $now + $timeout;
    }

    /**
     * Hidden file patterns of the subuser who set the step up, or null when nothing is hidden.
     */
    private function hiddenFiles(array $task): ?UserIgnoredFiles
    {
        if ($this->hiddenFilesFor === null) {
            return null;
        }
        $hidden = ($this->hiddenFilesFor)($task);

        return $hidden instanceof UserIgnoredFiles && !$hidden->isEmpty() ? $hidden : null;
    }

    /**
     * Refuse a path hidden from the step's creator. With $whole, a directory that holds a
     * hidden path is refused too (copying or deleting it would reach the hidden path).
     */
    private static function guardHidden(?UserIgnoredFiles $hidden, string $path, bool $whole = false): void
    {
        if ($hidden === null) {
            return;
        }
        if ($hidden->matches($path) || ($whole && $hidden->mayContainAnchored($path))) {
            throw new \RuntimeException(self::hiddenMessage($path));
        }
    }

    private static function hiddenMessage(string $path): string
    {
        return 'The path ' . $path . ' is hidden from the user who set up this step';
    }

    private static function dirname(string $path): string
    {
        $dir = str_replace('\\', '/', dirname($path));

        return $dir === '.' || $dir === '' ? '/' : $dir;
    }
}
