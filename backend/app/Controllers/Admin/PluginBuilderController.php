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

namespace App\Controllers\Admin;

use App\App;
use App\Helpers\DemoGuard;
use App\Helpers\ApiResponse;
use App\Config\ConfigInterface;
use App\Plugins\PluginSettings;
use App\Plugins\PluginPermissions;
use App\Plugins\Builder\PluginBuilderSpec;
use App\Plugins\Builder\PluginBuilderGraph;
use App\Plugins\Builder\PluginBuilderCatalog;
use Symfony\Component\HttpFoundation\Request;
use App\Plugins\Builder\PluginBuilderProjects;
use Symfony\Component\HttpFoundation\Response;
use App\Plugins\Builder\PluginBuilderGenerator;
use App\Plugins\Builder\PluginBuilderInstaller;
use App\Plugins\Builder\PluginBuilderConflictException;
use App\Plugins\Builder\PluginBuilderNotFoundException;

/**
 * Visual plugin builder endpoints for the developer plugin manager.
 */
class PluginBuilderController
{
    private ?PluginBuilderInstaller $installer;
    private ?PluginBuilderProjects $projects;

    public function __construct(?PluginBuilderInstaller $installer = null, ?PluginBuilderProjects $projects = null)
    {
        $this->installer = $installer;
        $this->projects = $projects;
    }

    public function catalog(Request $request): Response
    {
        if (($deny = $this->denyUnlessDeveloper()) !== null) {
            return $deny;
        }

        return ApiResponse::success(PluginBuilderCatalog::all(), 'Plugin builder catalog fetched', 200);
    }

    public function preset(Request $request, string $preset): Response
    {
        if (($deny = $this->denyUnlessDeveloper()) !== null) {
            return $deny;
        }
        $presetData = PluginBuilderCatalog::preset($preset);
        if ($presetData === null || !is_array($presetData['spec'] ?? null)) {
            return ApiResponse::error('Preset not found', 'PRESET_NOT_FOUND', 404);
        }

        return ApiResponse::success([
            'id' => $presetData['id'] ?? $preset,
            'name' => $presetData['name'] ?? $preset,
            'description' => $presetData['description'] ?? '',
            'spec' => PluginBuilderSpec::normalize($presetData['spec']),
        ], 'Preset loaded', 200);
    }

    /**
     * Validate a spec and return the generated file tree.
     */
    public function generate(Request $request): Response
    {
        if (($deny = $this->denyUnlessDeveloper()) !== null) {
            return $deny;
        }
        [$spec, $errors] = $this->specFromRequest($request);
        if ($spec === null) {
            return ApiResponse::error('Invalid request body', 'INVALID_BODY', 400);
        }
        $files = [];
        if ($errors === []) {
            $generated = PluginBuilderGenerator::generate($spec);
            $errors = PluginBuilderGenerator::lintFiles($generated['files']);
            $files = PluginBuilderInstaller::fileTree($generated['files']);
        }
        $existing = $this->installer()->inspect($spec['meta']['identifier']);

        return ApiResponse::success([
            'valid' => $errors === [],
            'errors' => $errors,
            'spec' => $spec,
            'files' => $files,
            'existing' => $existing === null ? null : ['exists' => $existing['exists'], 'has_builder' => $existing['has_builder']],
        ], 'Plugin generated', 200);
    }

    /**
     * Render the live preview HTML for one page or widget of the spec.
     */
    public function preview(Request $request): Response
    {
        if (($deny = $this->denyUnlessDeveloper()) !== null) {
            return $deny;
        }
        $body = json_decode($request->getContent(), true);
        if (!is_array($body)) {
            return ApiResponse::error('Invalid request body', 'INVALID_BODY', 400);
        }
        $spec = PluginBuilderSpec::normalize($body['spec'] ?? []);
        $kind = ($body['kind'] ?? 'page') === 'widget' ? 'widget' : 'page';
        $targetId = is_string($body['id'] ?? null) ? $body['id'] : '';
        $list = $kind === 'widget' ? $spec['widgets'] : $spec['pages'];
        $target = null;
        foreach ($list as $item) {
            if ($item['id'] === $targetId) {
                $target = $item;
                break;
            }
        }
        if ($target === null) {
            $target = $list[0] ?? null;
        }
        if ($target === null) {
            return ApiResponse::success(['html' => ''], 'Nothing to preview', 200);
        }
        $area = $kind === 'widget' ? PluginBuilderGenerator::widgetArea($target['page']) : $target['area'];
        $html = PluginBuilderGenerator::previewHtml($spec, $target['blocks'], $target['title'] !== '' ? $target['title'] : $target['id'], $area, $kind === 'widget');

        return ApiResponse::success(['html' => $html, 'id' => $target['id'], 'kind' => $kind], 'Preview rendered', 200);
    }

