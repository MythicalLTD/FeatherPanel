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

use PHPUnit\Framework\TestCase;
use App\Plugins\PluginGraphRuntime;
use App\Plugins\Builder\PluginBuilderSpec;
use App\Plugins\Builder\PluginBuilderGraph;
use Symfony\Component\HttpFoundation\Request;
use App\Plugins\Builder\PluginBuilderGenerator;

class PluginBuilderGraphTest extends TestCase
{
    public function testNormalizeAndValidateASimpleGraph(): void
    {
        $spec = $this->specWithGraph($this->branchGraph());
        $errors = PluginBuilderSpec::validate($spec);
        $this->assertSame([], $errors);
        $this->assertSame('welcome', $spec['graphs'][0]['id']);
        $this->assertSame('graph', $spec['routes'][0]['handler']);
    }

    public function testBranchGraphReturnsTheMatchingPath(): void
    {
        $graph = PluginBuilderGraph::normalize($this->branchGraph());
        $trueRun = PluginGraphRuntime::run('demo', $graph, [
            'entry' => 'route_request',
            'request' => Request::create('/ok', 'GET', ['flag' => 'yes']),
        ], true);
        $this->assertNull($trueRun['error'], (string) $trueRun['error']);
        $this->assertSame(['ok' => true], $trueRun['result']);
        $this->assertNotEmpty($trueRun['trace']);

        $falseRun = PluginGraphRuntime::run('demo', $graph, [
            'entry' => 'route_request',
            'request' => Request::create('/ok', 'GET', ['flag' => 'no']),
        ], true);
        $this->assertNull($falseRun['error'], (string) $falseRun['error']);
        $this->assertSame(['ok' => false], $falseRun['result']);
    }

    public function testMathAndCompareNodes(): void
    {
        $graph = PluginBuilderGraph::normalize([
            'id' => 'math',
            'name' => 'Math',
            'nodes' => [
                ['id' => 'start', 'type' => 'cron_tick', 'position' => ['x' => 0, 'y' => 0], 'data' => []],
                ['id' => 'a', 'type' => 'literal', 'position' => ['x' => 0, 'y' => 80], 'data' => ['kind' => 'number', 'value' => 4]],
                ['id' => 'b', 'type' => 'literal', 'position' => ['x' => 0, 'y' => 160], 'data' => ['kind' => 'number', 'value' => 2]],
                ['id' => 'sum', 'type' => 'math', 'position' => ['x' => 200, 'y' => 80], 'data' => ['op' => 'add']],
                ['id' => 'ret', 'type' => 'return_value', 'position' => ['x' => 400, 'y' => 80], 'data' => []],
            ],
            'edges' => [
                ['id' => 'e1', 'source' => 'start', 'sourceHandle' => 'exec', 'target' => 'ret', 'targetHandle' => 'exec'],
                ['id' => 'e2', 'source' => 'a', 'sourceHandle' => 'value', 'target' => 'sum', 'targetHandle' => 'a'],
                ['id' => 'e3', 'source' => 'b', 'sourceHandle' => 'value', 'target' => 'sum', 'targetHandle' => 'b'],
                ['id' => 'e4', 'source' => 'sum', 'sourceHandle' => 'value', 'target' => 'ret', 'targetHandle' => 'value'],
            ],
        ]);
        $run = PluginGraphRuntime::run('demo', $graph, ['entry' => 'cron_tick'], true);
        $this->assertNull($run['error'], (string) $run['error']);
        $this->assertSame(6, $run['result']);
    }

