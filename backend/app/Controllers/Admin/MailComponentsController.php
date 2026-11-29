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

use App\Chat\Activity;
use App\Chat\MailComponent;
use App\Helpers\ApiResponse;
use App\Mail\MailTemplateHtml;
use App\Mail\MailTemplateSupport;
use App\CloudFlare\CloudFlareRealIP;
use App\Mail\MailTemplateComponents;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

class MailComponentsController
{
    public function index(Request $request): Response
    {
        MailComponent::ensureBuiltins();
        $components = [];
        foreach (MailComponent::getAll() as $row) {
            $components[] = $this->present($row);
        }

        return ApiResponse::success([
            'components' => $components,
        ], 'Mail components fetched successfully', 200);
    }

    public function show(Request $request, int $id): Response
    {
        MailComponent::ensureBuiltins();
        $row = MailComponent::getById($id);
        if (!$row) {
            return ApiResponse::error('Mail component not found', 'COMPONENT_NOT_FOUND', 404);
        }

        return ApiResponse::success([
            'component' => $this->present($row),
        ], 'Mail component fetched successfully', 200);
    }

    public function create(Request $request): Response
    {
        MailComponent::ensureBuiltins();
        $data = json_decode($request->getContent(), true);
        if (!is_array($data)) {
            return ApiResponse::error('No data provided', 'NO_DATA_PROVIDED', 400);
        }

        $compiled = $this->compileFromInput($data);
        if ($compiled instanceof Response) {
            return $compiled;
        }

        $existing = MailComponent::getBySlug($compiled['slug']);
        if ($existing) {
            return ApiResponse::error('A component with this key already exists', 'COMPONENT_SLUG_TAKEN', 409);
        }

        $id = MailComponent::create([
            'name' => $compiled['name'],
            'slug' => $compiled['slug'],
            'description' => $compiled['description'],
            'blocks' => MailComponent::encodeBlocks($compiled['blocks']),
            'body' => $compiled['body'],
            'locked' => 'false',
        ]);
        if ($id === false) {
            return ApiResponse::error('Failed to create mail component', 'FAILED_TO_CREATE_COMPONENT', 500);
        }

        Activity::createActivity([
            'user_uuid' => $request->attributes->get('user')['uuid'] ?? null,
            'name' => 'mail_components:create',
            'context' => 'Created mail component: ' . $compiled['slug'],
            'ip_address' => CloudFlareRealIP::getRealIP(),
        ]);

        $fresh = MailComponent::getById($id);

        return ApiResponse::success([
            'component' => $this->present($fresh ?? ['id' => $id, ...$compiled, 'locked' => 'false']),
        ], 'Mail component created', 201);
    }