    public function install(Request $request): Response
    {
        if (($deny = $this->denyUnlessDeveloper(true)) !== null) {
            return $deny;
        }
        [$spec, $errors] = $this->specFromRequest($request);
        if ($spec === null) {
            return ApiResponse::error('Invalid request body', 'INVALID_BODY', 400);
        }
        if ($errors === []) {
            $errors = PluginBuilderGenerator::lintFiles(PluginBuilderGenerator::generate($spec)['files']);
        }
        if ($errors !== []) {
            return ApiResponse::error($errors[0], 'BUILDER_SPEC_INVALID', 422, ['errors' => $errors]);
        }
        $body = json_decode($request->getContent(), true);
        $force = is_array($body) && !empty($body['force']);

        try {
            $staged = $this->installer()->stage($spec, $force);
        } catch (PluginBuilderConflictException $e) {
            return ApiResponse::error($e->getMessage(), 'PLUGIN_EXISTS', 409);
        } catch (\Throwable $e) {
            return ApiResponse::error('Failed to prepare the plugin: ' . $e->getMessage(), 'BUILDER_STAGE_FAILED', 500);
        }

        $response = CloudPluginsController::getInstance()->performAddonInstall($staged['dir'], $staged['identifier']);
        if (is_dir($staged['dir'])) {
            PluginBuilderInstaller::rrmdir($staged['dir']);
        }
        if ($response->getStatusCode() >= 300) {
            return $response;
        }

        $identifier = $staged['identifier'];
        try {
            $spells = [];
            foreach ($spec['pages'] as $page) {
                if ($page['area'] === 'server') {
                    $spells = array_merge($spells, $page['allowed_spells']);
                }
            }
            PluginSettings::setSettings($identifier, 'plugin-sidebar-server-allowedOnlyOnSpells', [
                'value' => (string) json_encode(array_values(array_unique($spells))),
            ]);
            PluginPermissions::resetCache();
        } catch (\Throwable $e) {
            App::getInstance(true)->getLogger()->warning('Plugin builder post-install step failed for ' . $identifier . ': ' . $e->getMessage());
        }

        $migrationLines = [];
        $migrationFailed = false;
        try {
            $result = \App\Plugins\PluginMigrations::run($identifier);
            $migrationLines = $result['lines'];
            $migrationFailed = $result['failed'] > 0;
        } catch (\Throwable $e) {
            $migrationFailed = true;
            $migrationLines[] = $e->getMessage();
        }

        $payload = [
            'identifier' => $identifier,
            'files' => $staged['files'],
            'migrations' => $staged['migrations'],
            'migration_warnings' => $staged['migration_warnings'],
            'migration_log' => $migrationLines,
        ];
        if ($migrationFailed) {
            return ApiResponse::error(
                'Schema changes could not be applied: ' . implode(' ', $migrationLines),
                'ADDON_MIGRATION_FAILED',
                422,
                $payload
            );
        }
        $pending = [];
        try {
            $pending = \App\Plugins\PluginMigrations::pending($identifier);
        } catch (\Throwable $e) {
            $pending = [];
        }
        if ($pending !== [] && $staged['migrations'] !== []) {
            return ApiResponse::error(
                'Schema changes were not applied: ' . implode(', ', $pending),
                'ADDON_MIGRATION_FAILED',
                422,
                $payload + ['pending_migrations' => $pending]
            );
        }

        return ApiResponse::success($payload, 'Plugin installed', 200);
    }

    public function export(Request $request): Response
    {
        if (($deny = $this->denyUnlessDeveloper()) !== null) {
            return $deny;
        }
        [$spec, $errors] = $this->specFromRequest($request);
        if ($spec === null) {
            return ApiResponse::error('Invalid request body', 'INVALID_BODY', 400);
        }
        if ($errors !== []) {
            return ApiResponse::error($errors[0], 'BUILDER_SPEC_INVALID', 422, ['errors' => $errors]);
        }

        try {
            $export = $this->installer()->export($spec);
        } catch (PluginBuilderNotFoundException $e) {
            return ApiResponse::error($e->getMessage(), 'PLUGIN_NOT_FOUND', 404);
        } catch (\Throwable $e) {
            return ApiResponse::error('Failed to export the plugin: ' . $e->getMessage(), 'BUILDER_EXPORT_FAILED', 500);
        }

        return new Response($export['contents'], 200, [
            'Content-Type' => 'application/octet-stream',
            'Content-Disposition' => 'attachment; filename="' . $export['filename'] . '"',
            'Content-Length' => (string) strlen($export['contents']),
            'Cache-Control' => 'no-store',
        ]);
    }

