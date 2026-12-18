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

namespace App\Plugins;

use App\App;
use App\Chat\Database;
use App\Helpers\ApiResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs a builder logic graph. Generated plugins call this at request, event,
 * or cron time so the same node behaviour is shared with the builder test run.
 */
class PluginGraphRuntime
{
    public const ENTRY_TYPES = ['route_request', 'panel_event', 'cron_tick', 'cli_start', 'button_click', 'server_event'];
    public const PUBLIC_BLOCKED_TYPES = [
        'settings_write',
        'db_insert',
        'db_update',
        'db_delete',
        'console',
        'cli_message',
        'cli_table',
        'file_list',
        'file_pull',
        'file_write',
        'file_delete',
        'file_read',
        'file_mkdir',
        'file_rename',
        'file_copy',
        'file_compress',
        'file_decompress',
        'file_search',
        'server_power',
        'backup_create',
        'backup_restore',
        'backup_delete',
        'schedule_list',
        'schedule_create',
        'schedule_delete',
        'server_db_list',
        'server_db_create',
        'server_db_delete',
        'firewall_list',
        'firewall_create',
        'firewall_delete',
        'proxy_create',
        'proxy_delete',
        'modrinth_search',
        'modrinth_versions',
        'modrinth_install',
        'custom_php',
        'mail',
    ];

    /** @var list<string> */
    private const ACTION_TYPES = [
        'branch', 'switch', 'sequence', 'for_each', 'try_catch', 'retry', 'json_response', 'return_value',
        'log', 'cli_message', 'cli_table', 'settings_write', 'db_insert', 'db_update', 'db_delete', 'http_request', 'console',
        'file_list', 'file_pull', 'file_write', 'file_delete', 'file_read', 'file_mkdir', 'file_rename',
        'file_copy', 'file_compress', 'file_decompress', 'file_search', 'server_power',
        'backup_create', 'backup_restore', 'backup_delete', 'schedule_list', 'schedule_create', 'schedule_delete',
        'server_db_list', 'server_db_create', 'server_db_delete', 'firewall_list', 'firewall_create', 'firewall_delete',
        'proxy_create', 'proxy_delete', 'modrinth_search', 'modrinth_versions', 'modrinth_install', 'custom_php',
        'mail', 'emit_event', 'call_graph',
    ];

    /** @var array<string, mixed> */
    private array $nodes = [];

    /** @var array<string, list<array{source: string, sourceHandle: string, target: string, targetHandle: string}>> */
    private array $outgoing = [];

    /** @var array<string, array{source: string, sourceHandle: string, target: string, targetHandle: string}> */
    private array $incoming = [];

    /** @var array<string, mixed> */
    private array $values = [];

    /** @var array<string, mixed> */
    private array $vars = [];

    /** @var list<array<string, mixed>> */
    private array $traceLog = [];

    private mixed $result = null;

    private mixed $response = null;

    private bool $stopped = false;

    private int $steps = 0;

    /**
     * @param array<string, mixed> $graph
     * @param array<string, mixed> $ctx
     */
    private function __construct(
        private readonly string $plugin,
        private readonly array $graph,
        private readonly array $ctx,
        private readonly bool $trace,
    ) {
        foreach ($graph['nodes'] ?? [] as $node) {
            if (!is_array($node) || !is_string($node['id'] ?? null) || $node['id'] === '') {
                continue;
            }
            $this->nodes[$node['id']] = $node;
        }
        foreach ($graph['edges'] ?? [] as $edge) {
            if (!is_array($edge)) {
                continue;
            }
            $source = (string) ($edge['source'] ?? '');
            $target = (string) ($edge['target'] ?? '');
            $sourceHandle = (string) ($edge['sourceHandle'] ?? 'value');
            $targetHandle = (string) ($edge['targetHandle'] ?? 'value');
            if ($source === '' || $target === '') {
                continue;
            }
            $record = [
                'source' => $source,
                'sourceHandle' => $sourceHandle,
                'target' => $target,
                'targetHandle' => $targetHandle,
            ];
            $this->outgoing[$source . "\0" . $sourceHandle][] = $record;
            $this->incoming[$target . "\0" . $targetHandle] = $record;
        }
    }

    /**
     * @param array<string, mixed> $graph
     * @param array<string, mixed> $ctx
     *
     * @return array{result: mixed, trace: list<array<string, mixed>>, error: ?string, response: mixed}
     */
    public static function run(string $plugin, array $graph, array $ctx = [], bool $trace = false): array
    {
        $engine = new self($plugin, $graph, $ctx, $trace);

        return $engine->execute();
    }

    /**
     * Normalize plugin event listener args into a payload object graphs can read.
     * FeatherPanel emits named arrays, but PluginEvents reindexes them positionally.
     */
    public static function eventPayload(mixed $args): mixed
    {
        if (!is_array($args)) {
            return $args;
        }
        if (!array_is_list($args)) {
            return $args;
        }
        $out = ['args' => $args];
        foreach ($args as $index => $value) {
            $out[$index] = $value;
        }
        if (isset($args[0]) && is_string($args[0])) {
            $out['user_uuid'] = $args[0];
        }
        if (isset($args[1]) && is_string($args[1])) {
            $out['server_uuid'] = $args[1];
        }
        if (isset($args[2]) && (is_string($args[2]) || is_int($args[2]))) {
            $out['action'] = $args[2];
        }

        return $out;
    }

    /**
     * Best-effort server uuid / uuidShort from event listener args.
     */
    public static function eventServer(mixed $args): ?string
    {
        if (!is_array($args)) {
            return null;
        }
        foreach (['server_uuid', 'uuidShort', 'server', 'uuid'] as $key) {
            if (isset($args[$key]) && is_string($args[$key]) && $args[$key] !== '') {
                return $args[$key];
            }
        }
        if (isset($args[1]) && is_string($args[1]) && $args[1] !== '') {
            return $args[1];
        }

        return null;
    }

    /**
     * @return array{result: mixed, trace: list<array<string, mixed>>, error: ?string, response: mixed}
     */
    private function execute(): array
    {
        try {
            $entries = $this->entryNodes();
            if ($entries === []) {
                throw new \RuntimeException('The graph has no start node.');
            }
            foreach ($entries as $id) {
                $this->seedEntry($id);
                $this->runExec($id);
            }
        } catch (\Throwable $e) {
            return [
                'result' => $this->result,
                'trace' => $this->traceLog,
                'error' => $e->getMessage(),
                'response' => $this->response,
            ];
        }

        return [
            'result' => $this->result,
            'trace' => $this->traceLog,
            'error' => null,
            'response' => $this->response,
        ];
    }

    /**
     * @return list<string>
     */
    private function entryNodes(): array
    {
        $ids = [];
        $wanted = $this->ctx['entry'] ?? null;
        foreach ($this->nodes as $id => $node) {
            $type = (string) ($node['type'] ?? '');
            if (!in_array($type, self::ENTRY_TYPES, true)) {
                continue;
            }
            if (is_string($wanted) && $wanted !== '' && $type !== $wanted) {
                continue;
            }
            $ids[] = $id;
        }

        return $ids;
    }

    private function seedEntry(string $id): void
    {
        $type = (string) ($this->nodes[$id]['type'] ?? '');
        $request = $this->ctx['request'] ?? null;
        $seed = [];
        if ($type === 'route_request' && $request instanceof Request) {
            $seed = [
                'request' => $request,
                'method' => $request->getMethod(),
                'path' => $request->getPathInfo(),
                'query' => $request->query->all(),
                'body' => json_decode((string) $request->getContent(), true),
                'user' => $this->ctx['user'] ?? null,
                'server' => $this->ctx['server'] ?? null,
            ];
        } elseif ($type === 'panel_event' || $type === 'server_event' || $type === 'button_click') {
            $seed = [
                'event' => $this->ctx['event'] ?? $type,
                'payload' => $this->ctx['payload'] ?? ($this->ctx['args'] ?? null),
                'server' => $this->ctx['server'] ?? null,
            ];
        } elseif ($type === 'cron_tick') {
            $seed = [
                'now' => $this->ctx['now'] ?? gmdate('c'),
            ];
        } elseif ($type === 'cli_start') {
            $seed = [
                'args' => is_array($this->ctx['args'] ?? null) ? $this->ctx['args'] : [],
            ];
        }
        foreach ($seed as $pin => $value) {
            $this->values[$id . "\0" . $pin] = $value;
        }
        $this->record($id, $type, $seed, $seed, null);
    }

