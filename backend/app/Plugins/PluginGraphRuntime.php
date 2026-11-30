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
    public const ENTRY_TYPES = ['route_request', 'panel_event', 'cron_tick', 'button_click', 'server_event'];
    public const PUBLIC_BLOCKED_TYPES = ['settings_write', 'db_insert', 'console', 'file_write', 'mail'];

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
                $in = ['url' => $url, 'method' => $method, 'body' => $body];
                $pins['value'] = $this->http($url, $method, $body);
                break;
            case 'console':
                $command = (string) $this->input($id, 'command', $data['command'] ?? '');
                $in['command'] = $command;
                $pins['value'] = $this->console($command);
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
            if (!in_array((string) ($source['type'] ?? ''), ['branch', 'switch', 'sequence', 'for_each', 'try_catch', 'retry', 'json_response', 'return_value', 'log', 'settings_write', 'db_insert', 'http_request', 'console', 'mail', 'emit_event'], true)) {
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

    private function http(string $url, string $method, mixed $body): mixed
    {
        if (filter_var($url, FILTER_VALIDATE_URL) === false || !preg_match('#^https?://#i', $url)) {
            throw new \RuntimeException('The HTTP node needs an http or https URL.');
        }
        $payload = is_string($body) ? $body : ($body === null ? '' : json_encode($body));
        $context = stream_context_create([
            'http' => [
                'method' => in_array($method, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true) ? $method : 'GET',
                'header' => "Accept: application/json\r\nContent-Type: application/json\r\n",
                'content' => $payload,
                'timeout' => 8,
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
        $uuidShort = (string) ($this->ctx['server'] ?? '');
        if ($uuidShort === '') {
            throw new \RuntimeException('Console commands need a server.');
        }
        $server = \App\Chat\Server::getServerByUuidShort($uuidShort);
        if (!$server) {
            throw new \RuntimeException('Server not found');
        }
        $node = \App\Chat\Node::getNodeById((int) $server['node_id']);
        if (!$node) {
            throw new \RuntimeException('Node not found');
        }
        $wings = \App\Services\Wings\Wings::fromNode($node, 30);
        $response = $wings->getServer()->sendCommands((string) $server['uuid'], [$command]);
        if (!$response->isSuccessful()) {
            throw new \RuntimeException('Failed to send command: ' . $response->getError());
        }

        return ['command' => $command];
    }
}
