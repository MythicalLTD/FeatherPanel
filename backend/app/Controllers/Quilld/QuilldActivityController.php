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

namespace App\Controllers\Quilld;

use App\App;
use App\Chat\User;
use App\Chat\WebSpace;
use App\Helpers\ApiResponse;
use App\Chat\WebSpaceActivity;
use App\Plugins\Events\Events\QuilldEvent;
use App\Services\Notifications\InboxNotifier;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ingest activity batches from FeatherQuilld daemons.
 */
class QuilldActivityController
{
    public function logActivity(Request $request): Response
    {
        $webNode = $request->attributes->get('quilld_node');
        if (!is_array($webNode)) {
            return ApiResponse::error('Invalid FeatherQuilld authentication', 'INVALID_QUILLD_AUTH', 403);
        }

        $data = json_decode($request->getContent(), true);
        if (!is_array($data) || !isset($data['data']) || !is_array($data['data'])) {
            return ApiResponse::error('Missing or invalid activity data', 'INVALID_ACTIVITY_DATA', 400);
        }

        $processedCount = 0;
        $errors = [];

        foreach ($data['data'] as $index => $activity) {
            try {
                if (!isset($activity['webspace'], $activity['event'])) {
                    $errors[] = "Activity at index {$index}: Missing webspace or event";
                    continue;
                }

                $uuid = (string) $activity['webspace'];
                if (!self::isValidActivityUuid($uuid)) {
                    $errors[] = "Activity at index {$index}: Invalid webspace UUID";
                    continue;
                }

                $space = WebSpace::getByUuidAndNodeId($uuid, (int) $webNode['id']);
                if (!$space) {
                    $errors[] = "Activity at index {$index}: WebSpace not found on this node";
                    continue;
                }

                $userId = null;
                $userUuid = $activity['user'] ?? null;
                if (is_string($userUuid) && $userUuid !== '' && self::isValidActivityUuid($userUuid)) {
                    $user = User::getUserByUuid($userUuid);
                    if ($user) {
                        $userId = (int) $user['id'];
                    }
                }

                $timestampObj = self::parseActivityTimestamp($activity['timestamp'] ?? date('Y-m-d H:i:s'));

                $metadata = $activity['metadata'] ?? [];
                $activityId = WebSpaceActivity::createActivity([
                    'webspace_id' => (int) $space['id'],
                    'web_node_id' => (int) $webNode['id'],
                    'user_id' => $userId,
                    'ip' => $activity['ip'] ?? null,
                    'event' => (string) $activity['event'],
                    'metadata' => is_array($metadata) ? $metadata : null,
                    'timestamp' => $timestampObj->format('Y-m-d H:i:s'),
                ]);

                if ($activityId) {
                    ++$processedCount;
                    InboxNotifier::webspaceEvent($space, (string) $activity['event'], is_array($metadata) ? $metadata : []);
                } else {
                    $errors[] = "Activity at index {$index}: Failed to store";
                }
            } catch (\Throwable $e) {
                $errors[] = "Activity at index {$index}: " . $e->getMessage();
                App::getInstance(true)->getLogger()->error('Quilld activity ingest: ' . $e->getMessage());
            }
        }

        if ($errors === []) {
            self::emitPluginEvent(QuilldEvent::onQuilldActivityLogged(), [
                'processed_count' => $processedCount,
            ]);

            return ApiResponse::success([
                'message' => "Successfully processed {$processedCount} activity logs",
                'processed_count' => $processedCount,
            ]);
        }

        return ApiResponse::error(
            "Processed {$processedCount} activities with " . count($errors) . ' errors',
            'ACTIVITY_PROCESSING_ERRORS',
            207,
            [
                'processed_count' => $processedCount,
                'error_count' => count($errors),
                'errors' => $errors,
            ],
        );
    }

    public static function isValidActivityUuid(string $uuid): bool
    {
        return WebSpace::isValidUuid($uuid);
    }

    public static function parseActivityTimestamp(mixed $timestamp): \DateTime
    {
        $raw = (string) $timestamp;
        $parsed = \DateTime::createFromFormat('Y-m-d\TH:i:s.v\Z', $raw)
            ?: \DateTime::createFromFormat('Y-m-d\TH:i:s\Z', $raw)
            ?: \DateTime::createFromFormat('Y-m-d H:i:s', $raw);

        return $parsed instanceof \DateTime ? $parsed : new \DateTime();
    }

    private static function emitPluginEvent(string $event, array $payload): void
    {
        global $eventManager;
        if (isset($eventManager) && $eventManager !== null) {
            $eventManager->emit($event, $payload);
        }
    }
}