    private function runExec(string $id): void
    {
        if ($this->stopped || !isset($this->nodes[$id])) {
            return;
        }
        if ($this->steps++ > 500) {
            throw new \RuntimeException('The graph stopped after 500 steps.');
        }
        $node = $this->nodes[$id];
        $type = (string) ($node['type'] ?? '');
        $data = is_array($node['data'] ?? null) ? $node['data'] : [];

        if (in_array($type, self::ENTRY_TYPES, true)) {
            $this->follow($id, 'exec');

            return;
        }

        try {
            $outputs = $this->apply($id, $type, $data);
            foreach ($outputs['pins'] as $pin => $value) {
                $this->values[$id . "\0" . $pin] = $value;
            }
            $this->record($id, $type, $outputs['inputs'], $outputs['pins'], null);
            if ($this->stopped) {
                return;
            }
            foreach ($outputs['next'] as $handle) {
                $this->follow($id, $handle);
            }
        } catch (\Throwable $e) {
            $this->record($id, $type, [], [], $e->getMessage());
            throw $e;
        }
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array{pins: array<string, mixed>, inputs: array<string, mixed>, next: list<string>}
     */
    private function apply(string $id, string $type, array $data): array
    {
        $in = [];
        $pins = [];
        $next = ['exec'];

        switch ($type) {
            case 'branch':
                $in['condition'] = $this->input($id, 'condition', $data['condition'] ?? false);
                $next = $this->truthy($in['condition']) ? ['true'] : ['false'];
                $pins['value'] = $in['condition'];
                break;
            case 'switch':
                $in['value'] = $this->input($id, 'value', $data['value'] ?? null);
                $cases = is_array($data['cases'] ?? null) ? $data['cases'] : [];
                $matched = 'default';
                foreach ($cases as $i => $case) {
                    if ((string) $in['value'] === (string) $case) {
                        $matched = 'case_' . $i;
                        break;
                    }
                }
                $next = [$matched];
                $pins['value'] = $in['value'];
                break;
            case 'sequence':
                $count = max(1, min(8, (int) ($data['count'] ?? 2)));
                $next = [];
                for ($i = 1; $i <= $count; ++$i) {
                    $next[] = 'then' . $i;
                }
                break;
            case 'for_each':
                $in['items'] = $this->input($id, 'items', $data['items'] ?? []);
                $items = is_array($in['items']) ? array_values($in['items']) : [];
                foreach ($items as $index => $item) {
                    if ($this->stopped) {
                        break;
                    }
                    $this->values[$id . "\0" . 'item'] = $item;
                    $this->values[$id . "\0" . 'index'] = $index;
                    $this->follow($id, 'body');
                }
                $pins['count'] = count($items);
                $next = ['done'];
                break;
            case 'try_catch':
                try {
                    $this->follow($id, 'try');
                } catch (\Throwable $e) {
                    $pins['error'] = $e->getMessage();
                    $this->values[$id . "\0" . 'error'] = $e->getMessage();
                    $this->follow($id, 'catch');
                }
                $next = ['exec'];
                break;
            case 'retry':
                $attempts = max(1, min(10, (int) ($data['attempts'] ?? 3)));
                $last = null;
                for ($i = 1; $i <= $attempts; ++$i) {
                    try {
                        $this->follow($id, 'body');
                        $last = null;
                        break;
                    } catch (\Throwable $e) {
                        $last = $e;
                    }
                }
                if ($last instanceof \Throwable) {
                    throw $last;
                }
                $next = ['exec'];
                break;
            case 'literal':
                $pins['value'] = $this->literalValue($data);
                $next = [];
                break;
            case 'var_get':
                $name = (string) ($data['name'] ?? '');
                $in['name'] = $name;
                $pins['value'] = $this->vars[$name] ?? ($this->ctx['vars'][$name] ?? null);
                $next = [];
                break;
            case 'var_set':
                $name = (string) ($data['name'] ?? '');
                $in['name'] = $name;
                $in['value'] = $this->input($id, 'value', $data['value'] ?? null);
                $this->vars[$name] = $in['value'];
                $pins['value'] = $in['value'];
                break;
            case 'compare':
                $in['a'] = $this->input($id, 'a', $data['a'] ?? null);
                $in['b'] = $this->input($id, 'b', $data['b'] ?? null);
                $op = (string) ($data['op'] ?? 'eq');
                $pins['value'] = $this->compare($op, $in['a'], $in['b']);
                $next = [];
                break;
            case 'math':
                $in['a'] = $this->input($id, 'a', $data['a'] ?? 0);
                $in['b'] = $this->input($id, 'b', $data['b'] ?? 0);
                $op = (string) ($data['op'] ?? 'add');
                $pins['value'] = $this->math($op, $in['a'], $in['b']);
                $next = [];
                break;
            case 'string_op':
                $in['a'] = (string) $this->input($id, 'a', $data['a'] ?? '');
                $in['b'] = (string) $this->input($id, 'b', $data['b'] ?? '');
                $op = (string) ($data['op'] ?? 'concat');
                $pins['value'] = $this->stringOp($op, $in['a'], $in['b']);
                $next = [];
                break;
            case 'array_op':
                $in['items'] = $this->input($id, 'items', $data['items'] ?? []);
                $in['value'] = $this->input($id, 'value', $data['value'] ?? null);
                $op = (string) ($data['op'] ?? 'length');
                $pins['value'] = $this->arrayOp($op, $in['items'], $in['value']);
                $next = [];
                break;
            case 'object_op':
                $in['object'] = $this->input($id, 'object', $data['object'] ?? []);
                $in['key'] = (string) $this->input($id, 'key', $data['key'] ?? ($data['path'] ?? ''));
                $op = (string) ($data['op'] ?? 'get');
                $pins['value'] = $this->objectOp($op, $in['object'], $in['key'], $this->input($id, 'value', $data['value'] ?? null));
                $next = [];
                break;
            case 'log':
                $in['message'] = (string) $this->input($id, 'message', $data['message'] ?? '');
                try {
                    App::getInstance(true)->getLogger()->info($this->plugin . ': ' . $in['message']);
                } catch (\Throwable $e) {
                }
                $pins['value'] = $in['message'];
                break;
            case 'cli_message':
                $text = (string) $this->input($id, 'text', $data['text'] ?? ($data['message'] ?? ''));
                $color = preg_replace('/[^0-9a-fA-FrRlLmMnNoOkK]/', '', (string) ($data['color'] ?? '')) ?? '';
                if ($color !== '' && $text !== '' && !str_contains($text, '&')) {
                    $text = '&' . $color[0] . $text;
                }
                $in = ['text' => $text, 'color' => $color];
                $this->cliSend($text !== '' ? $text : '&7');
                $pins['value'] = $text;
                break;
            case 'cli_table':
                $rows = $this->input($id, 'rows', $data['rows'] ?? []);
                $title = (string) ($data['title'] ?? '');
                $columnsRaw = (string) ($data['columns'] ?? '');
                $in = ['rows' => $rows, 'title' => $title, 'columns' => $columnsRaw];
                $pins['value'] = $this->cliTable(is_array($rows) ? $rows : [], $columnsRaw, $title);
                break;
            case 'settings_read':
                $key = (string) $this->input($id, 'key', $data['key'] ?? '');
                $in['key'] = $key;
                $values = PluginSettings::getSettingValues($this->plugin);
                $pins['value'] = $key === '' ? $values : ($values[$key] ?? null);
                $next = [];
                break;
            case 'settings_write':
                $key = (string) $this->input($id, 'key', $data['key'] ?? '');
                $value = $this->input($id, 'value', $data['value'] ?? '');
                $in = ['key' => $key, 'value' => $value];
                if ($key !== '') {
                    PluginSettings::setSetting($this->plugin, $key, is_scalar($value) || $value === null ? (string) $value : json_encode($value));
                }
                $pins['value'] = $value;
                break;
            case 'db_list':
                $table = (string) ($data['table'] ?? '');
                $limit = max(1, min(500, (int) $this->input($id, 'limit', $data['limit'] ?? 50)));
                $in = ['table' => $table, 'limit' => $limit];
                $pins['value'] = $this->dbList($table, $limit);
                $next = [];
                break;
            case 'db_insert':
                $table = (string) ($data['table'] ?? '');
                $row = $this->input($id, 'row', $data['row'] ?? []);
                $in = ['table' => $table, 'row' => $row];
                $pins['value'] = $this->dbInsert($table, is_array($row) ? $row : []);
                break;
            case 'http_request':
                $url = (string) $this->input($id, 'url', $data['url'] ?? '');
                $method = strtoupper((string) ($data['method'] ?? 'GET'));
                $body = $this->input($id, 'body', $data['body'] ?? null);
                $headers = $this->input($id, 'headers', $data['headers'] ?? []);
                $authSetting = (string) ($data['auth_setting'] ?? '');
                $in = ['url' => $url, 'method' => $method, 'body' => $body, 'headers' => $headers, 'auth_setting' => $authSetting];
                $pins['value'] = $this->http($url, $method, $body, is_array($headers) ? $headers : [], $authSetting);
                break;
            case 'console':
                $command = (string) $this->input($id, 'command', $data['command'] ?? '');
                $in['command'] = $command;
                $pins['value'] = $this->console($command);
                break;
            case 'file_list':
                $path = (string) $this->input($id, 'path', $data['path'] ?? '/');
                if (trim($path) === '') {
                    $path = (string) ($data['path'] ?? '/');
                }
                $in['path'] = $path;
                $pins['value'] = $this->fileList($path);
                break;
            case 'file_pull':
                $url = (string) $this->input($id, 'url', $data['url'] ?? '');
                $root = (string) $this->input($id, 'root', $data['root'] ?? '/');
                if (trim($root) === '') {
                    $root = (string) ($data['root'] ?? '/');
                }
                $fileName = (string) $this->input($id, 'file_name', $data['file_name'] ?? '');
                $in = ['url' => $url, 'root' => $root, 'file_name' => $fileName];
                $pins['value'] = $this->filePull($url, $root, $fileName !== '' ? $fileName : null);
                break;
            case 'file_write':
                $path = (string) $this->input($id, 'path', $data['path'] ?? '');
                if (trim($path) === '') {
                    $path = (string) ($data['path'] ?? '');
                }
                $content = $this->input($id, 'content', $data['content'] ?? '');
                $in = ['path' => $path, 'content' => $content];
                $pins['value'] = $this->fileWrite($path, is_scalar($content) || $content === null ? (string) $content : json_encode($content));
                break;
            case 'file_delete':
                $root = (string) $this->input($id, 'root', $data['root'] ?? '/');
                if (trim($root) === '') {
                    $root = (string) ($data['root'] ?? '/');
                }
                $files = $this->input($id, 'files', $data['files'] ?? []);
                $in = ['root' => $root, 'files' => $files];
                $pins['value'] = $this->fileDelete($root, $files);
                break;
            case 'file_read':
                $path = (string) $this->input($id, 'path', $data['path'] ?? '');
                if (trim($path) === '') {
                    $path = (string) ($data['path'] ?? '');
                }
                $in['path'] = $path;
                $pins['value'] = $this->fileRead($path);
                break;
            case 'file_mkdir':
                $path = (string) $this->input($id, 'path', $data['path'] ?? '/');
                $name = (string) $this->input($id, 'name', $data['name'] ?? '');
                if (trim($path) === '') {
                    $path = (string) ($data['path'] ?? '/');
                }
                $in = ['path' => $path, 'name' => $name];
                $pins['value'] = $this->fileMkdir($path, $name);
                break;
            case 'file_rename':
                $root = (string) $this->input($id, 'root', $data['root'] ?? '/');
                $from = (string) $this->input($id, 'from', $data['from'] ?? '');
                $to = (string) $this->input($id, 'to', $data['to'] ?? '');
                if (trim($root) === '') {
                    $root = (string) ($data['root'] ?? '/');
                }
                $in = ['root' => $root, 'from' => $from, 'to' => $to];
                $pins['value'] = $this->fileRename($root, $from, $to);
                break;
            case 'file_copy':
                $source = (string) $this->input($id, 'source', $data['source'] ?? '');
                $destination = (string) $this->input($id, 'destination', $data['destination'] ?? '/');
                $name = (string) $this->input($id, 'name', $data['name'] ?? '');
                $in = ['source' => $source, 'destination' => $destination, 'name' => $name];
                $pins['value'] = $this->fileCopy($source, $destination, $name !== '' ? $name : null);
                break;
            case 'file_compress':
                $root = (string) $this->input($id, 'root', $data['root'] ?? '/');
                $files = $this->input($id, 'files', $data['files'] ?? []);
                $name = (string) $this->input($id, 'name', $data['name'] ?? '');
                $extension = (string) ($data['extension'] ?? 'tar.gz');
                if (trim($root) === '') {
                    $root = (string) ($data['root'] ?? '/');
                }
                $in = ['root' => $root, 'files' => $files, 'name' => $name, 'extension' => $extension];
                $pins['value'] = $this->fileCompress($root, $files, $name, $extension);
                break;
            case 'file_decompress':
                $root = (string) $this->input($id, 'root', $data['root'] ?? '/');
                $file = (string) $this->input($id, 'file', $data['file'] ?? '');
                if (trim($root) === '') {
                    $root = (string) ($data['root'] ?? '/');
                }
                $in = ['root' => $root, 'file' => $file];
                $pins['value'] = $this->fileDecompress($root, $file);
                break;
            case 'file_search':
                $query = (string) $this->input($id, 'query', $data['query'] ?? '');
                $directory = (string) $this->input($id, 'directory', $data['directory'] ?? '/');
                if (trim($directory) === '') {
                    $directory = (string) ($data['directory'] ?? '/');
                }
                $in = ['query' => $query, 'directory' => $directory];
                $pins['value'] = $this->fileSearch($query, $directory);
                break;
            case 'server_power':
                $action = (string) $this->input($id, 'action', $data['action'] ?? '');
                $in['action'] = $action;
                $pins['value'] = $this->serverPower($action);
                break;
            case 'backup_create':
                $name = (string) $this->input($id, 'name', $data['name'] ?? 'Builder backup');
                $in['name'] = $name;
                $pins['value'] = $this->backupCreate($name);
                break;
            case 'backup_restore':
                $backupUuid = (string) $this->input($id, 'backup_uuid', $data['backup_uuid'] ?? '');
                $in['backup_uuid'] = $backupUuid;
                $pins['value'] = $this->backupRestore($backupUuid);
                break;
            case 'backup_delete':
                $backupUuid = (string) $this->input($id, 'backup_uuid', $data['backup_uuid'] ?? '');
                $in['backup_uuid'] = $backupUuid;
                $pins['value'] = $this->backupDelete($backupUuid);
                break;
            case 'schedule_list':
                $pins['value'] = $this->scheduleList();
                break;
            case 'schedule_create':
                $name = (string) $this->input($id, 'name', $data['name'] ?? 'Builder schedule');
                $cron = (string) $this->input($id, 'cron', $data['cron'] ?? '0 * * * *');
                $in = ['name' => $name, 'cron' => $cron];
                $pins['value'] = $this->scheduleCreate($name, $cron);
                break;
            case 'schedule_delete':
                $scheduleId = (int) $this->input($id, 'schedule_id', $data['schedule_id'] ?? 0);
                $in['schedule_id'] = $scheduleId;
                $pins['value'] = $this->scheduleDelete($scheduleId);
                break;
            case 'server_db_list':
                $pins['value'] = $this->serverDbList();
                break;
            case 'server_db_create':
                $name = (string) $this->input($id, 'name', $data['name'] ?? '');
                $in['name'] = $name;
                $pins['value'] = $this->serverDbCreate($name);
                break;
            case 'server_db_delete':
                $databaseId = (int) $this->input($id, 'database_id', $data['database_id'] ?? 0);
                $in['database_id'] = $databaseId;
                $pins['value'] = $this->serverDbDelete($databaseId);
                break;
            case 'firewall_list':
                $pins['value'] = $this->firewallList();
                break;
            case 'firewall_create':
                $rule = $this->input($id, 'rule', $data['rule'] ?? []);
                $in['rule'] = $rule;
                $pins['value'] = $this->firewallCreate(is_array($rule) ? $rule : []);
                break;
            case 'firewall_delete':
                $ruleId = (int) $this->input($id, 'rule_id', $data['rule_id'] ?? 0);
                $in['rule_id'] = $ruleId;
                $pins['value'] = $this->firewallDelete($ruleId);
                break;
            case 'proxy_create':
                $config = $this->input($id, 'config', $data['config'] ?? []);
                $in['config'] = $config;
                $pins['value'] = $this->proxyCreate(is_array($config) ? $config : []);
                break;
            case 'proxy_delete':
                $domain = (string) $this->input($id, 'domain', $data['domain'] ?? '');
                $port = (string) $this->input($id, 'port', $data['port'] ?? '');
                $in = ['domain' => $domain, 'port' => $port];
                $pins['value'] = $this->proxyDelete($domain, $port);
                break;
            case 'db_get':
                $table = (string) ($data['table'] ?? '');
                $rowId = (int) $this->input($id, 'id', $data['id'] ?? 0);
                $in = ['table' => $table, 'id' => $rowId];
                $pins['value'] = $this->dbGet($table, $rowId);
                $next = [];
                break;
            case 'db_update':
                $table = (string) ($data['table'] ?? '');
                $rowId = (int) $this->input($id, 'id', $data['id'] ?? 0);
                $row = $this->input($id, 'row', $data['row'] ?? []);
                $in = ['table' => $table, 'id' => $rowId, 'row' => $row];
                $pins['value'] = $this->dbUpdate($table, $rowId, is_array($row) ? $row : []);
                break;
            case 'db_delete':
                $table = (string) ($data['table'] ?? '');
                $rowId = (int) $this->input($id, 'id', $data['id'] ?? 0);
                $in = ['table' => $table, 'id' => $rowId];
                $pins['value'] = $this->dbDeleteRow($table, $rowId);
                break;
            case 'db_query':
                $table = (string) ($data['table'] ?? '');
                $column = (string) $this->input($id, 'column', $data['column'] ?? '');
                $equals = $this->input($id, 'equals', $data['equals'] ?? null);
                $limit = max(1, min(500, (int) $this->input($id, 'limit', $data['limit'] ?? 50)));
                $in = ['table' => $table, 'column' => $column, 'equals' => $equals, 'limit' => $limit];
                $pins['value'] = $this->dbQuery($table, $column, $equals, $limit);
                $next = [];
                break;
            case 'modrinth_search':
                $query = (string) $this->input($id, 'query', $data['query'] ?? '');
                $page = max(1, (int) $this->input($id, 'page', $data['page'] ?? 1));
                $pageSize = max(1, min(50, (int) $this->input($id, 'page_size', $data['page_size'] ?? ($data['limit'] ?? 25))));
                $loader = (string) $this->input($id, 'loader', $data['loader'] ?? '');
                $gameVersion = (string) $this->input($id, 'game_version', $data['game_version'] ?? '');
                $in = [
                    'query' => $query,
                    'page' => $page,
                    'page_size' => $pageSize,
                    'loader' => $loader,
                    'game_version' => $gameVersion,
                ];
                $pins['value'] = $this->modrinthSearch($query, $page, $pageSize, $loader, $gameVersion);
                break;
            case 'modrinth_versions':
                $projectId = (string) $this->input($id, 'project_id', $data['project_id'] ?? '');
                $loader = (string) $this->input($id, 'loader', $data['loader'] ?? '');
                $gameVersion = (string) $this->input($id, 'game_version', $data['game_version'] ?? '');
                $in = ['project_id' => $projectId, 'loader' => $loader, 'game_version' => $gameVersion];
                $pins['value'] = $this->modrinthVersions($projectId, $loader, $gameVersion);
                break;
            case 'modrinth_install':
                $versionId = (string) $this->input($id, 'version_id', $data['version_id'] ?? '');
                $root = (string) $this->input($id, 'root', $data['root'] ?? '/plugins');
                if (trim($root) === '') {
                    $root = (string) ($data['root'] ?? '/plugins');
                }
                $in = ['version_id' => $versionId, 'root' => $root];
                $pins['value'] = $this->modrinthInstall($versionId, $root);
                break;
            case 'custom_php':
                $code = (string) ($data['code'] ?? '');
                $input = $this->input($id, 'input', $data['input'] ?? null);
                $in = ['code' => $code, 'input' => $input];
                $pins['value'] = $this->customPhp($code, $input);
                break;
            case 'mail':
                $in['to'] = (string) $this->input($id, 'to', $data['to'] ?? '');
                $in['subject'] = (string) $this->input($id, 'subject', $data['subject'] ?? '');
                $in['body'] = (string) $this->input($id, 'body', $data['body'] ?? '');
                try {
                    App::getInstance(true)->getLogger()->info($this->plugin . ' mail: ' . $in['subject'] . ' -> ' . $in['to']);
                } catch (\Throwable $e) {
                }
                $pins['value'] = true;
                break;
            case 'emit_event':
                $event = (string) $this->input($id, 'event', $data['event'] ?? '');
                $payload = $this->input($id, 'payload', $data['payload'] ?? []);
                $in = ['event' => $event, 'payload' => $payload];
                if ($event !== '') {
                    PluginEvents::getInstance()->emit($event, is_array($payload) ? $payload : ['value' => $payload]);
                }
                $pins['value'] = $payload;
                break;
            case 'call_graph':
                $graphId = (string) ($data['graph_id'] ?? '');
                $input = $this->input($id, 'input', $data['input'] ?? null);
                $in = ['graph_id' => $graphId, 'input' => $input];
                if ($graphId === '') {
                    throw new \RuntimeException('call_graph requires a graph_id.');
                }
                $graphs = is_array($this->ctx['graphs'] ?? null) ? $this->ctx['graphs'] : [];
                $target = is_array($graphs[$graphId] ?? null) ? $graphs[$graphId] : null;
                if ($target === null) {
                    throw new \RuntimeException('Logic graph "' . $graphId . '" was not found.');
                }
                $stack = is_array($this->ctx['call_stack'] ?? null) ? $this->ctx['call_stack'] : [];
                if (in_array($graphId, $stack, true)) {
                    throw new \RuntimeException('Recursive call_graph to "' . $graphId . '" is not allowed.');
                }
                $depth = (int) ($this->ctx['call_depth'] ?? 0);
                if ($depth >= 8) {
                    throw new \RuntimeException('call_graph depth limit (8) exceeded.');
                }
                $childCtx = $this->ctx;
                $childCtx['call_depth'] = $depth + 1;
                $childCtx['call_stack'] = array_values([...$stack, $graphId]);
                $childCtx['payload'] = $input;
                $childCtx['args'] = is_array($input) ? $input : ['value' => $input];
                unset($childCtx['entry']);
                $run = self::run($this->plugin, $target, $childCtx, $this->trace);
                if ($this->trace) {
                    foreach ($run['trace'] as $step) {
                        $this->traceLog[] = $step;
                    }
                }
                if ($run['error'] !== null) {
                    throw new \RuntimeException((string) $run['error']);
                }
                if ($run['response'] !== null) {
                    $this->response = $run['response'];
                }
                $pins['value'] = $run['result'];
                break;
            case 'json_response':
                $payload = $this->input($id, 'data', $data['data'] ?? ($data['value'] ?? []));
                $message = (string) $this->input($id, 'message', $data['message'] ?? 'OK');
                $status = max(100, min(599, (int) ($data['status'] ?? 200)));
                $in = ['data' => $payload, 'message' => $message, 'status' => $status];
                $this->response = $status >= 400
                    ? ApiResponse::error($message, 'PLUGIN_GRAPH_ERROR', $status)
                    : ApiResponse::success(is_array($payload) ? $payload : ['value' => $payload], $message, $status);
                $this->result = $payload;
                $this->stopped = true;
                $pins['value'] = $payload;
                $next = [];
                break;
            case 'return_value':
                $this->result = $this->input($id, 'value', $data['value'] ?? null);
                $pins['value'] = $this->result;
                $this->stopped = true;
                $next = [];
                break;
            case 'comment':
                $next = [];
                break;
            default:
                throw new \RuntimeException('Unknown graph node type: ' . $type);
        }

        return ['pins' => $pins, 'inputs' => $in, 'next' => $next];
    }

    private function follow(string $id, string $handle): void
    {
        foreach ($this->outgoing[$id . "\0" . $handle] ?? [] as $edge) {
            if ($this->stopped) {
                return;
            }
            $this->runExec($edge['target']);
        }
    }

    private function input(string $id, string $pin, mixed $fallback): mixed
    {
        $edge = $this->incoming[$id . "\0" . $pin] ?? null;
        if ($edge === null) {
            return $fallback;
        }
        $key = $edge['source'] . "\0" . $edge['sourceHandle'];
        if (array_key_exists($key, $this->values)) {
            return $this->values[$key];
        }
        $source = $this->nodes[$edge['source']] ?? null;
        if (is_array($source) && !in_array((string) ($source['type'] ?? ''), self::ENTRY_TYPES, true)) {
            // Evaluate a data node that has not run yet.
            if (!in_array((string) ($source['type'] ?? ''), self::ACTION_TYPES, true)) {
                $this->runExec($edge['source']);
            }
        }
        if (array_key_exists($key, $this->values)) {
            return $this->values[$key];
        }

        return $fallback;
    }

    /**
     * @param array<string, mixed> $inputs
     * @param array<string, mixed> $outputs
     */
    private function record(string $id, string $type, array $inputs, array $outputs, ?string $error): void
    {
        if (!$this->trace) {
            return;
        }
        $this->traceLog[] = [
            'id' => $id,
            'type' => $type,
            'inputs' => $this->summarize($inputs),
            'outputs' => $this->summarize($outputs),
            'error' => $error,
        ];
    }

    /**
     * @param array<string, mixed> $values
     *
     * @return array<string, mixed>
     */
    private function summarize(array $values): array
    {
        $out = [];
        foreach ($values as $key => $value) {
            if ($value instanceof Request || $value instanceof Response) {
                $out[$key] = '[request]';
                continue;
            }
            if (is_object($value)) {
                $out[$key] = '[object ' . $value::class . ']';
                continue;
            }
            $out[$key] = $value;
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function literalValue(array $data): mixed
    {
        $kind = (string) ($data['kind'] ?? 'string');
        $raw = $data['value'] ?? '';

        return match ($kind) {
            'number' => is_numeric($raw) ? $raw + 0 : 0,
            'boolean' => $this->truthy($raw),
            'json' => is_string($raw) ? (json_decode($raw, true) ?? $raw) : $raw,
            default => $raw,
        };
    }

    private function truthy(mixed $value): bool
    {
        if (is_string($value)) {
            return !in_array(strtolower($value), ['', '0', 'false', 'no', 'off', 'null'], true);
        }

        return (bool) $value;
    }

    private function compare(string $op, mixed $a, mixed $b): bool
    {
        return match ($op) {
            'neq' => $a != $b,
            'gt' => $a > $b,
            'gte' => $a >= $b,
            'lt' => $a < $b,
            'lte' => $a <= $b,
            'contains' => is_string($a) && is_string($b) && str_contains($a, $b),
            default => $a == $b,
        };
    }

    private function math(string $op, mixed $a, mixed $b): float | int
    {
        $x = is_numeric($a) ? $a + 0 : 0;
        $y = is_numeric($b) ? $b + 0 : 0;

        return match ($op) {
            'sub' => $x - $y,
            'mul' => $x * $y,
            'div' => $y == 0 ? 0 : $x / $y,
            'mod' => $y == 0 ? 0 : $x % $y,
            default => $x + $y,
        };
    }

    private function stringOp(string $op, string $a, string $b): string | int
    {
        return match ($op) {
            'upper' => strtoupper($a),
            'lower' => strtolower($a),
            'trim' => trim($a),
            'replace' => str_replace($b, '', $a),
            'length' => strlen($a),
            default => $a . $b,
        };
    }

    private function arrayOp(string $op, mixed $items, mixed $value): mixed
    {
        $list = is_array($items) ? array_values($items) : [];

        return match ($op) {
            'get' => $list[(int) $value] ?? null,
            'push' => array_merge($list, [$value]),
            'join' => implode(is_string($value) ? $value : ',', $list),
            'first' => $list[0] ?? null,
            'last' => $list === [] ? null : $list[count($list) - 1],
            default => count($list),
        };
    }

    private function objectOp(string $op, mixed $object, string $key, mixed $value): mixed
    {
        $data = is_array($object) ? $object : [];

        return match ($op) {
            'set' => array_merge($data, [$key => $value]),
            'keys' => array_keys($data),
            'has' => array_key_exists($key, $data),
            default => $data[$key] ?? null,
        };
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function dbList(string $table, int $limit): array
    {
        $name = $this->tableName($table);
        if ($name === null) {
            return [];
        }
        $stmt = Database::getPdoConnection()->query('SELECT * FROM `' . $name . '` ORDER BY `id` DESC LIMIT ' . $limit);
        if ($stmt === false) {
            return [];
        }
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        return $rows;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function dbInsert(string $table, array $row): int
    {
        $name = $this->tableName($table);
        $columns = $this->tableColumns($table);
        if ($name === null || $columns === []) {
            return 0;
        }
        $fields = [];
        $params = [];
        foreach ($columns as $column) {
            if (array_key_exists($column, $row)) {
                $fields[] = '`' . $column . '`';
                $params[':' . $column] = $row[$column];
            }
        }
        if ($fields === []) {
            return 0;
        }
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('INSERT INTO `' . $name . '` (' . implode(', ', $fields) . ') VALUES (' . implode(', ', array_keys($params)) . ')');
        $stmt->execute($params);

        return (int) $pdo->lastInsertId();
    }

    private function tableName(string $table): ?string
    {
        if (preg_match('/^[a-z][a-z0-9_]{0,47}$/', $table) !== 1) {
            return null;
        }
        $allowed = $this->ctx['tables'] ?? [];
        if (is_array($allowed) && $allowed !== [] && !in_array($table, $allowed, true)) {
            return null;
        }

        return 'featherpanel_' . $this->plugin . '_' . $table;
    }

    /**
     * @return list<string>
     */
    private function tableColumns(string $table): array
    {
        $columns = $this->ctx['columns'][$table] ?? [];

        return is_array($columns) ? array_values(array_filter($columns, 'is_string')) : [];
    }

    /**
     * @param array<string, mixed> $headers
     */
    private function http(string $url, string $method, mixed $body, array $headers = [], string $authSetting = ''): mixed
    {
        if (filter_var($url, FILTER_VALIDATE_URL) === false || !preg_match('#^https?://#i', $url)) {
            throw new \RuntimeException('The HTTP node needs an http or https URL.');
        }
        $payload = is_string($body) ? $body : ($body === null ? '' : json_encode($body));
        $headerLines = ['Accept: application/json', 'Content-Type: application/json'];
        foreach ($headers as $key => $value) {
            if ($key === '' || (!is_scalar($value) && $value !== null)) {
                continue;
            }
            $headerLines[] = $key . ': ' . (string) $value;
        }
        if ($authSetting !== '') {
            $values = PluginSettings::getSettingValues($this->plugin);
            $secret = (string) ($values[$authSetting] ?? '');
            if ($secret !== '') {
                $headerLines[] = 'Authorization: Bearer ' . $secret;
            }
        }
        $context = stream_context_create([
            'http' => [
                'method' => in_array($method, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true) ? $method : 'GET',
                'header' => implode("\r\n", $headerLines) . "\r\n",
                'content' => $payload,
                'timeout' => 30,
                'ignore_errors' => true,
            ],
        ]);
        $raw = @file_get_contents($url, false, $context);
        if ($raw === false) {
            throw new \RuntimeException('The HTTP request failed.');
        }
        $decoded = json_decode($raw, true);

        return $decoded ?? $raw;
    }

    private function console(string $command): mixed
    {
        if ($command === '' || preg_match('/[\r\n]/', $command) === 1) {
            throw new \RuntimeException('Enter one console command.');
        }
        [$server, $wings] = $this->serverWings('Console commands need a server.');
        $response = $wings->getServer()->sendCommands((string) $server['uuid'], [$command]);
        if (!$response->isSuccessful()) {
            throw new \RuntimeException('Failed to send command: ' . $response->getError());
        }

        return ['command' => $command];
    }

    /**
     * @return list<array{name: string, directory: bool, size: int|null, modified: mixed}>
     */
    private function fileList(string $path): array
    {
        $path = $this->sanitizeServerPath($path === '' ? '/' : $path);
        [$server, $wings] = $this->serverWings('Listing files needs a server.');
        $response = $wings->getServer()->listDirectory((string) $server['uuid'], $path);
        if (!$response->isSuccessful()) {
            throw new \RuntimeException('Failed to list files: ' . $response->getError());
        }

        return $this->normalizeFileList($response->getData());
    }

    /**
     * @return array{url: string, root: string, file_name: string|null, result: array|string}
     */
    private function filePull(string $url, string $root, ?string $fileName): array
    {
        if (filter_var($url, FILTER_VALIDATE_URL) === false || !preg_match('#^https?://#i', $url)) {
            throw new \RuntimeException('Pull needs an http or https URL.');
        }
        $root = $this->sanitizeServerPath($root === '' ? '/' : $root);
        if ($fileName !== null && $fileName !== '') {
            $fileName = $this->sanitizeFileName($fileName);
        } else {
            $fileName = null;
        }
        [$server, $wings] = $this->serverWings('Pulling files needs a server.');
        $response = $wings->getServer()->pullFile((string) $server['uuid'], $url, $root, $fileName, true, true);
        if (!$response->isSuccessful()) {
            throw new \RuntimeException('Failed to pull file: ' . $response->getError());
        }

        return [
            'url' => $url,
            'root' => $root,
            'file_name' => $fileName,
            'result' => $response->getData(),
        ];
    }

    /**
     * @return array{path: string}
     */
    private function fileWrite(string $path, string $content): array
    {
        $path = $this->sanitizeServerPath($path);
        if ($path === '/' || str_ends_with($path, '/')) {
            throw new \RuntimeException('Write needs a file path, not a directory.');
        }
        [$server, $wings] = $this->serverWings('Writing files needs a server.');
        $response = $wings->getServer()->writeFile((string) $server['uuid'], $path, $content);
        if (!$response->isSuccessful()) {
            throw new \RuntimeException('Failed to write file: ' . $response->getError());
        }

        return ['path' => $path];
    }

    /**
     * @return array{root: string, files: list<string>}
     */
    private function fileDelete(string $root, mixed $files): array
    {
        $root = $this->sanitizeServerPath($root === '' ? '/' : $root);
        $names = [];
        if (is_string($files)) {
            $parts = preg_split('/[\s,]+/', $files) ?: [];
            foreach ($parts as $part) {
                $part = trim($part);
                if ($part !== '') {
                    $names[] = $this->sanitizeFileName($part);
                }
            }
        } elseif (is_array($files)) {
            foreach ($files as $file) {
                if (is_string($file) && trim($file) !== '') {
                    $names[] = $this->sanitizeFileName($file);
                }
            }
        }
        $names = array_values(array_unique($names));
        if ($names === []) {
            throw new \RuntimeException('Delete needs at least one file name.');
        }
        [$server, $wings] = $this->serverWings('Deleting files needs a server.');
        $response = $wings->getServer()->deleteFiles((string) $server['uuid'], $root, $names);
        if (!$response->isSuccessful()) {
            throw new \RuntimeException('Failed to delete files: ' . $response->getError());
        }

        return ['root' => $root, 'files' => $names];
    }

    /**
     * @return array{0: array<string, mixed>, 1: \App\Services\Wings\Wings}
     */
    private function serverWings(string $missingServerMessage): array
    {
        $serverRef = (string) ($this->ctx['server'] ?? '');
        if ($serverRef === '') {
            throw new \RuntimeException($missingServerMessage);
        }
        $server = \App\Chat\Server::getServerByUuidShort($serverRef)
            ?? \App\Chat\Server::getServerByUuid($serverRef);
        if (!$server) {
            throw new \RuntimeException('Server not found');
        }
        $node = \App\Chat\Node::getNodeById((int) $server['node_id']);
        if (!$node) {
            throw new \RuntimeException('Node not found');
        }

        return [$server, \App\Services\Wings\Wings::fromNode($node, 60)];
    }

    private function sanitizeServerPath(string $path): string
    {
        $path = str_replace('\\', '/', trim($path));
        if ($path === '') {
            return '/';
        }
        if (!str_starts_with($path, '/')) {
            $path = '/' . $path;
        }
        if (str_contains($path, "\0") || preg_match('#(^|/)\.\.(/|$)#', $path) === 1) {
            throw new \RuntimeException('Invalid server path.');
        }

        return $path;
    }

    private function sanitizeFileName(string $name): string
    {
        $name = trim(str_replace('\\', '/', $name));
        if ($name === '' || str_contains($name, '/') || str_contains($name, "\0") || $name === '.' || $name === '..') {
            throw new \RuntimeException('Invalid file name.');
        }

        return $name;
    }

    /**
     * @return list<array{name: string, directory: bool, size: int|null, modified: mixed}>
     */
    private function normalizeFileList(array | string $data): array
    {
        if (!is_array($data)) {
            return [];
        }
        $items = array_is_list($data)
            ? $data
            : (is_array($data['data'] ?? null) ? $data['data'] : (is_array($data['files'] ?? null) ? $data['files'] : []));
        $out = [];
        foreach ($items as $item) {
            if (is_string($item)) {
                $out[] = ['name' => $item, 'directory' => false, 'size' => null, 'modified' => null];
                continue;
            }
            if (!is_array($item)) {
                continue;
            }
            $name = (string) ($item['name'] ?? '');
            if ($name === '') {
                continue;
            }
            $isDirectory = (bool) ($item['directory'] ?? false)
                || (($item['type'] ?? null) === 'directory')
                || (array_key_exists('file', $item) && $item['file'] === false);
            $out[] = [
                'name' => $name,
                'directory' => $isDirectory,
                'size' => isset($item['size']) && is_numeric($item['size']) ? (int) $item['size'] : null,
                'modified' => $item['modified'] ?? $item['mtime'] ?? null,
            ];
        }

        return $out;
    }

    /**
     * @return list<string>
     */
    private function fileNameList(mixed $files): array
    {
        $names = [];
        if (is_string($files)) {
            foreach (preg_split('/[\s,]+/', $files) ?: [] as $part) {
                $part = trim($part);
                if ($part !== '') {
                    $names[] = $this->sanitizeFileName($part);
                }
            }
        } elseif (is_array($files)) {
            foreach ($files as $file) {
                if (is_string($file) && trim($file) !== '') {
                    $names[] = $this->sanitizeFileName($file);
                }
            }
        }

        return array_values(array_unique($names));
    }

    private function fileRead(string $path): string
    {
        $path = $this->sanitizeServerPath($path);
        [$server, $wings] = $this->serverWings('Reading files needs a server.');
        $response = $wings->getServer()->getFileContentsRaw((string) $server['uuid'], $path);
        if (!$response->isSuccessful()) {
            throw new \RuntimeException('Failed to read file: ' . $response->getError());
        }
        $data = $response->getData();

        return is_string($data) ? $data : (string) json_encode($data);
    }

    /**
     * @return array{path: string, name: string}
     */
    private function fileMkdir(string $path, string $name): array
    {
        $path = $this->sanitizeServerPath($path === '' ? '/' : $path);
        $name = $this->sanitizeFileName($name);
        [$server, $wings] = $this->serverWings('Creating directories needs a server.');
        $response = $wings->getServer()->createDirectory((string) $server['uuid'], $name, $path);
        if (!$response->isSuccessful()) {
            throw new \RuntimeException('Failed to create directory: ' . $response->getError());
        }

        return ['path' => $path, 'name' => $name];
    }

    /**
     * @return array{root: string, from: string, to: string}
     */
    private function fileRename(string $root, string $from, string $to): array
    {
        $root = $this->sanitizeServerPath($root === '' ? '/' : $root);
        $from = $this->sanitizeFileName($from);
        $to = $this->sanitizeFileName($to);
        [$server, $wings] = $this->serverWings('Renaming files needs a server.');
        $response = $wings->getServer()->renameFiles((string) $server['uuid'], $root, [['from' => $from, 'to' => $to]]);
        if (!$response->isSuccessful()) {
            throw new \RuntimeException('Failed to rename file: ' . $response->getError());
        }

        return ['root' => $root, 'from' => $from, 'to' => $to];
    }

    /**
     * @return array{source: string, destination: string, name: string|null}
     */
    private function fileCopy(string $source, string $destination, ?string $name): array
    {
        $source = $this->sanitizeServerPath($source);
        $destination = $this->sanitizeServerPath($destination === '' ? '/' : $destination);
        if ($name !== null && $name !== '') {
            $name = $this->sanitizeFileName($name);
        } else {
            $name = null;
        }
        [$server, $wings] = $this->serverWings('Copying files needs a server.');
        $response = $wings->getServer()->copyFiles((string) $server['uuid'], $source, $destination, $name);
        if (!$response->isSuccessful()) {
            throw new \RuntimeException('Failed to copy file: ' . $response->getError());
        }

        return ['source' => $source, 'destination' => $destination, 'name' => $name];
    }

    /**
     * @return array{root: string, files: list<string>, name: string, extension: string, result: array|string}
     */
    private function fileCompress(string $root, mixed $files, string $name, string $extension): array
    {
        $root = $this->sanitizeServerPath($root === '' ? '/' : $root);
        $names = $this->fileNameList($files);
        if ($names === []) {
            throw new \RuntimeException('Compress needs at least one file name.');
        }
        $extension = preg_replace('/[^a-z0-9.]+/i', '', $extension) ?: 'tar.gz';
        [$server, $wings] = $this->serverWings('Compressing files needs a server.');
        $response = $wings->getServer()->compressFiles((string) $server['uuid'], $root, $names, $name, $extension);
        if (!$response->isSuccessful()) {
            throw new \RuntimeException('Failed to compress files: ' . $response->getError());
        }

        return ['root' => $root, 'files' => $names, 'name' => $name, 'extension' => $extension, 'result' => $response->getData()];
    }

    /**
     * @return array{root: string, file: string}
     */
    private function fileDecompress(string $root, string $file): array
    {
        $root = $this->sanitizeServerPath($root === '' ? '/' : $root);
        $file = $this->sanitizeFileName($file);
        [$server, $wings] = $this->serverWings('Decompressing archives needs a server.');
        $response = $wings->getServer()->decompressArchive((string) $server['uuid'], $file, $root);
        if (!$response->isSuccessful()) {
            throw new \RuntimeException('Failed to decompress archive: ' . $response->getError());
        }

        return ['root' => $root, 'file' => $file];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fileSearch(string $query, string $directory): array
    {
        if (trim($query) === '') {
            throw new \RuntimeException('Search needs a query.');
        }
        $directory = $this->sanitizeServerPath($directory === '' ? '/' : $directory);
        [$server, $wings] = $this->serverWings('Searching files needs a server.');
        $response = $wings->getServer()->searchFiles((string) $server['uuid'], [
            'search_term' => $query,
            'directory' => $directory,
        ]);
        if (!$response->isSuccessful()) {
            throw new \RuntimeException('Failed to search files: ' . $response->getError());
        }
        $data = $response->getData();

        return is_array($data) ? (array_is_list($data) ? $data : (is_array($data['data'] ?? null) ? $data['data'] : [])) : [];
    }

    /**
     * @return array{action: string}
     */
    private function serverPower(string $action): array
    {
        $action = strtolower(trim($action));
        if (!in_array($action, ['start', 'stop', 'restart', 'kill'], true)) {
            throw new \RuntimeException('Power action must be start, stop, restart or kill.');
        }
        [$server, $wings] = $this->serverWings('Power actions need a server.');
        $svc = $wings->getServer();
        $uuid = (string) $server['uuid'];
        $response = match ($action) {
            'start' => $svc->startServer($uuid),
            'stop' => $svc->stopServer($uuid),
            'restart' => $svc->restartServer($uuid),
            default => $svc->killServer($uuid),
        };
        if (!$response->isSuccessful()) {
            throw new \RuntimeException('Failed to ' . $action . ' server: ' . $response->getError());
        }

        return ['action' => $action];
    }

    /**
     * @return array{uuid: string, name: string, id: int|false}
     */
    private function backupCreate(string $name): array
    {
        $name = trim($name) !== '' ? trim($name) : 'Builder backup';
        [$server, $wings] = $this->serverWings('Creating backups needs a server.');
        $backupUuid = \App\Helpers\UUIDUtils::generateV4();
        $backupId = \App\Chat\Backup::createBackup([
            'server_id' => (int) $server['id'],
            'uuid' => $backupUuid,
            'name' => $name,
            'ignored_files' => '',
            'disk' => 'wings',
        ]);
        if ($backupId === false) {
            throw new \RuntimeException('Failed to create backup record.');
        }
        $response = $wings->getServer()->createBackup((string) $server['uuid'], 'wings', $backupUuid, '');
        if (!$response->isSuccessful()) {
            throw new \RuntimeException('Failed to start backup: ' . $response->getError());
        }

        return ['uuid' => $backupUuid, 'name' => $name, 'id' => $backupId];
    }

    /**
     * @return array{backup_uuid: string}
     */
    private function backupRestore(string $backupUuid): array
    {
        if (!preg_match('/^[a-f0-9\-]{36}$/i', $backupUuid)) {
            throw new \RuntimeException('Restore needs a backup UUID.');
        }
        [$server, $wings] = $this->serverWings('Restoring backups needs a server.');
        $response = $wings->getServer()->restoreBackup((string) $server['uuid'], $backupUuid, 'wings', false);
        if (!$response->isSuccessful()) {
            throw new \RuntimeException('Failed to restore backup: ' . $response->getError());
        }

        return ['backup_uuid' => $backupUuid];
    }

    /**
     * @return array{backup_uuid: string}
     */
    private function backupDelete(string $backupUuid): array
    {
        if (!preg_match('/^[a-f0-9\-]{36}$/i', $backupUuid)) {
            throw new \RuntimeException('Delete needs a backup UUID.');
        }
        [$server, $wings] = $this->serverWings('Deleting backups needs a server.');
        $response = $wings->getServer()->deleteBackup((string) $server['uuid'], $backupUuid);
        if (!$response->isSuccessful()) {
            throw new \RuntimeException('Failed to delete backup: ' . $response->getError());
        }
        $row = \App\Chat\Backup::getBackupByUuid($backupUuid);
        if (is_array($row) && isset($row['id'])) {
            \App\Chat\Backup::hardDeleteBackup((int) $row['id']);
        }

        return ['backup_uuid' => $backupUuid];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function scheduleList(): array
    {
        $server = $this->resolveServer('Listing schedules needs a server.');

        return \App\Chat\ServerSchedule::getSchedulesByServerId((int) $server['id']);
    }

    /**
     * @return array{id: int|false, name: string, cron: string}
     */
    private function scheduleCreate(string $name, string $cron): array
    {
        $server = $this->resolveServer('Creating schedules needs a server.');
        $parts = preg_split('/\s+/', trim($cron)) ?: [];
        if (count($parts) < 5) {
            throw new \RuntimeException('Cron expression needs 5 fields (minute hour day month weekday).');
        }
        [$minute, $hour, $dom, $month, $dow] = $parts;
        $id = \App\Chat\ServerSchedule::createSchedule([
            'server_id' => (int) $server['id'],
            'name' => trim($name) !== '' ? trim($name) : 'Builder schedule',
            'cron_minute' => $minute,
            'cron_hour' => $hour,
            'cron_day_of_month' => $dom,
            'cron_month' => $month,
            'cron_day_of_week' => $dow,
            'is_active' => 1,
            'is_processing' => 0,
        ]);
        if ($id === false) {
            throw new \RuntimeException('Failed to create schedule.');
        }

        return ['id' => $id, 'name' => $name, 'cron' => $cron];
    }

    /**
     * @return array{schedule_id: int}
     */
    private function scheduleDelete(int $scheduleId): array
    {
        if ($scheduleId <= 0) {
            throw new \RuntimeException('Delete needs a schedule id.');
        }
        $this->resolveServer('Deleting schedules needs a server.');
        if (!\App\Chat\ServerSchedule::deleteSchedule($scheduleId)) {
            throw new \RuntimeException('Failed to delete schedule.');
        }

        return ['schedule_id' => $scheduleId];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function serverDbList(): array
    {
        $server = $this->resolveServer('Listing databases needs a server.');

        return \App\Chat\ServerDatabase::getDatabasesByServerId((int) $server['id']);
    }

    /**
     * @return array{name: string, note: string}
     */
    private function serverDbCreate(string $name): array
    {
        if (trim($name) === '') {
            throw new \RuntimeException('Database create needs a name.');
        }
        $this->resolveServer('Creating databases needs a server.');
        // Full host provisioning lives in ServerDatabaseController; expose a clear stub for Studio graphs.
        throw new \RuntimeException('server_db_create requires a database host and is not available as a pure graph node yet. Use a custom PHP route or the panel Databases page.');
    }

    /**
     * @return array{database_id: int}
     */
    private function serverDbDelete(int $databaseId): array
    {
        if ($databaseId <= 0) {
            throw new \RuntimeException('Delete needs a database id.');
        }
        $this->resolveServer('Deleting databases needs a server.');
        $row = \App\Chat\ServerDatabase::getServerDatabaseById($databaseId);
        if ($row !== null && \App\Services\FeatherNest\FeatherNestInstances::isNestRow($row)) {
            $host = \App\Chat\DatabaseInstance::getDatabaseById((int) $row['database_host_id']);
            if ($host !== null) {
                \App\Services\FeatherNest\FeatherNestInstances::destroy($row, $host);
            }
        }
        if (!\App\Chat\ServerDatabase::deleteServerDatabase($databaseId)) {
            throw new \RuntimeException('Failed to delete database record.');
        }

        return ['database_id' => $databaseId];
    }

    private function firewallList(): array | string
    {
        [$server, $wings] = $this->serverWings('Listing firewall rules needs a server.');
        $response = $wings->getServer()->getFirewallRules((string) $server['uuid']);
        if (!$response->isSuccessful()) {
            throw new \RuntimeException('Failed to list firewall rules: ' . $response->getError());
        }

        return $response->getData();
    }

    /**
     * @param array<string, mixed> $rule
     */
    private function firewallCreate(array $rule): array | string
    {
        if ($rule === []) {
            throw new \RuntimeException('Firewall create needs a rule object.');
        }
        [$server, $wings] = $this->serverWings('Creating firewall rules needs a server.');
        $response = $wings->getServer()->createFirewallRule((string) $server['uuid'], $rule);
        if (!$response->isSuccessful()) {
            throw new \RuntimeException('Failed to create firewall rule: ' . $response->getError());
        }

        return $response->getData();
    }

    /**
     * @return array{rule_id: int}
     */
    private function firewallDelete(int $ruleId): array
    {
        if ($ruleId <= 0) {
            throw new \RuntimeException('Delete needs a firewall rule id.');
        }
        [$server, $wings] = $this->serverWings('Deleting firewall rules needs a server.');
        $response = $wings->getServer()->deleteFirewallRule((string) $server['uuid'], $ruleId);
        if (!$response->isSuccessful()) {
            throw new \RuntimeException('Failed to delete firewall rule: ' . $response->getError());
        }

        return ['rule_id' => $ruleId];
    }

    /**
     * @param array<string, mixed> $config
     */
    private function proxyCreate(array $config): array | string
    {
        if ($config === []) {
            throw new \RuntimeException('Proxy create needs a config object.');
        }
        [$server, $wings] = $this->serverWings('Creating proxies needs a server.');
        $response = $wings->getServer()->createProxy((string) $server['uuid'], $config);
        if (!$response->isSuccessful()) {
            throw new \RuntimeException('Failed to create proxy: ' . $response->getError());
        }

        return $response->getData();
    }

    /**
     * @return array{domain: string, port: string}
     */
    private function proxyDelete(string $domain, string $port): array
    {
        if (trim($domain) === '' || trim($port) === '') {
            throw new \RuntimeException('Proxy delete needs domain and port.');
        }
        [$server, $wings] = $this->serverWings('Deleting proxies needs a server.');
        $response = $wings->getServer()->deleteProxy((string) $server['uuid'], $domain, $port);
        if (!$response->isSuccessful()) {
            throw new \RuntimeException('Failed to delete proxy: ' . $response->getError());
        }

        return ['domain' => $domain, 'port' => $port];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function dbGet(string $table, int $id): ?array
    {
        $name = $this->tableName($table);
        if ($name === null || $id <= 0) {
            return null;
        }
        $stmt = Database::getPdoConnection()->prepare('SELECT * FROM `' . $name . '` WHERE `id` = :id LIMIT 1');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function dbUpdate(string $table, int $id, array $row): int
    {
        $name = $this->tableName($table);
        $columns = $this->tableColumns($table);
        if ($name === null || $id <= 0 || $columns === []) {
            return 0;
        }
        $sets = [];
        $params = ['id' => $id];
        foreach ($columns as $column) {
            if ($column === 'id' || !array_key_exists($column, $row)) {
                continue;
            }
            $sets[] = '`' . $column . '` = :' . $column;
            $params[$column] = $row[$column];
        }
        if ($sets === []) {
            return 0;
        }
        $stmt = Database::getPdoConnection()->prepare('UPDATE `' . $name . '` SET ' . implode(', ', $sets) . ' WHERE `id` = :id');
        $stmt->execute($params);

        return $stmt->rowCount();
    }

    private function dbDeleteRow(string $table, int $id): int
    {
        $name = $this->tableName($table);
        if ($name === null || $id <= 0) {
            return 0;
        }
        $stmt = Database::getPdoConnection()->prepare('DELETE FROM `' . $name . '` WHERE `id` = :id');
        $stmt->execute(['id' => $id]);

        return $stmt->rowCount();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function dbQuery(string $table, string $column, mixed $equals, int $limit): array
    {
        $name = $this->tableName($table);
        $columns = $this->tableColumns($table);
        if ($name === null) {
            return [];
        }
        if ($column !== '' && !in_array($column, $columns, true) && !preg_match('/^[a-z][a-z0-9_]{0,47}$/', $column)) {
            throw new \RuntimeException('Invalid query column.');
        }
        $pdo = Database::getPdoConnection();
        if ($column !== '' && $equals !== null) {
            $stmt = $pdo->prepare('SELECT * FROM `' . $name . '` WHERE `' . $column . '` = :equals ORDER BY `id` DESC LIMIT ' . $limit);
            $stmt->execute(['equals' => $equals]);
        } else {
            $stmt = $pdo->query('SELECT * FROM `' . $name . '` ORDER BY `id` DESC LIMIT ' . $limit);
        }
        if ($stmt === false) {
            return [];
        }

        return $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * @return array{data: list<array<string, mixed>>, meta: array{pagination: array<string, int>}}
     */
    private function modrinthSearch(string $query, int $page = 1, int $pageSize = 25, string $loader = '', string $gameVersion = ''): array
    {
        $query = trim($query);
        $page = max(1, $page);
        $pageSize = max(1, min(50, $pageSize));
        $facets = [['project_type:plugin']];
        if ($loader !== '') {
            $facets[] = ['categories:' . $loader];
        }
        if ($gameVersion !== '') {
            $facets[] = ['versions:' . $gameVersion];
        }
        $offset = ($page - 1) * $pageSize;
        $url = 'https://api.modrinth.com/v2/search?index=relevance'
            . '&limit=' . $pageSize
            . '&offset=' . $offset
            . '&facets=' . rawurlencode(json_encode($facets));
        if ($query !== '') {
            $url .= '&query=' . rawurlencode($query);
        }
        $raw = $this->http($url, 'GET', null);
        $hits = is_array($raw) && is_array($raw['hits'] ?? null) ? $raw['hits'] : [];
        $total = is_array($raw) ? (int) ($raw['total_hits'] ?? count($hits)) : count($hits);
        $out = [];
        foreach ($hits as $hit) {
            if (!is_array($hit)) {
                continue;
            }
            $out[] = [
                'id' => (string) ($hit['project_id'] ?? $hit['slug'] ?? ''),
                'name' => (string) ($hit['title'] ?? ''),
                'title' => (string) ($hit['title'] ?? ''),
                'description' => (string) ($hit['description'] ?? ''),
                'short_description' => (string) ($hit['description'] ?? ''),
                'icon_url' => (string) ($hit['icon_url'] ?? ''),
                'downloads' => (int) ($hit['downloads'] ?? 0),
                'url' => (string) ($hit['slug'] ?? '') !== ''
                    ? 'https://modrinth.com/plugin/' . (string) $hit['slug']
                    : '',
            ];
        }
        $totalPages = (int) max(1, (int) ceil($total / $pageSize));

        return [
            'data' => $out,
            'meta' => [
                'pagination' => [
                    'total' => $total,
                    'count' => count($out),
                    'per_page' => $pageSize,
                    'current_page' => $page,
                    'total_pages' => $totalPages,
                ],
            ],
        ];
    }

    /**
     * @return list<array{id: string, name: string, version_number: string, files: list<array{url: string, filename: string, primary: bool}>}>
     */
    private function modrinthVersions(string $projectId, string $loader, string $gameVersion): array
    {
        $projectId = trim($projectId);
        if ($projectId === '' || !preg_match('/^[A-Za-z0-9_-]+$/', $projectId)) {
            throw new \RuntimeException('Modrinth versions need a project id.');
        }
        $url = 'https://api.modrinth.com/v2/project/' . rawurlencode($projectId) . '/version';
        $params = [];
        if ($loader !== '') {
            $params[] = 'loaders=' . rawurlencode(json_encode([$loader]));
        }
        if ($gameVersion !== '') {
            $params[] = 'game_versions=' . rawurlencode(json_encode([$gameVersion]));
        }
        if ($params !== []) {
            $url .= '?' . implode('&', $params);
        }
        $raw = $this->http($url, 'GET', null);
        $versions = is_array($raw) ? $raw : [];
        $out = [];
        foreach ($versions as $version) {
            if (!is_array($version)) {
                continue;
            }
            $files = [];
            foreach (is_array($version['files'] ?? null) ? $version['files'] : [] as $file) {
                if (!is_array($file)) {
                    continue;
                }
                $files[] = [
                    'url' => (string) ($file['url'] ?? ''),
                    'filename' => (string) ($file['filename'] ?? ''),
                    'primary' => (bool) ($file['primary'] ?? false),
                ];
            }
            $out[] = [
                'id' => (string) ($version['id'] ?? ''),
                'name' => (string) ($version['name'] ?? ''),
                'version_number' => (string) ($version['version_number'] ?? ''),
                'files' => $files,
            ];
        }

        return $out;
    }

    /**
     * @return array{version_id: string, root: string, file_name: string|null, url: string}
     */
    private function modrinthInstall(string $versionId, string $root): array
    {
        $versionId = trim($versionId);
        if ($versionId === '' || !preg_match('/^[A-Za-z0-9_-]+$/', $versionId)) {
            throw new \RuntimeException('Modrinth install needs a version id.');
        }
        $raw = $this->http('https://api.modrinth.com/v2/version/' . rawurlencode($versionId), 'GET', null);
        if (!is_array($raw)) {
            throw new \RuntimeException('Modrinth version lookup failed.');
        }
        $files = is_array($raw['files'] ?? null) ? $raw['files'] : [];
        $primary = null;
        foreach ($files as $file) {
            if (is_array($file) && !empty($file['primary'])) {
                $primary = $file;
                break;
            }
        }
        if ($primary === null && isset($files[0]) && is_array($files[0])) {
            $primary = $files[0];
        }
        $url = is_array($primary) ? (string) ($primary['url'] ?? '') : '';
        $fileName = is_array($primary) ? (string) ($primary['filename'] ?? '') : '';
        if ($url === '') {
            throw new \RuntimeException('Modrinth version has no downloadable file.');
        }
        $pull = $this->filePull($url, $root, $fileName !== '' ? $fileName : null);

        return [
            'version_id' => $versionId,
            'root' => $pull['root'],
            'file_name' => $pull['file_name'],
            'url' => $url,
        ];
    }

    private function customPhp(string $code, mixed $input): mixed
    {
        $errors = Builder\PluginBuilderGenerator::snippetErrors($code, 'custom_php');
        if ($errors !== []) {
            throw new \RuntimeException($errors[0]);
        }
        if (preg_match('/\b(eval|assert|exec|shell_exec|system|passthru|proc_open|popen|pcntl_|`)\b/i', $code) === 1) {
            throw new \RuntimeException('custom_php cannot call dangerous functions.');
        }
        $plugin = $this->plugin;
        $server = $this->ctx['server'] ?? null;
        $ctx = $this->ctx;
        $fn = eval('return static function ($input, $server, $plugin, $ctx) { ' . $code . "\n};");
        if (!is_callable($fn)) {
            throw new \RuntimeException('custom_php snippet failed to compile.');
        }

        return $fn($input, $server, $plugin, $ctx);
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveServer(string $missingServerMessage): array
    {
        [$server] = $this->serverWings($missingServerMessage);

        return $server;
    }

    private function cliSend(string $message): void
    {
        try {
            \App\Cli\App::getInstance()->send($message);
        } catch (\Throwable $e) {
            try {
                App::getInstance(true)->getLogger()->info($this->plugin . ' cli: ' . preg_replace('/&[0-9a-fA-FrRlLmMnNoOkK]/', '', $message));
            } catch (\Throwable $ignored) {
            }
        }
    }

    /**
     * @param list<mixed> $rows
     *
     * @return array{printed: int, columns: list<string>}
     */
    private function cliTable(array $rows, string $columnsRaw, string $title): array
    {
        $columns = [];
        foreach (preg_split('/\s*,\s*/', trim($columnsRaw)) ?: [] as $part) {
            $part = trim((string) $part);
            if ($part === '') {
                continue;
            }
            $columns[] = $part;
        }
        if ($columns === []) {
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                foreach (array_keys($row) as $key) {
                    $key = (string) $key;
                    if ($key !== '' && !in_array($key, $columns, true)) {
                        $columns[] = $key;
                    }
                }
                if ($columns !== []) {
                    break;
                }
            }
        }
        if ($title !== '') {
            $this->cliSend('&a' . $title);
        }
        if ($columns === [] || $rows === []) {
            $this->cliSend('&7No rows.');

            return ['printed' => 0, 'columns' => $columns];
        }
        $widths = [];
        foreach ($columns as $column) {
            $widths[$column] = max(strlen($column), 4);
        }
        $normalized = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $line = [];
            foreach ($columns as $column) {
                $cell = $row[$column] ?? '';
                if (is_bool($cell)) {
                    $cell = $cell ? 'yes' : 'no';
                } elseif (is_array($cell) || is_object($cell)) {
                    $encoded = json_encode($cell);
                    $cell = $encoded === false ? '' : $encoded;
                } else {
                    $cell = (string) $cell;
                }
                $cell = preg_replace('/\s+/', ' ', $cell) ?? $cell;
                if (strlen($cell) > 48) {
                    $cell = substr($cell, 0, 45) . '...';
                }
                $line[$column] = $cell;
                $widths[$column] = max($widths[$column], strlen($cell));
            }
            $normalized[] = $line;
        }
        $total = array_sum($widths) + (count($columns) - 1) * 2;
        $total = max(20, min(120, $total));
        $this->cliSend('&7' . str_repeat('-', $total));
        $headerParts = [];
        foreach ($columns as $column) {
            $headerParts[] = str_pad($column, $widths[$column]);
        }
        $this->cliSend('&e' . implode('  ', $headerParts));
        $this->cliSend('&7' . str_repeat('-', $total));
        foreach ($normalized as $line) {
            $parts = [];
            foreach ($columns as $column) {
                $parts[] = str_pad($line[$column], $widths[$column]);
            }
            $this->cliSend('&f' . implode('  ', $parts));
        }
        $this->cliSend('&7' . str_repeat('-', $total));

        return ['printed' => count($normalized), 'columns' => $columns];
    }
}
