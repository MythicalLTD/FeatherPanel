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

namespace App\Controllers\User\WebSpaces;

use App\Chat\WebNode;
use App\Chat\WebSpace;
use App\Helpers\ApiResponse;
use App\Helpers\WebSpaceGateway;
use App\Helpers\WebSpaceDaemonSync;
use App\WebSpaceSubuserPermissions;
use App\Helpers\FeatherQuilldClient;
use App\Helpers\WebSpaceActivityLogger;
use App\Helpers\CheckWebSpacePermission;
use App\Helpers\WebSpacePerformanceSettings;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Per-WebSpace performance settings: on-the-fly WebP/AVIF images and static cache headers on the
 * web node's reverse proxy, plus image cache status and purge (handled by the daemon).
 */
class WebSpacePerformanceController
{
    private const MAX_PURGE_PATHS = 500;

    public function getSettings(Request $request, string $uuidShort): Response
    {
        $ctx = $this->resolve($request, $uuidShort, WebSpaceSubuserPermissions::SETTINGS_READ);
        if ($ctx instanceof Response) {
            return $ctx;
        }

        return ApiResponse::success(WebSpacePerformanceSettings::normalize($ctx['space']['performance_settings'] ?? null), 'OK', 200);
    }

    public function updateSettings(Request $request, string $uuidShort): Response
    {
        $ctx = $this->resolve($request, $uuidShort, WebSpaceSubuserPermissions::SETTINGS_UPDATE);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        $patch = json_decode($request->getContent(), true);
        if (!is_array($patch)) {
            return ApiResponse::error('Invalid JSON payload', 'INVALID_JSON', 400);
        }
        $space = $ctx['space'];
        $applied = WebSpacePerformanceSettings::apply(
            WebSpacePerformanceSettings::normalize($space['performance_settings'] ?? null),
            $patch,
        );
        if ($applied['error'] !== null) {
            return ApiResponse::error($applied['error'], 'INVALID_PERFORMANCE_SETTINGS', 422, ['field' => $applied['field']]);
        }

        if (!WebSpace::update((string) $space['uuid'], ['performance_settings' => $applied['settings']])) {
            return ApiResponse::error('Failed to save performance settings', 'UPDATE_FAILED', 500);
        }
        $updated = WebSpace::getByUuid((string) $space['uuid']) ?? $space;

        $daemon = WebSpaceDaemonSync::syncAfterUpdate($ctx['webNode'], $updated, $space);
        if (!$daemon['ok']) {
            return ApiResponse::error(
                'Performance settings saved on the panel but the web node could not be updated: ' . ($daemon['error'] ?? 'unknown'),
                'DAEMON_SYNC_FAILED',
                502,
            );
        }

        WebSpaceActivityLogger::log($updated, $ctx['user'], 'webspace.performance.updated', ['fields' => array_keys($patch)]);

        return ApiResponse::success(WebSpacePerformanceSettings::normalize($updated['performance_settings'] ?? null), 'OK', 200);
    }

    public function cacheStatus(Request $request, string $uuidShort): Response
    {
        $ctx = $this->resolve($request, $uuidShort, WebSpaceSubuserPermissions::SETTINGS_READ);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        $daemon = FeatherQuilldClient::getWebSpaceImageCache($ctx['webNode'], (string) $ctx['space']['uuid']);
        if (!$daemon['ok'] || !is_array($daemon['body'])) {
            return ApiResponse::success(['daemon_unreachable' => true], 'OK', 200);
        }

        return ApiResponse::success(self::unwrap($daemon['body']), 'OK', 200);
    }

    public function purge(Request $request, string $uuidShort): Response
    {
        $ctx = $this->resolve($request, $uuidShort, WebSpaceSubuserPermissions::SETTINGS_UPDATE);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        $raw = trim($request->getContent());
        $body = $raw === '' ? [] : json_decode($raw, true);
        if (!is_array($body)) {
            return ApiResponse::error('Invalid JSON payload', 'INVALID_JSON', 400);
        }
        $paths = [];
        if (array_key_exists('paths', $body)) {
            if (!is_array($body['paths']) || !array_is_list($body['paths'])) {
                return ApiResponse::error('paths must be a list', 'INVALID_PATHS', 422);
            }
            foreach ($body['paths'] as $p) {
                if (!is_string($p) || strlen($p) > 1024 || str_contains($p, "\0")) {
                    return ApiResponse::error('Invalid path', 'INVALID_PATHS', 422);
                }
                // Validate the value that is forwarded; blank entries are rejected so a scoped purge can
                // never turn into a whole-site purge.
                $p = trim($p);
                if ($p === '' || preg_match('~(^|/)\.\.(/|$)~', $p) === 1) {
                    return ApiResponse::error('Invalid path', 'INVALID_PATHS', 422);
                }
                $paths[] = $p;
            }
            if (count($paths) > self::MAX_PURGE_PATHS) {
                return ApiResponse::error('At most ' . self::MAX_PURGE_PATHS . ' paths per purge', 'INVALID_PATHS', 422);
            }
        }

        $daemon = FeatherQuilldClient::purgeWebSpaceImageCache($ctx['webNode'], (string) $ctx['space']['uuid'], $paths);
        if (!$daemon['ok']) {
            $status = (int) $daemon['status'];

            return ApiResponse::error(
                'The web node could not purge the image cache' . (!empty($daemon['error']) ? ': ' . $daemon['error'] : ''),
                'DAEMON_PURGE_FAILED',
                $status === 404 ? 404 : 502,
            );
        }
        WebSpaceActivityLogger::log($ctx['space'], $ctx['user'], 'webspace.performance.cache_purged', ['paths' => count($paths)]);

        return ApiResponse::success(self::unwrap(is_array($daemon['body']) ? $daemon['body'] : []), 'OK', 200);
    }

    /**
     * @param array<mixed> $body
     *
     * @return array<mixed>
     */
    private static function unwrap(array $body): array
    {
        return isset($body['data']) && is_array($body['data']) ? $body['data'] : $body;
    }

    /**
     * @return array{space: array<string, mixed>, webNode: array<string, mixed>, user: array<string, mixed>}|Response
     */
    private function resolve(Request $request, string $uuidShort, string $permission): array | Response
    {
        $space = WebSpaceGateway::resolveWebSpace($uuidShort);
        if (!$space) {
            return ApiResponse::error('WebSpace not found', 'WEBSPACE_NOT_FOUND', 404);
        }
        $denied = CheckWebSpacePermission::require($request, $space, $permission);
        if ($denied instanceof Response) {
            return $denied;
        }
        $webNode = WebNode::getWebNodeById((int) ($space['web_node_id'] ?? 0));
        if (!$webNode) {
            return ApiResponse::error('Web node not found', 'WEB_NODE_NOT_FOUND', 404);
        }

        return ['space' => $space, 'webNode' => $webNode, 'user' => (array) $request->attributes->get('user')];
    }
}