    public function update(Request $request, int $id): Response
    {
        MailComponent::ensureBuiltins();
        $row = MailComponent::getById($id);
        if (!$row) {
            return ApiResponse::error('Mail component not found', 'COMPONENT_NOT_FOUND', 404);
        }

        $data = json_decode($request->getContent(), true);
        if (!is_array($data)) {
            return ApiResponse::error('No data provided', 'NO_DATA_PROVIDED', 400);
        }

        $locked = ($row['locked'] ?? 'false') === 'true';
        if (isset($data['name']) || isset($data['slug']) || isset($data['description']) || array_key_exists('blocks', $data) || array_key_exists('body', $data)) {
            $merged = [
                'name' => $data['name'] ?? $row['name'],
                'slug' => $locked ? $row['slug'] : ($data['slug'] ?? $row['slug']),
                'description' => $data['description'] ?? $row['description'] ?? '',
            ];
            if (array_key_exists('blocks', $data)) {
                $merged['blocks'] = $data['blocks'];
            } elseif (array_key_exists('body', $data)) {
                $merged['body'] = $data['body'];
            } else {
                $storedBlocks = MailComponent::decodeBlocks((string) ($row['blocks'] ?? ''));
                if ($storedBlocks !== []) {
                    $merged['blocks'] = $storedBlocks;
                }
                $merged['body'] = $row['body'] ?? '';
            }
            $compiled = $this->compileFromInput($merged);
            if ($compiled instanceof Response) {
                return $compiled;
            }
            if ($compiled['slug'] !== (string) $row['slug']) {
                $usages = MailTemplateComponents::usages((string) $row['slug']);
                if ($usages !== []) {
                    return ApiResponse::error(
                        'Cannot change the key while this component is still in use',
                        'COMPONENT_SLUG_IN_USE',
                        409,
                        ['used_by' => $usages]
                    );
                }
                $taken = MailComponent::getBySlug($compiled['slug']);
                if ($taken && (int) $taken['id'] !== $id) {
                    return ApiResponse::error('A component with this key already exists', 'COMPONENT_SLUG_TAKEN', 409);
                }
            }
            $updated = MailComponent::update($id, [
                'name' => $compiled['name'],
                'slug' => $compiled['slug'],
                'description' => $compiled['description'],
                'blocks' => MailComponent::encodeBlocks($compiled['blocks']),
                'body' => $compiled['body'],
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
            if (!$updated) {
                return ApiResponse::error('Failed to update mail component', 'FAILED_TO_UPDATE_COMPONENT', 500);
            }
        }

        Activity::createActivity([
            'user_uuid' => $request->attributes->get('user')['uuid'] ?? null,
            'name' => 'mail_components:update',
            'context' => 'Updated mail component: ' . ($compiled['slug'] ?? $row['slug']),
            'ip_address' => CloudFlareRealIP::getRealIP(),
        ]);

        $fresh = MailComponent::getById($id);

        return ApiResponse::success([
            'component' => $this->present($fresh ?? $row),
        ], 'Mail component updated', 200);
    }

    public function delete(Request $request, int $id): Response
    {
        MailComponent::ensureBuiltins();
        $row = MailComponent::getById($id);
        if (!$row) {
            return ApiResponse::error('Mail component not found', 'COMPONENT_NOT_FOUND', 404);
        }
        if (($row['locked'] ?? 'false') === 'true') {
            return ApiResponse::error('Built-in components cannot be deleted', 'COMPONENT_LOCKED', 400);
        }

        $usages = MailTemplateComponents::usages((string) $row['slug']);
        $force = filter_var($request->query->get('force', $request->request->get('force', false)), FILTER_VALIDATE_BOOLEAN);
        if ($usages !== [] && !$force) {
            return ApiResponse::error(
                'This component is still used by templates or other components',
                'COMPONENT_IN_USE',
                409,
                ['used_by' => $usages]
            );
        }

        if (!MailComponent::delete($id)) {
            return ApiResponse::error('Failed to delete mail component', 'FAILED_TO_DELETE_COMPONENT', 500);
        }

        Activity::createActivity([
            'user_uuid' => $request->attributes->get('user')['uuid'] ?? null,
            'name' => 'mail_components:delete',
            'context' => 'Deleted mail component: ' . $row['slug'],
            'ip_address' => CloudFlareRealIP::getRealIP(),
        ]);

        return ApiResponse::success([
            'used_by' => $usages,
        ], 'Mail component deleted', 200);
    }

    public function duplicate(Request $request, int $id): Response
    {
        MailComponent::ensureBuiltins();
        $row = MailComponent::getById($id);
        if (!$row) {
            return ApiResponse::error('Mail component not found', 'COMPONENT_NOT_FOUND', 404);
        }

        $base = (string) $row['slug'];
        $candidate = null;
        for ($suffix = 0; $suffix < 100; ++$suffix) {
            $ending = $suffix === 0 ? '_copy' : '_copy_' . ($suffix + 1);
            $slug = MailTemplateComponents::normalizeSlug(substr($base, 0, 64 - strlen($ending)) . $ending);
            if ($slug !== '' && !MailComponent::getBySlug($slug)) {
                $candidate = $slug;
                break;
            }
        }
        if ($candidate === null) {
            return ApiResponse::error('Could not find a unique key for the copy', 'COMPONENT_SLUG_TAKEN', 409);
        }

        $newId = MailComponent::create([
            'name' => (string) $row['name'] . ' copy',
            'slug' => $candidate,
            'description' => (string) ($row['description'] ?? ''),
            'blocks' => (string) ($row['blocks'] ?? '[]'),
            'body' => (string) ($row['body'] ?? ''),
            'locked' => 'false',
        ]);
        if ($newId === false) {
            return ApiResponse::error('Failed to duplicate mail component', 'FAILED_TO_DUPLICATE_COMPONENT', 500);
        }

        Activity::createActivity([
            'user_uuid' => $request->attributes->get('user')['uuid'] ?? null,
            'name' => 'mail_components:duplicate',
            'context' => 'Duplicated mail component: ' . $row['slug'] . ' → ' . $candidate,
            'ip_address' => CloudFlareRealIP::getRealIP(),
        ]);

        $fresh = MailComponent::getById($newId);

        return ApiResponse::success([
            'component' => $this->present($fresh ?? ['id' => $newId, 'slug' => $candidate]),
        ], 'Mail component duplicated', 201);
    }

    public function reset(Request $request, int $id): Response
    {
        MailComponent::ensureBuiltins();
        $row = MailComponent::getById($id);
        if (!$row) {
            return ApiResponse::error('Mail component not found', 'COMPONENT_NOT_FOUND', 404);
        }
        $slug = (string) $row['slug'];
        $builtin = MailTemplateComponents::builtins()[$slug] ?? null;
        if (!is_array($builtin)) {
            return ApiResponse::error('This component has no default to restore', 'NO_DEFAULT_COMPONENT', 400);
        }

        $updated = MailComponent::update($id, [
            'name' => $builtin['name'],
            'description' => $builtin['description'],
            'blocks' => MailComponent::encodeBlocks($builtin['blocks']),
            'body' => MailTemplateHtml::compileFragment($builtin['blocks']),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        if (!$updated) {
            return ApiResponse::error('Failed to reset mail component', 'FAILED_TO_RESET_COMPONENT', 500);
        }

        Activity::createActivity([
            'user_uuid' => $request->attributes->get('user')['uuid'] ?? null,
            'name' => 'mail_components:reset',
            'context' => 'Reset mail component to default: ' . $slug,
            'ip_address' => CloudFlareRealIP::getRealIP(),
        ]);

        $fresh = MailComponent::getById($id);

        return ApiResponse::success([
            'component' => $this->present($fresh ?? $row),
        ], 'Mail component reset to default', 200);
    }

    public function preview(Request $request): Response
    {
        $data = json_decode($request->getContent(), true);
        if (!is_array($data)) {
            return ApiResponse::error('No data provided', 'NO_DATA_PROVIDED', 400);
        }

        $blocks = is_array($data['blocks'] ?? null) ? $data['blocks'] : null;
        $body = isset($data['body']) && is_string($data['body']) ? $data['body'] : '';
        $slug = isset($data['slug']) && is_string($data['slug']) ? MailTemplateComponents::normalizeSlug($data['slug']) : '';
        if ($blocks === null && $body === '' && $slug !== '') {
            $row = MailComponent::getBySlug($slug);
            if (!$row) {
                return ApiResponse::error('Mail component not found', 'COMPONENT_NOT_FOUND', 404);
            }
            $loadedBlocks = MailComponent::decodeBlocks((string) ($row['blocks'] ?? ''));
            $body = (string) ($row['body'] ?? '');
            if ($loadedBlocks !== []) {
                $blocks = $loadedBlocks;
            }
        }
        if ($blocks !== null) {
            $body = MailTemplateHtml::compileFragment($blocks);
        }
        if ($body === '') {
            return ApiResponse::error('A body or blocks are required', 'MISSING_REQUIRED_FIELDS', 400);
        }

        $fragment = MailTemplateHtml::stripSpec($body);
        $missing = [];
        $cycles = [];
        $expanded = MailTemplateComponents::expand($fragment, true, $slug !== '' ? [$slug] : [], $missing, $cycles);
        $document = MailTemplateHtml::wrapDocument($expanded, [
            'title' => isset($data['name']) && is_string($data['name']) ? $data['name'] : '{app_name}',
        ]);
        $values = MailTemplateSupport::globalValues(is_array($data['values'] ?? null) ? $data['values'] : []);
        $preview = MailTemplateSupport::preview('{app_name}', $document, $values, ['app_logo_html'], array_keys($values), false);

        return ApiResponse::success([
            'html' => $preview['html'],
            'text' => $preview['text'],
            'source_html' => $body,
            'builder_supported' => MailTemplateHtml::hasSpec($body) && MailTemplateHtml::matchesSpec($body),
            'blocks' => MailTemplateHtml::parseSpec($body)['blocks'] ?? $blocks,
            'missing_components' => array_values(array_unique($missing)),
            'component_cycles' => array_values(array_unique($cycles)),
        ], 'Mail component preview rendered successfully', 200);
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function present(array $row): array
    {
        $slug = (string) ($row['slug'] ?? '');
        $blocks = MailComponent::decodeBlocks((string) ($row['blocks'] ?? ''));
        if ($blocks === []) {
            $spec = MailTemplateHtml::parseSpec((string) ($row['body'] ?? ''));
            $blocks = $spec['blocks'] ?? [];
        }
        $usages = $slug !== '' ? MailTemplateComponents::usages($slug) : [];

        return [
            'id' => (int) ($row['id'] ?? 0),
            'name' => (string) ($row['name'] ?? ''),
            'slug' => $slug,
            'description' => (string) ($row['description'] ?? ''),
            'body' => (string) ($row['body'] ?? ''),
            'blocks' => $blocks,
            'locked' => ($row['locked'] ?? 'false') === 'true',
            'builtin' => MailTemplateComponents::isBuiltin($slug),
            'used_by' => $usages,
            'used_by_count' => count($usages),
            'created_at' => (string) ($row['created_at'] ?? ''),
            'updated_at' => (string) ($row['updated_at'] ?? ''),
        ];
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array{name: string, slug: string, description: string, blocks: list<array<string, mixed>>, body: string}|Response
     */
    private function compileFromInput(array $data): array | Response
    {
        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '') {
            return ApiResponse::error('A name is required', 'MISSING_REQUIRED_FIELDS', 400);
        }
        if (strlen($name) > 255) {
            return ApiResponse::error('Name is too long', 'INVALID_DATA_LENGTH', 400);
        }

        $slug = MailTemplateComponents::normalizeSlug((string) ($data['slug'] ?? $name));
        if ($slug === '') {
            return ApiResponse::error('A valid key is required (letters, numbers, underscores)', 'INVALID_COMPONENT_SLUG', 400);
        }

        $description = trim((string) ($data['description'] ?? ''));
        if (strlen($description) > 500) {
            return ApiResponse::error('Description is too long', 'INVALID_DATA_LENGTH', 400);
        }

        $blocks = is_array($data['blocks'] ?? null) ? $data['blocks'] : null;
        $body = isset($data['body']) && is_string($data['body']) ? $data['body'] : '';
        if ($blocks !== null) {
            foreach ($blocks as $block) {
                if (!is_array($block) || ($block['type'] ?? '') !== 'component') {
                    continue;
                }
                $child = MailTemplateComponents::normalizeSlug((string) ($block['slug'] ?? $block['key'] ?? ''));
                if ($child !== '' && MailTemplateComponents::wouldCycle($slug, $child)) {
                    return ApiResponse::error('A component cannot include itself or a cycle', 'COMPONENT_CYCLE', 400);
                }
            }
            $body = MailTemplateHtml::compileFragment($blocks);
        } elseif ($body !== '') {
            $body = MailTemplateHtml::sanitizeStoredBody($body);
            $spec = MailTemplateHtml::parseSpec($body);
            $blocks = $spec['blocks'] ?? [];
        } else {
            return ApiResponse::error('A body or blocks are required', 'MISSING_REQUIRED_FIELDS', 400);
        }

        foreach (MailTemplateHtml::extractComponentSlugs($body) as $child) {
            if (MailTemplateComponents::wouldCycle($slug, $child)) {
                return ApiResponse::error('A component cannot include itself or a cycle', 'COMPONENT_CYCLE', 400);
            }
        }

        if (trim(MailTemplateHtml::stripSpec($body)) === '' && $blocks === []) {
            return ApiResponse::error('Component body cannot be empty', 'INVALID_DATA_LENGTH', 400);
        }

        return [
            'name' => $name,
            'slug' => $slug,
            'description' => $description,
            'blocks' => $blocks,
            'body' => $body,
        ];
    }
}
