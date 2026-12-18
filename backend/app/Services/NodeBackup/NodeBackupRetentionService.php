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

namespace App\Services\NodeBackup;

use App\App;
use App\Chat\NodeBackupPolicy;
use App\Chat\NodeBackupDestination;

/**
 * Deletes remote node backup objects older than the policy retention window.
 */
class NodeBackupRetentionService
{
    /**
     * Unix cutoff for objects older than $days. Null when retention is disabled.
     */
    public static function retentionCutoffUnix(int $days, ?int $now = null): ?int
    {
        if ($days <= 0) {
            return null;
        }

        return ($now ?? time()) - ($days * 86400);
    }

    /**
     * Resolve mtime for a listed object: use stored mtime, else YYYYMMDD_HHMMSS in the path.
     *
     * @param array{path?: string, mtime?: int|string}|array<string, mixed> $obj
     */
    public static function resolveObjectMtime(array $obj): int
    {
        $mtime = (int) ($obj['mtime'] ?? 0);
        if ($mtime > 0) {
            return $mtime;
        }
        $path = (string) ($obj['path'] ?? '');
        if ($path !== '' && preg_match('/(\d{8}_\d{6})/', $path, $m)) {
            $parsed = \DateTimeImmutable::createFromFormat('Ymd_His', $m[1], new \DateTimeZone('UTC'));
            if ($parsed) {
                return $parsed->getTimestamp();
            }
        }

        return 0;
    }

    /**
     * Whether a remote object path is under wings/ and allowed by the optional node UUID filter.
     *
     * @param list<string>|null $allowedNodeUuids
     */
    public static function pathEligibleForPurge(string $path, ?array $allowedNodeUuids = null): bool
    {
        if ($path === '' || !str_contains($path, 'wings/')) {
            return false;
        }
        if ($allowedNodeUuids === null) {
            return true;
        }
        foreach ($allowedNodeUuids as $nodeUuid) {
            if (str_starts_with($path, 'wings/' . $nodeUuid . '/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Pure retention decision for one listed object.
     *
     * @param array{path?: string, mtime?: int|string}|array<string, mixed> $obj
     * @param list<string>|null $allowedNodeUuids
     */
    public static function shouldPurgeObject(array $obj, int $cutoffUnix, ?array $allowedNodeUuids = null): bool
    {
        $path = (string) ($obj['path'] ?? '');
        if (!self::pathEligibleForPurge($path, $allowedNodeUuids)) {
            return false;
        }
        $mtime = self::resolveObjectMtime($obj);

        return $mtime > 0 && $mtime < $cutoffUnix;
    }

    /**
     * @param array<string, mixed> $policy
     * @param list<string>|null $allowedNodeUuids
     *
     * @return array{deleted: int, errors: list<string>}
     */
    public function purgePolicyDestinations(array $policy, ?array $allowedNodeUuids = null): array
    {
        $days = (int) ($policy['retention_days'] ?? 90);
        $cutoff = self::retentionCutoffUnix($days);
        if ($cutoff === null) {
            return ['deleted' => 0, 'errors' => []];
        }
        $deleted = 0;
        $errors = [];

        $destIds = [(int) ($policy['primary_destination_id'] ?? 0)];
        foreach (NodeBackupPolicy::getMirrorDestinationIds((int) $policy['id']) as $id) {
            $destIds[] = $id;
        }
        $destIds = array_values(array_unique(array_filter($destIds)));

        foreach ($destIds as $destId) {
            $row = NodeBackupDestination::getById($destId);
            if (!$row) {
                continue;
            }
            try {
                $client = DestinationFactory::fromRow($row);
                foreach ($client->listObjects('wings/') as $obj) {
                    if (!self::shouldPurgeObject($obj, $cutoff, $allowedNodeUuids)) {
                        continue;
                    }
                    $client->delete((string) ($obj['path'] ?? ''));
                    ++$deleted;
                }
            } catch (\Throwable $e) {
                $errors[] = 'destination ' . $destId . ': ' . $e->getMessage();
                App::getInstance(true)->getLogger()->error('Node backup retention: ' . $e->getMessage());
            }
        }

        return ['deleted' => $deleted, 'errors' => $errors];
    }

    /**
     * @return array{deleted: int, errors: list<string>}
     */
    public function purgeDestination(int $destinationId, int $retentionDays = 90): array
    {
        $row = NodeBackupDestination::getById($destinationId);
        if (!$row) {
            return ['deleted' => 0, 'errors' => ['destination not found']];
        }

        return $this->purgePolicyDestinations([
            'id' => 0,
            'primary_destination_id' => $destinationId,
            'retention_days' => $retentionDays,
        ]);
    }
}