    public function testCompileEmitsAStandaloneRuntimeCall(): void
    {
        $spec = $this->specWithGraph($this->branchGraph());
        $php = PluginBuilderGraph::compile($spec, 'welcome', 'route');
        $this->assertStringContainsString('PluginGraphRuntime::run', $php);
        $this->assertStringContainsString("'welcome'", $php);
        $wrapped = "<?php\nfunction _fp_graph_compile_check(\$request = null, \$uuidShort = null, \$args = null, \$value = null) {\n" . $php . "\n}\n";
        $file = tempnam(sys_get_temp_dir(), 'fp-graph-') . '.php';
        file_put_contents($file, $wrapped);
        $output = [];
        $code = 0;
        exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($file), $output, $code);
        @unlink($file);
        $this->assertSame(0, $code, implode("\n", $output));
    }

    public function testGeneratedRouteFileContainsTheGraph(): void
    {
        $spec = $this->specWithGraph($this->branchGraph());
        $this->assertSame([], PluginBuilderSpec::validate($spec));
        $generated = PluginBuilderGenerator::generate($spec);
        $this->assertArrayHasKey('Controllers/BuilderController.php', $generated['files']);
        $this->assertStringContainsString('PluginGraphRuntime::run', $generated['files']['Controllers/BuilderController.php']);
    }

    public function testGeneratedCronAndEventFilesContainTheGraph(): void
    {
        $graph = [
            'id' => 'tick',
            'name' => 'Tick',
            'nodes' => [
                ['id' => 'start', 'type' => 'cron_tick', 'position' => ['x' => 0, 'y' => 0], 'data' => []],
                ['id' => 'log', 'type' => 'log', 'position' => ['x' => 200, 'y' => 0], 'data' => ['message' => 'tick']],
            ],
            'edges' => [
                ['id' => 'e1', 'source' => 'start', 'sourceHandle' => 'exec', 'target' => 'log', 'targetHandle' => 'exec'],
            ],
        ];
        $spec = PluginBuilderSpec::normalize([
            'meta' => [
                'identifier' => 'demograph',
                'name' => 'Demo Graph',
                'version' => '1.0.0',
                'flags' => ['hasEvents'],
                'target' => 'v1.5.6',
                'icon' => 'https://github.com/featherpanel-com.png',
                'dependencies' => [],
                'requiredConfigs' => [],
            ],
            'graphs' => [$graph],
            'events' => [[
                'id' => 'boot',
                'event' => 'onRouterReady',
                'mode' => 'listen',
                'action' => 'graph',
                'graph_id' => 'tick',
            ]],
            'crons' => [[
                'id' => 'tick',
                'interval' => '1H',
                'action' => 'graph',
                'graph_id' => 'tick',
            ]],
        ]);
        $this->assertSame([], PluginBuilderSpec::validate($spec));
        $generated = PluginBuilderGenerator::generate($spec);
        $this->assertArrayHasKey('Cron/TickCron.php', $generated['files']);
        $this->assertStringContainsString('PluginGraphRuntime::run', $generated['files']['Cron/TickCron.php']);
        $entry = $generated['class_name'] . '.php';
        $this->assertArrayHasKey($entry, $generated['files']);
        $this->assertStringContainsString('PluginGraphRuntime::run', $generated['files'][$entry]);
    }

    public function testPublicRouteCannotUseAWriteNode(): void
    {
        $graph = $this->branchGraph();
        $graph['nodes'][] = [
            'id' => 'write',
            'type' => 'settings_write',
            'position' => ['x' => 0, 'y' => 400],
            'data' => ['key' => 'x'],
        ];
        $spec = $this->specWithGraph($graph);
        $spec['routes'][0]['area'] = 'public';
        $spec['routes'][0]['path'] = 'hook';
        $errors = PluginBuilderSpec::validate($spec);
        $this->assertNotEmpty($errors);
        $this->assertTrue(count(array_filter($errors, static fn (string $e): bool => str_contains($e, 'settings_write'))) > 0);
    }

    public function testMissingGraphIsReported(): void
    {
        $spec = $this->specWithGraph($this->branchGraph());
        $spec['routes'][0]['config']['graph_id'] = 'missing';
        $errors = PluginBuilderSpec::validate($spec);
        $this->assertNotEmpty($errors);
    }

    /**
     * @param array<string, mixed> $graph
     *
     * @return array<string, mixed>
     */
    private function specWithGraph(array $graph): array
    {
        return PluginBuilderSpec::normalize([
            'meta' => [
                'identifier' => 'demograph',
                'name' => 'Demo Graph',
                'version' => '1.0.0',
                'flags' => ['hasEvents'],
                'target' => 'v1.5.6',
                'icon' => 'https://github.com/featherpanel-com.png',
                'dependencies' => [],
                'requiredConfigs' => [],
            ],
            'graphs' => [$graph],
            'routes' => [[
                'id' => 'welcome',
                'area' => 'admin',
                'method' => 'GET',
                'path' => 'welcome',
                'handler' => 'graph',
                'config' => ['graph_id' => 'welcome'],
            ]],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function branchGraph(): array
    {
        return [
            'id' => 'welcome',
            'name' => 'Welcome',
            'nodes' => [
                ['id' => 'start', 'type' => 'route_request', 'position' => ['x' => 0, 'y' => 0], 'data' => []],
                ['id' => 'flag', 'type' => 'object_op', 'position' => ['x' => 0, 'y' => 120], 'data' => ['op' => 'get', 'key' => 'flag']],
                ['id' => 'cmp', 'type' => 'compare', 'position' => ['x' => 220, 'y' => 120], 'data' => ['op' => 'eq', 'b' => 'yes']],
                ['id' => 'iff', 'type' => 'branch', 'position' => ['x' => 440, 'y' => 40], 'data' => []],
                ['id' => 'yes', 'type' => 'json_response', 'position' => ['x' => 700, 'y' => 0], 'data' => ['data' => ['ok' => true], 'message' => 'OK']],
                ['id' => 'no', 'type' => 'json_response', 'position' => ['x' => 700, 'y' => 160], 'data' => ['data' => ['ok' => false], 'message' => 'OK']],
            ],
            'edges' => [
                ['id' => 'e1', 'source' => 'start', 'sourceHandle' => 'exec', 'target' => 'iff', 'targetHandle' => 'exec'],
                ['id' => 'e2', 'source' => 'start', 'sourceHandle' => 'query', 'target' => 'flag', 'targetHandle' => 'object'],
                ['id' => 'e3', 'source' => 'flag', 'sourceHandle' => 'value', 'target' => 'cmp', 'targetHandle' => 'a'],
                ['id' => 'e4', 'source' => 'cmp', 'sourceHandle' => 'value', 'target' => 'iff', 'targetHandle' => 'condition'],
                ['id' => 'e5', 'source' => 'iff', 'sourceHandle' => 'true', 'target' => 'yes', 'targetHandle' => 'exec'],
                ['id' => 'e6', 'source' => 'iff', 'sourceHandle' => 'false', 'target' => 'no', 'targetHandle' => 'exec'],
            ],
        ];
    }
}