    public function load(Request $request, string $identifier): Response
    {
        if (($deny = $this->denyUnlessDeveloper()) !== null) {
            return $deny;
        }
        $info = $this->installer()->inspect($identifier);
        if ($info === null || !$info['exists']) {
            return ApiResponse::error('Plugin not found', 'PLUGIN_NOT_FOUND', 404);
        }
        if (!$info['has_builder']) {
            return ApiResponse::error('This plugin was not created with the plugin builder', 'NOT_BUILDER_PLUGIN', 422);
        }
        $spec = $this->installer()->loadSpec($identifier);
        if ($spec === null) {
            return ApiResponse::error('builder.json could not be read', 'BUILDER_SPEC_UNREADABLE', 422);
        }

        return ApiResponse::success(['spec' => $spec], 'Plugin loaded', 200);
    }

    public function dryRun(Request $request): Response
    {
        if (($deny = $this->denyUnlessDeveloper()) !== null) {
            return $deny;
        }
        [$spec, $errors] = $this->specFromRequest($request);
        if ($spec === null) {
            return ApiResponse::error('A plugin definition is required', 'BUILDER_SPEC_INVALID', 400);
        }
        $body = json_decode($request->getContent(), true);
        $graphId = is_array($body) ? (string) ($body['graph_id'] ?? '') : '';
        $input = is_array($body) && is_array($body['input'] ?? null) ? $body['input'] : [];
        if ($graphId === '') {
            return ApiResponse::error('Pick a logic graph to test', 'BUILDER_SPEC_INVALID', 400);
        }
        $result = PluginBuilderGraph::dryRun($spec, $graphId, $input);
        $response = $result['response'] ?? null;
        $responseStatus = $response instanceof Response ? $response->getStatusCode() : null;
        $responseBody = $response instanceof Response ? json_decode((string) $response->getContent(), true) : null;

        return ApiResponse::success([
            'result' => $result['result'],
            'trace' => $result['trace'],
            'error' => $result['error'],
            // Status and message of the response the graph finished with (json_response), if any.
            'response_status' => $responseStatus,
            'response_message' => is_array($responseBody) && is_string($responseBody['message'] ?? null)
                ? $responseBody['message']
                : null,
        ], $result['error'] === null ? 'Graph ran' : 'Graph finished with an error', 200);
    }

    public function listProjects(Request $request): Response
    {
        if (($deny = $this->denyUnlessDeveloper()) !== null) {
            return $deny;
        }

        try {
            return ApiResponse::success(['projects' => $this->projects()->list()], 'Projects listed', 200);
        } catch (\Throwable $e) {
            return ApiResponse::error('Could not list projects: ' . $e->getMessage(), 'BUILDER_PROJECTS_FAILED', 500);
        }
    }

    public function createProject(Request $request): Response
    {
        if (($deny = $this->denyUnlessDeveloper(true)) !== null) {
            return $deny;
        }
        $body = json_decode($request->getContent(), true);
        if (!is_array($body)) {
            return ApiResponse::error('Invalid request body', 'INVALID_BODY', 400);
        }

        $presetId = is_string($body['preset'] ?? null) ? trim((string) $body['preset']) : '';
        $spec = is_array($body['spec'] ?? null) ? $body['spec'] : null;
        if ($spec === null && $presetId !== '') {
            $preset = PluginBuilderCatalog::preset($presetId);
            if ($preset === null || !is_array($preset['spec'] ?? null)) {
                return ApiResponse::error('Preset not found', 'PRESET_NOT_FOUND', 404);
            }
            $spec = $preset['spec'];
        }
        if ($spec === null) {
            $blank = PluginBuilderCatalog::preset('blank');
            $spec = is_array($blank) && is_array($blank['spec'] ?? null)
                ? $blank['spec']
                : PluginBuilderSpec::normalize([]);
        }

        try {
            $project = $this->projects()->create($spec, [
                'name' => $body['name'] ?? null,
                'description' => $body['description'] ?? null,
                'demo' => !empty($body['demo']),
                'tip_step' => (int) ($body['tip_step'] ?? ($body['demo'] ? 1 : 0)),
            ]);
        } catch (\Throwable $e) {
            return ApiResponse::error('Could not create the project: ' . $e->getMessage(), 'BUILDER_PROJECT_CREATE_FAILED', 500);
        }

        return ApiResponse::success(['project' => $project], 'Project created', 201);
    }

    public function getProject(Request $request, string $id): Response
    {
        if (($deny = $this->denyUnlessDeveloper()) !== null) {
            return $deny;
        }
        $project = $this->projects()->get($id);
        if ($project === null) {
            return ApiResponse::error('Project not found', 'BUILDER_PROJECT_NOT_FOUND', 404);
        }

        return ApiResponse::success(['project' => $project], 'Project loaded', 200);
    }

