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
use App\Permissions;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\RouteCollection;
use App\Controllers\Admin\PluginBuilderController;

return function (RouteCollection $routes): void {
    $app = App::getInstance(true);

    $app->registerAdminRoute($routes, 'admin-plugin-builder-catalog', '/api/admin/plugin-builder/catalog', function (Request $request) {
        return (new PluginBuilderController())->catalog($request);
    }, Permissions::ADMIN_ROOT);

    $app->registerAdminRoute($routes, 'admin-plugin-builder-preset', '/api/admin/plugin-builder/presets/{preset}', function (Request $request, array $args) {
        return (new PluginBuilderController())->preset($request, (string) ($args['preset'] ?? ''));
    }, Permissions::ADMIN_ROOT);

    $app->registerAdminRoute($routes, 'admin-plugin-builder-generate', '/api/admin/plugin-builder/generate', function (Request $request) {
        return (new PluginBuilderController())->generate($request);
    }, Permissions::ADMIN_ROOT, ['POST']);

    $app->registerAdminRoute($routes, 'admin-plugin-builder-preview', '/api/admin/plugin-builder/preview', function (Request $request) {
        return (new PluginBuilderController())->preview($request);
    }, Permissions::ADMIN_ROOT, ['POST']);

    $app->registerAdminRoute($routes, 'admin-plugin-builder-dry-run', '/api/admin/plugin-builder/dry-run', function (Request $request) {
        return (new PluginBuilderController())->dryRun($request);
    }, Permissions::ADMIN_ROOT, ['POST']);

    $app->registerAdminRoute($routes, 'admin-plugin-builder-install', '/api/admin/plugin-builder/install', function (Request $request) {
        return (new PluginBuilderController())->install($request);
    }, Permissions::ADMIN_ROOT, ['POST']);

    $app->registerAdminRoute($routes, 'admin-plugin-builder-export', '/api/admin/plugin-builder/export', function (Request $request) {
        return (new PluginBuilderController())->export($request);
    }, Permissions::ADMIN_ROOT, ['POST']);

    $app->registerAdminRoute($routes, 'admin-plugin-builder-load', '/api/admin/plugin-builder/plugins/{identifier}', function (Request $request, array $args) {
        return (new PluginBuilderController())->load($request, (string) ($args['identifier'] ?? ''));
    }, Permissions::ADMIN_ROOT);

    $app->registerAdminRoute($routes, 'admin-plugin-builder-projects-list', '/api/admin/plugin-builder/projects', function (Request $request) {
        return (new PluginBuilderController())->listProjects($request);
    }, Permissions::ADMIN_ROOT);

    $app->registerAdminRoute($routes, 'admin-plugin-builder-projects-create', '/api/admin/plugin-builder/projects', function (Request $request) {
        return (new PluginBuilderController())->createProject($request);
    }, Permissions::ADMIN_ROOT, ['POST']);

    $app->registerAdminRoute($routes, 'admin-plugin-builder-projects-import', '/api/admin/plugin-builder/projects/import', function (Request $request) {
        return (new PluginBuilderController())->importProject($request);
    }, Permissions::ADMIN_ROOT, ['POST']);

    $app->registerAdminRoute($routes, 'admin-plugin-builder-projects-get', '/api/admin/plugin-builder/projects/{id}', function (Request $request, array $args) {
        return (new PluginBuilderController())->getProject($request, (string) ($args['id'] ?? ''));
    }, Permissions::ADMIN_ROOT);

    $app->registerAdminRoute($routes, 'admin-plugin-builder-projects-update', '/api/admin/plugin-builder/projects/{id}', function (Request $request, array $args) {
        return (new PluginBuilderController())->updateProject($request, (string) ($args['id'] ?? ''));
    }, Permissions::ADMIN_ROOT, ['PUT']);

    $app->registerAdminRoute($routes, 'admin-plugin-builder-projects-delete', '/api/admin/plugin-builder/projects/{id}', function (Request $request, array $args) {
        return (new PluginBuilderController())->deleteProject($request, (string) ($args['id'] ?? ''));
    }, Permissions::ADMIN_ROOT, ['DELETE']);
};
