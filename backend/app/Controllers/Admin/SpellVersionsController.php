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
use App\Chat\Spell;
use App\Chat\Activity;
use App\Chat\SpellRevision;
use App\Helpers\ApiResponse;
use OpenApi\Attributes as OA;
use App\CloudFlare\CloudFlareRealIP;
use App\Services\Spells\SpellSnapshot;
use App\Services\Spells\SpellVersionService;
use Symfony\Component\HttpFoundation\Request;
use App\Services\Spells\SpellVersionException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Spell version history, update checks, safe updates, pinning and rollback.
 */
class SpellVersionsController
{
    /** Spells checked by one bulk check, so a request never runs for minutes. */
    private const BULK_CHECK_LIMIT = 50;

    #[OA\Get(
        path: '/api/admin/spells/{id}/versions',
        summary: 'Spell version state and revision history',
        tags: ['Admin - Spells'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [new OA\Response(response: 200, description: 'Version state and revisions'), new OA\Response(response: 404, description: 'Spell not found')]
    )]
    public function index(Request $request, int $id): Response
    {
        $spell = Spell::getSpellById($id);
        if (!$spell) {
            return ApiResponse::error('Spell not found', 'SPELL_NOT_FOUND', 404);
        }

        return ApiResponse::success([
            'status' => SpellVersionService::status($spell),
            'revisions' => SpellRevision::listForSpell($id),
        ], 'Spell versions fetched', 200);
    }

    #[OA\Get(
        path: '/api/admin/spells/{id}/versions/{revision}',
        summary: 'One spell revision with its changes',
        tags: ['Admin - Spells'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'revision', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [new OA\Response(response: 200, description: 'Revision'), new OA\Response(response: 404, description: 'Not found')]
    )]
    public function show(Request $request, int $id, int $revisionNumber): Response
    {
        $spell = Spell::getSpellById($id);
        if (!$spell) {
            return ApiResponse::error('Spell not found', 'SPELL_NOT_FOUND', 404);
        }
        $revision = SpellRevision::get($id, $revisionNumber);
        if (!$revision) {
            return ApiResponse::error('Revision not found', 'REVISION_NOT_FOUND', 404);
        }
        $previous = $revisionNumber > 1 ? SpellRevision::get($id, $revisionNumber - 1) : null;
        $current = SpellVersionService::currentSnapshot($id) ?? ['spell' => [], 'variables' => []];

        return ApiResponse::success([
            'revision' => SpellVersionService::publicRevision($revision, true),
            'changes' => $previous !== null ? SpellSnapshot::diff($previous['snapshot'], $revision['snapshot']) : null,
            'compared_to_current' => SpellSnapshot::diff($revision['snapshot'], $current),
        ], 'Revision fetched', 200);
    }

    #[OA\Post(
        path: '/api/admin/spells/{id}/versions/check',
        summary: 'Check FeatherCloud or the update URL for a newer version',
        tags: ['Admin - Spells'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [new OA\Response(response: 200, description: 'Version state')]
    )]
    public function check(Request $request, int $id): Response
    {
        $spell = Spell::getSpellById($id);
        if (!$spell) {
            return ApiResponse::error('Spell not found', 'SPELL_NOT_FOUND', 404);
        }

        return $this->guard(static fn () => ApiResponse::success(['status' => SpellVersionService::check($spell)], 'Update check finished', 200));
    }

    #[OA\Get(
        path: '/api/admin/spells/{id}/versions/update/preview',
        summary: 'Preview the update: changed fields, variables and the effect on every server',
        tags: ['Admin - Spells'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [new OA\Response(response: 200, description: 'Update preview')]
    )]
    public function previewUpdate(Request $request, int $id): Response
    {
        $spell = Spell::getSpellById($id);
        if (!$spell) {
            return ApiResponse::error('Spell not found', 'SPELL_NOT_FOUND', 404);
        }

        return $this->guard(static fn () => ApiResponse::success(SpellVersionService::previewUpdate($spell), 'Update preview ready', 200));
    }

    #[OA\Post(
        path: '/api/admin/spells/{id}/versions/update',
        summary: 'Apply the previewed update',
        tags: ['Admin - Spells'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(properties: [
            new OA\Property(property: 'hash', type: 'string', description: 'Hash returned by the preview'),
            new OA\Property(property: 'removed_variables', type: 'string', enum: ['keep', 'delete']),
            new OA\Property(property: 'notify_servers', type: 'boolean'),
            new OA\Property(property: 'changelog', type: 'string', nullable: true),
        ])),
        responses: [new OA\Response(response: 200, description: 'Updated'), new OA\Response(response: 409, description: 'Pinned, or a newer version appeared since the preview')]
    )]
    public function applyUpdate(Request $request, int $id): Response
    {
        $spell = Spell::getSpellById($id);
        if (!$spell) {
            return ApiResponse::error('Spell not found', 'SPELL_NOT_FOUND', 404);
        }
        $body = json_decode($request->getContent(), true);
        if (!is_array($body) || !is_string($body['hash'] ?? null) || $body['hash'] === '') {
            return ApiResponse::error('hash from the preview is required', 'INVALID_REQUEST', 400);
        }
        $options = self::options($body);
        if ($options instanceof Response) {
            return $options;
        }
        if (isset($body['changelog']) && !is_string($body['changelog'])) {
            return ApiResponse::error('changelog must be a string', 'INVALID_REQUEST', 400);
        }
        $options['changelog'] = isset($body['changelog']) ? mb_substr(trim($body['changelog']), 0, 5000) : null;
        $admin = $request->attributes->get('user');

        return $this->guard(function () use ($spell, $body, $options, $admin) {
            $result = SpellVersionService::applyUpdate($spell, $body['hash'], $options, $admin['uuid'] ?? null);
            self::log($admin, 'update_spell_version', 'Updated spell ' . $spell['name'] . ' to ' . ($result['revision']['version_label'] ?? 'the latest version'));
            self::emitUpdated((int) $spell['id'], $admin);

            return ApiResponse::success(self::resultPayload((int) $spell['id'], $result), 'Spell updated', 200);
        });
    }

    #[OA\Get(
        path: '/api/admin/spells/{id}/versions/{revision}/rollback/preview',
        summary: 'Preview a rollback to an older revision',
        tags: ['Admin - Spells'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'revision', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [new OA\Response(response: 200, description: 'Rollback preview')]
    )]
    public function previewRollback(Request $request, int $id, int $revisionNumber): Response
    {
        $spell = Spell::getSpellById($id);
        if (!$spell) {
            return ApiResponse::error('Spell not found', 'SPELL_NOT_FOUND', 404);
        }

        return $this->guard(static fn () => ApiResponse::success(SpellVersionService::previewRollback($spell, $revisionNumber), 'Rollback preview ready', 200));
    }

    #[OA\Post(
        path: '/api/admin/spells/{id}/versions/{revision}/rollback',
        summary: 'Roll the spell back to an older revision',
        tags: ['Admin - Spells'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'revision', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(content: new OA\JsonContent(properties: [
            new OA\Property(property: 'removed_variables', type: 'string', enum: ['keep', 'delete']),
            new OA\Property(property: 'notify_servers', type: 'boolean'),
        ])),
        responses: [new OA\Response(response: 200, description: 'Rolled back')]
    )]
    public function rollback(Request $request, int $id, int $revisionNumber): Response
    {
        $spell = Spell::getSpellById($id);
        if (!$spell) {
            return ApiResponse::error('Spell not found', 'SPELL_NOT_FOUND', 404);
        }
        $content = $request->getContent();
        $body = $content === '' ? [] : json_decode($content, true);
        if (!is_array($body)) {
            return ApiResponse::error('Invalid JSON in request body', 'INVALID_JSON', 400);
        }
        $options = self::options($body);
        if ($options instanceof Response) {
            return $options;
        }
        $admin = $request->attributes->get('user');

        return $this->guard(function () use ($spell, $revisionNumber, $options, $admin) {
            $result = SpellVersionService::rollback($spell, $revisionNumber, $options, $admin['uuid'] ?? null);
            self::log($admin, 'rollback_spell_version', 'Rolled back spell ' . $spell['name'] . ' to revision ' . $revisionNumber);
            self::emitUpdated((int) $spell['id'], $admin);

            return ApiResponse::success(self::resultPayload((int) $spell['id'], $result), 'Spell rolled back', 200);
        });
    }

    #[OA\Patch(
        path: '/api/admin/spells/{id}/versions/settings',
        summary: 'Pin a spell to its version or link it to a FeatherCloud egg',
        tags: ['Admin - Spells'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(properties: [
            new OA\Property(property: 'pinned', type: 'boolean'),
            new OA\Property(property: 'upstream_identifier', type: 'string', nullable: true, description: 'FeatherCloud egg id, null to unlink'),
        ])),
        responses: [new OA\Response(response: 200, description: 'Saved')]
    )]
    public function settings(Request $request, int $id): Response
    {
        $spell = Spell::getSpellById($id);
        if (!$spell) {
            return ApiResponse::error('Spell not found', 'SPELL_NOT_FOUND', 404);
        }
        $body = json_decode($request->getContent(), true);
        if (!is_array($body) || (!array_key_exists('pinned', $body) && !array_key_exists('upstream_identifier', $body))) {
            return ApiResponse::error('Send pinned or upstream_identifier', 'INVALID_REQUEST', 400);
        }
        $admin = $request->attributes->get('user');
        if (array_key_exists('pinned', $body)) {
            if (!is_bool($body['pinned'])) {
                return ApiResponse::error('pinned must be true or false', 'INVALID_REQUEST', 400);
            }
            if (!SpellVersionService::setPinned($id, $body['pinned'])) {
                return ApiResponse::error('Failed to save the pin', 'SPELL_UPDATE_FAILED', 500);
            }
            self::log($admin, $body['pinned'] ? 'pin_spell_version' : 'unpin_spell_version', ($body['pinned'] ? 'Pinned' : 'Unpinned') . ' spell ' . $spell['name']);
        }
        if (array_key_exists('upstream_identifier', $body)) {
            $identifier = $body['upstream_identifier'];
            if ($identifier !== null && (!is_string($identifier) || !preg_match('/^[A-Za-z0-9._-]{1,191}$/', trim($identifier)))) {
                return ApiResponse::error('upstream_identifier must be a FeatherCloud egg id', 'INVALID_REQUEST', 400);
            }
            if (!SpellVersionService::setUpstreamIdentifier($id, $identifier)) {
                return ApiResponse::error('Failed to save the update source', 'SPELL_UPDATE_FAILED', 500);
            }
            self::log($admin, 'link_spell_source', 'Set FeatherCloud source of spell ' . $spell['name'] . ' to ' . ($identifier ?? 'none'));
        }

        return ApiResponse::success(['status' => SpellVersionService::status(Spell::getSpellById($id) ?? $spell)], 'Saved', 200);
    }

    #[OA\Get(
        path: '/api/admin/spell-versions/status',
        summary: 'Last known update state of every spell',
        tags: ['Admin - Spells'],
        responses: [new OA\Response(response: 200, description: 'Update states keyed by spell id')]
    )]
    public function statusAll(Request $request): Response
    {
        $statuses = [];
        foreach (Spell::getAllSpells() as $spell) {
            $statuses[(string) $spell['id']] = SpellVersionService::status($spell);
        }

        return ApiResponse::success(['statuses' => (object) $statuses], 'Spell update states fetched', 200);
    }

    #[OA\Post(
        path: '/api/admin/spell-versions/check',
        summary: 'Check every spell that has an update source (oldest check first)',
        tags: ['Admin - Spells'],
        responses: [new OA\Response(response: 200, description: 'Results per spell')]
    )]
    public function checkAll(Request $request): Response
    {
        $spells = array_values(array_filter(Spell::getAllSpells(), static fn (array $spell): bool => SpellVersionService::upstreamSource($spell) !== null));
        usort($spells, static fn (array $a, array $b): int => strcmp((string) ($a['upstream_checked_at'] ?? ''), (string) ($b['upstream_checked_at'] ?? '')));
        $results = [];
        $errors = [];
        foreach (array_slice($spells, 0, self::BULK_CHECK_LIMIT) as $spell) {
            try {
                $results[(string) $spell['id']] = SpellVersionService::check($spell);
            } catch (SpellVersionException $e) {
                $errors[(string) $spell['id']] = ['code' => $e->getErrorCode(), 'message' => $e->getMessage()];
            } catch (\Throwable $e) {
                App::getInstance(true)->getLogger()->warning('Spell update check failed for ' . $spell['id'] . ': ' . $e->getMessage());
                $errors[(string) $spell['id']] = ['code' => 'SPELL_UPDATE_CHECK_FAILED', 'message' => 'Update check failed'];
            }
        }

        return ApiResponse::success([
            'statuses' => (object) $results,
            'errors' => (object) $errors,
            'checked' => count($results) + count($errors),
            'remaining' => max(0, count($spells) - self::BULK_CHECK_LIMIT),
        ], 'Update check finished', 200);
    }

    /**
     * @return array{removed_variables: string, notify_servers: bool}|Response
     */
    private static function options(array $body): array | Response
    {
        $removed = $body['removed_variables'] ?? SpellVersionService::REMOVED_KEEP;
        if (!in_array($removed, [SpellVersionService::REMOVED_KEEP, SpellVersionService::REMOVED_DELETE], true)) {
            return ApiResponse::error('removed_variables must be keep or delete', 'INVALID_REQUEST', 400);
        }
        $notify = $body['notify_servers'] ?? false;
        if (!is_bool($notify)) {
            return ApiResponse::error('notify_servers must be true or false', 'INVALID_REQUEST', 400);
        }
        $localHash = $body['local_hash'] ?? null;
        if ($localHash !== null && (!is_string($localHash) || !preg_match('/^[a-f0-9]{64}$/i', $localHash))) {
            return ApiResponse::error('local_hash must be the hash from the preview', 'INVALID_REQUEST', 400);
        }

        return ['removed_variables' => $removed, 'notify_servers' => $notify, 'preview_local_hash' => $localHash === null ? null : strtolower($localHash)];
    }

    private static function resultPayload(int $spellId, array $result): array
    {
        $spell = Spell::getSpellById($spellId);

        return [
            'spell' => $spell,
            'status' => $spell ? SpellVersionService::status($spell) : null,
            'revision' => isset($result['revision']) && is_array($result['revision']) ? SpellVersionService::publicRevision($result['revision']) : null,
            'diff' => $result['diff'] ?? null,
            'variable_plan' => $result['plan'] ?? null,
        ];
    }

    private function guard(callable $action): Response
    {
        try {
            return $action();
        } catch (SpellVersionException $e) {
            return ApiResponse::error($e->getMessage(), $e->getErrorCode(), $e->getStatus());
        } catch (\Throwable $e) {
            App::getInstance(true)->getLogger()->error('Spell version action failed: ' . $e->getMessage());

            return ApiResponse::error('Spell version action failed', 'SPELL_VERSION_ERROR', 500);
        }
    }

    private static function log(?array $admin, string $name, string $context): void
    {
        try {
            self::writeActivity($admin, $name, $context);
        } catch (\Throwable $e) {
            // The spell change is already committed: a failed activity entry must not turn it into an error.
            App::getInstance(true)->getLogger()->warning('Could not log spell version activity: ' . $e->getMessage());
        }
    }

    private static function writeActivity(?array $admin, string $name, string $context): void
    {
        Activity::createActivity([
            'user_uuid' => $admin['uuid'] ?? null,
            'name' => $name,
            'context' => $context,
            'ip_address' => CloudFlareRealIP::getRealIP(),
        ]);
    }

    private static function emitUpdated(int $spellId, ?array $admin): void
    {
        global $eventManager;
        if (isset($eventManager)) {
            $eventManager->emit(\App\Plugins\Events\Events\SpellsEvent::onSpellUpdated(), [
                'spell' => Spell::getSpellById($spellId),
                'updated_data' => [],
                'updated_by' => $admin,
            ]);
        }
    }
}