    public function updateProject(Request $request, string $id): Response
    {
        if (($deny = $this->denyUnlessDeveloper(true)) !== null) {
            return $deny;
        }
        $body = json_decode($request->getContent(), true);
        if (!is_array($body)) {
            return ApiResponse::error('Invalid request body', 'INVALID_BODY', 400);
        }

        try {
            $project = $this->projects()->update($id, $body);
        } catch (\Throwable $e) {
            return ApiResponse::error('Could not save the project: ' . $e->getMessage(), 'BUILDER_PROJECT_SAVE_FAILED', 500);
        }
        if ($project === null) {
            return ApiResponse::error('Project not found', 'BUILDER_PROJECT_NOT_FOUND', 404);
        }

        return ApiResponse::success(['project' => $project], 'Project saved', 200);
    }

    public function deleteProject(Request $request, string $id): Response
    {
        if (($deny = $this->denyUnlessDeveloper(true)) !== null) {
            return $deny;
        }
        if (!$this->projects()->delete($id)) {
            return ApiResponse::error('Project not found', 'BUILDER_PROJECT_NOT_FOUND', 404);
        }

        return ApiResponse::success(['id' => $id], 'Project deleted', 200);
    }

    public function importProject(Request $request): Response
    {
        if (($deny = $this->denyUnlessDeveloper(true)) !== null) {
            return $deny;
        }

        $filename = '';
        $raw = '';
        $uploaded = $request->files->get('file');
        if ($uploaded) {
            if (!$uploaded->isValid()) {
                return ApiResponse::error('Invalid file upload', 'INVALID_UPLOAD', 400);
            }
            if ($uploaded->getSize() > 20 * 1024 * 1024) {
                return ApiResponse::error('File is too large (max 20MB)', 'UPLOAD_TOO_LARGE', 413);
            }
            $filename = (string) $uploaded->getClientOriginalName();
            $raw = (string) file_get_contents($uploaded->getPathname());
        } else {
            $body = json_decode($request->getContent(), true);
            if (is_array($body)) {
                if (is_array($body['spec'] ?? null) || is_array($body['project'] ?? null)) {
                    $payload = is_array($body['project'] ?? null) ? $body['project'] : $body;
                    try {
                        $project = $this->projects()->create(
                            is_array($payload['spec'] ?? null) ? $payload['spec'] : $payload,
                            [
                                'name' => $payload['name'] ?? $body['name'] ?? null,
                                'description' => $payload['description'] ?? $body['description'] ?? null,
                            ]
                        );
                    } catch (\Throwable $e) {
                        return ApiResponse::error('Could not import the project: ' . $e->getMessage(), 'BUILDER_PROJECT_IMPORT_FAILED', 500);
                    }

                    return ApiResponse::success(['project' => $project], 'Project imported', 201);
                }
                if (is_string($body['content'] ?? null)) {
                    $raw = (string) $body['content'];
                    $filename = (string) ($body['filename'] ?? 'import.json');
                } elseif (is_string($body['json'] ?? null)) {
                    $raw = (string) $body['json'];
                    $filename = 'import.json';
                }
            }
            if ($raw === '') {
                $raw = $request->getContent();
                $filename = 'import.bin';
            }
        }

        if ($raw === '') {
            return ApiResponse::error('Upload a .fpa or builder.json file', 'INVALID_BODY', 400);
        }

        try {
            $project = $this->projects()->import($raw, $filename);
        } catch (\InvalidArgumentException $e) {
            return ApiResponse::error($e->getMessage(), 'BUILDER_PROJECT_IMPORT_INVALID', 422);
        } catch (\Throwable $e) {
            return ApiResponse::error('Could not import the project: ' . $e->getMessage(), 'BUILDER_PROJECT_IMPORT_FAILED', 500);
        }

        return ApiResponse::success(['project' => $project], 'Project imported', 201);
    }

    /**
     * @return array{0: array<string, mixed>|null, 1: list<string>}
     */
    private function specFromRequest(Request $request): array
    {
        $body = json_decode($request->getContent(), true);
        if (!is_array($body) || !is_array($body['spec'] ?? null)) {
            return [null, []];
        }
        $spec = PluginBuilderSpec::normalize($body['spec']);

        return [$spec, PluginBuilderSpec::validate($spec)];
    }

    private function installer(): PluginBuilderInstaller
    {
        return $this->installer ??= new PluginBuilderInstaller();
    }

    private function projects(): PluginBuilderProjects
    {
        return $this->projects ??= new PluginBuilderProjects();
    }

    private function denyUnlessDeveloper(bool $writes = false): ?Response
    {
        if ($writes && ($demoDeny = DemoGuard::denyIfDemo()) !== null) {
            return $demoDeny;
        }
        $config = App::getInstance(true)->getConfig();
        if ($config->getSetting(ConfigInterface::APP_DEVELOPER_MODE, 'false') === 'false') {
            return ApiResponse::error('The plugin builder is only available in developer mode', 'FORBIDDEN', 403);
        }

        return null;
    }
}
