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

use App\App;
use PHPUnit\Framework\TestCase;
use App\Plugins\Builder\PluginBuilderGraph;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;

class PluginBuilderRoutesTest extends TestCase
{
    public function testLogicAndPreviewRoutesAreRegisteredWithTheMethodsTheBuilderCalls(): void
    {
        $routes = $this->loadRoutes();
        foreach ($this->expectedRoutes() as $name => $expected) {
            $route = $routes->get($name);
            $this->assertNotNull($route, $name . ' must be registered');
            $this->assertSame($expected['path'], $route->getPath());
            $this->assertEqualsCanonicalizing($expected['methods'], $route->getMethods());
        }
    }

    public function testPostDryRunAndGetCatalogMatchTheRealRouteCollection(): void
    {
        $routes = $this->loadRoutes();

        $post = new RequestContext();
        $post->setMethod('POST');
        $dryRun = (new UrlMatcher($routes, $post))->match('/api/admin/plugin-builder/dry-run');
        $this->assertSame('admin-plugin-builder-dry-run', $dryRun['_route']);

        $preview = (new UrlMatcher($routes, $post))->match('/api/admin/plugin-builder/preview');
        $this->assertSame('admin-plugin-builder-preview', $preview['_route']);

        $get = new RequestContext();
        $get->setMethod('GET');
        $catalog = (new UrlMatcher($routes, $get))->match('/api/admin/plugin-builder/catalog');
        $this->assertSame('admin-plugin-builder-catalog', $catalog['_route']);

        $preset = (new UrlMatcher($routes, $get))->match('/api/admin/plugin-builder/presets/blank');
        $this->assertSame('admin-plugin-builder-preset', $preset['_route']);
        $this->assertSame('blank', $preset['preset']);

        try {
            (new UrlMatcher($routes, $get))->match('/api/admin/plugin-builder/dry-run');
            $this->fail('GET /dry-run must not match the POST route');
        } catch (ResourceNotFoundException | MethodNotAllowedException) {
            $this->assertTrue(true);
        }
    }

    public function testDryRunOfTheDefaultLogicGraphReturnsATrace(): void
    {
        $spec = [
            'meta' => ['identifier' => 'myplugin'],
            'graphs' => [
                [
                    'id' => 'graph_1',
                    'name' => 'Graph 1',
                    'nodes' => [
                        [
                            'id' => 'start',
                            'type' => 'route_request',
                            'position' => ['x' => 0, 'y' => 0],
                            'data' => [],
                        ],
                    ],
                    'edges' => [],
                ],
            ],
        ];

        $run = PluginBuilderGraph::dryRun($spec, 'graph_1', ['entry' => 'route_request']);
        $this->assertNull($run['error'], (string) ($run['error'] ?? ''));
        $this->assertNotEmpty($run['trace']);
        $this->assertSame('route_request', $run['trace'][0]['type'] ?? null);
    }

    /**
     * @return array<string, array{path: string, methods: list<string>}>
     */
    private function expectedRoutes(): array
    {
        return [
            'admin-plugin-builder-catalog' => ['path' => '/api/admin/plugin-builder/catalog', 'methods' => ['GET']],
            'admin-plugin-builder-preset' => ['path' => '/api/admin/plugin-builder/presets/{preset}', 'methods' => ['GET']],
            'admin-plugin-builder-generate' => ['path' => '/api/admin/plugin-builder/generate', 'methods' => ['POST']],
            'admin-plugin-builder-preview' => ['path' => '/api/admin/plugin-builder/preview', 'methods' => ['POST']],
            'admin-plugin-builder-dry-run' => ['path' => '/api/admin/plugin-builder/dry-run', 'methods' => ['POST']],
            'admin-plugin-builder-install' => ['path' => '/api/admin/plugin-builder/install', 'methods' => ['POST']],
            'admin-plugin-builder-export' => ['path' => '/api/admin/plugin-builder/export', 'methods' => ['POST']],
            'admin-plugin-builder-load' => ['path' => '/api/admin/plugin-builder/plugins/{identifier}', 'methods' => ['GET']],
            'admin-plugin-builder-projects-list' => ['path' => '/api/admin/plugin-builder/projects', 'methods' => ['GET']],
            'admin-plugin-builder-projects-create' => ['path' => '/api/admin/plugin-builder/projects', 'methods' => ['POST']],
            'admin-plugin-builder-projects-import' => ['path' => '/api/admin/plugin-builder/projects/import', 'methods' => ['POST']],
            'admin-plugin-builder-projects-get' => ['path' => '/api/admin/plugin-builder/projects/{id}', 'methods' => ['GET']],
            'admin-plugin-builder-projects-update' => ['path' => '/api/admin/plugin-builder/projects/{id}', 'methods' => ['PUT']],
            'admin-plugin-builder-projects-delete' => ['path' => '/api/admin/plugin-builder/projects/{id}', 'methods' => ['DELETE']],
        ];
    }

    private function loadRoutes(): RouteCollection
    {
        App::getInstance(false, true, true);
        $routes = new RouteCollection();
        $file = dirname(__DIR__, 2) . '/app/routes/admin/plugin-builder.php';
        App::getInstance(false, true, true)->registerRouteFile($routes, $file);

        return $routes;
    }
}
