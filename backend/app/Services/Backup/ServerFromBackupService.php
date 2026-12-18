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

namespace App\Services\Backup;

use App\App;
use App\Chat\Node;
use App\Chat\Backup;
use App\Chat\Server;
use App\Chat\ServerActivity;
use App\Services\Wings\Wings;
use App\Helpers\WingsUrlHelper;
use App\Chat\ServerBackupRestore;
use App\Services\Storage\StorageException;
use App\Services\Storage\BackupStorageService;

/**
 * Create servers from backups and keep backups when their server is deleted.
 *
 * Flow for a new server: the admin create endpoint validates the backup for the chosen node,
 * creates the server with the install script skipped and queues a restore. When Wings reports
 * the (skipped) install as finished, the restore is sent with source_server set to the server
 * the backup was made of. Wings reports the restore result with the uuid of the new server,
 * which completes the queued restore.
 */
class ServerFromBackupService
{
    /** Adapters a new server can be restored from. */
    public const RESTORABLE_ADAPTERS = [
        BackupAdapterResolver::ADAPTER_WINGS,
        BackupAdapterResolver::ADAPTER_PBS,
        BackupAdapterResolver::ADAPTER_S3,
        BackupAdapterResolver::ADAPTER_RESUMABLE,
    ];

    public const FEATURE_RESTORE_FROM_SOURCE = 'backup_restore_from_source';
    public const FEATURE_KEEP_ON_DELETE = 'keep_backups_on_delete';

    /** Seconds a node's feature map is reused. Workers keep this cache across requests. */
    public const FEATURE_CACHE_TTL = 60;

    /** @var array<int, array{at: int, features: array<string, bool>}> */
    private static array $featureCache = [];

    public static function isKept(array $backup): bool
    {
        return empty($backup['server_id']) && !empty($backup['kept_at']);
    }

    /**
     * The server a backup was made of: the live server row, or for kept backups the
     * remembered uuid / node / owner. Storage providers only need uuid (and id where present).
     *
     * @return array<string, mixed>|null
     */
    public static function sourceServerFor(array $backup): ?array
    {
        if (!empty($backup['server_id'])) {
            $server = Server::getServerById((int) $backup['server_id']);
            if ($server) {
                return $server;
            }
        }
        $uuid = (string) ($backup['source_server_uuid'] ?? '');
        if ($uuid === '') {
            return null;
        }

        return [
            'id' => null,
            'uuid' => $uuid,
            'name' => $backup['source_server_name'] ?? null,
            'node_id' => isset($backup['node_id']) ? (int) $backup['node_id'] : null,
            'owner_id' => isset($backup['owner_id']) ? (int) $backup['owner_id'] : null,
        ];
    }

    public static function adapterOf(array $backup): string
    {
        return BackupAdapterResolver::normalizeStored($backup['disk'] ?? null);
    }

    /**
     * Nodes a backup can be restored onto: null means any node (the archive lives in S3 or a
     * cloud destination), otherwise only the node that holds the archive.
     *
     * @return list<int>|null
     */
    public static function allowedNodeIds(array $backup): ?array
    {
        $adapter = self::adapterOf($backup);
        if (in_array($adapter, [BackupAdapterResolver::ADAPTER_S3, BackupAdapterResolver::ADAPTER_RESUMABLE], true)) {
            return null;
        }
        if (!in_array($adapter, self::RESTORABLE_ADAPTERS, true)) {
            return [];
        }
        $source = self::sourceServerFor($backup);
        $nodeId = (int) ($source['node_id'] ?? 0);

        return $nodeId > 0 ? [$nodeId] : [];
    }

    public static function wingsFor(array $node, int $timeout = 30): Wings
    {
        return new Wings(
            (string) $node['fqdn'],
            (int) $node['daemonListen'],
            (string) $node['scheme'],
            (string) $node['daemon_token'],
            $timeout,
            WingsUrlHelper::isBehindProxy($node),
            (string) ($node['daemon_type'] ?? 'featherwings')
        );
    }

    /**
     * Optional daemon capabilities from GET /api/system (features map). Missing means unsupported.
     * Null when the node could not be asked; that answer is not cached.
     *
     * @return array<string, bool>|null
     */
    public static function nodeFeatures(array $node): ?array
    {
        $id = (int) ($node['id'] ?? 0);
        $cached = self::$featureCache[$id] ?? null;
        if ($cached !== null && time() - $cached['at'] < self::FEATURE_CACHE_TTL) {
            return $cached['features'];
        }
        try {
            $info = self::wingsFor($node, 10)->getSystem()->getSystemInfo();
        } catch (\Throwable) {
            unset(self::$featureCache[$id]);

            return null;
        }
        $features = [];
        $raw = $info['features'] ?? ($info['data']['features'] ?? []);
        if (is_array($raw)) {
            foreach ($raw as $k => $v) {
                $features[(string) $k] = (bool) $v;
            }
        }
        self::$featureCache[$id] = ['at' => time(), 'features' => $features];

        return $features;
    }

    public static function nodeSupports(array $node, string $feature): bool
    {
        return !empty(self::nodeFeatures($node)[$feature]);
    }

    public static function clearFeatureCache(): void
    {
        self::$featureCache = [];
    }

    /**
     * Check that a server can be created on $nodeId from the backup and return it.
     *
     * @throws ServerFromBackupException
     *
     * @return array<string, mixed> the backup row
     */
    public static function validateForNode(string $backupUuid, int $nodeId): array
    {
        $backupUuid = strtolower(trim($backupUuid));
        if (!preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/', $backupUuid)) {
            throw new ServerFromBackupException('Invalid backup identifier', 'INVALID_BACKUP_UUID', 400);
        }
        $backup = Backup::getBackupByUuid($backupUuid);
        if (!$backup) {
            throw new ServerFromBackupException('Backup not found', 'BACKUP_NOT_FOUND', 404);
        }
        if ((int) ($backup['is_successful'] ?? 0) !== 1) {
            throw new ServerFromBackupException('Only finished backups can be used to create a server', 'BACKUP_NOT_SUCCESSFUL', 422);
        }
        $adapter = self::adapterOf($backup);
        if (!in_array($adapter, self::RESTORABLE_ADAPTERS, true)) {
            throw new ServerFromBackupException('Backups stored with the ' . $adapter . ' adapter cannot be used to create a server', 'BACKUP_ADAPTER_UNSUPPORTED', 422);
        }
        $source = self::sourceServerFor($backup);
        if ($source === null || empty($source['uuid'])) {
            throw new ServerFromBackupException('The server this backup was made of is unknown, so its archive cannot be located', 'BACKUP_SOURCE_UNKNOWN', 422);
        }
        if (BackupStorageService::isRemote($backup)) {
            $state = BackupStorageService::destinationState($backup);
            if (in_array($state, ['orphaned', 'revoked'], true)) {
                throw new ServerFromBackupException('The storage destination of this backup is no longer connected', 'BACKUP_DESTINATION_UNAVAILABLE', 422);
            }
        }
        $allowed = self::allowedNodeIds($backup);
        if ($allowed !== null && !in_array($nodeId, $allowed, true)) {
            throw new ServerFromBackupException('This backup is stored on its node, so the new server has to be created on the same node', 'BACKUP_NODE_MISMATCH', 422);
        }
        $node = Node::getNodeById($nodeId);
        if (!$node) {
            throw new ServerFromBackupException('Node not found', 'NODE_NOT_FOUND', 404);
        }
        // Local and PBS archives are looked up under the server they were made of, which Wings
        // only does when it knows source_server.
        if ($allowed !== null && !self::nodeSupports($node, self::FEATURE_RESTORE_FROM_SOURCE)) {
            throw new ServerFromBackupException('This node runs a Wings version that cannot restore another server\'s backup. Update FeatherWings on the node first.', 'NODE_RESTORE_FROM_SOURCE_UNSUPPORTED', 422);
        }

        return $backup;
    }

    public static function queueRestore(int $serverId, array $backup, bool $startOnCompletion, ?int $createdBy): bool
    {
        try {
            return ServerBackupRestore::create($serverId, $backup, $startOnCompletion, $createdBy) !== false;
        } catch (\Throwable $e) {
            App::getInstance(true)->getLogger()->error('Failed to queue the backup restore for server ' . $serverId . ': ' . $e->getMessage());

            return false;
        }
    }

    /**
     * Remember a restore of a kept backup onto an existing server, so the Wings report for it
     * can be matched to that server.
     */
    public static function recordRunningRestore(int $serverId, array $backup, ?int $createdBy): void
    {
        try {
            ServerBackupRestore::create($serverId, $backup, false, $createdBy, ServerBackupRestore::STATUS_RUNNING);
        } catch (\Throwable $e) {
            App::getInstance(true)->getLogger()->error('Failed to record the restore of backup ' . ($backup['uuid'] ?? '?') . ' onto server ' . $serverId . ': ' . $e->getMessage());
        }
    }

    /**
     * Mark a recorded restore failed when Wings did not accept it.
     */
    public static function dropRunningRestore(int $serverId, string $backupUuid, string $reason): void
    {
        try {
            $restore = ServerBackupRestore::runningFor($serverId, $backupUuid);
            if ($restore !== null) {
                ServerBackupRestore::transition((int) $restore['id'], ServerBackupRestore::STATUS_RUNNING, ServerBackupRestore::STATUS_FAILED, $reason);
            }
        } catch (\Throwable) {
            // The record only helps match the Wings report.
        }
    }

    /**
     * Set a server's status only while it still has the expected one, so a suspension or another
     * change made in the meantime is not overwritten.
     */
    public static function moveServerStatus(int $serverId, string $from, string $to, ?\PDO $pdo = null): bool
    {
        $pdo ??= \App\Chat\Database::getPdoConnection();
        $stmt = $pdo->prepare('UPDATE featherpanel_servers SET `status` = :to WHERE id = :id AND `status` = :from');
        $stmt->execute(['to' => $to, 'from' => $from, 'id' => $serverId]);

        return $stmt->rowCount() > 0;
    }

    /**
     * Called from the Wings install callback. Starts the queued restore of a server created
     * from a backup, if there is one.
     */
    public static function onInstallCompleted(array $server, array $node, bool $successful): void
    {
        $restore = ServerBackupRestore::latestForServer((int) $server['id'], [ServerBackupRestore::STATUS_PENDING]);
        if ($restore === null) {
            return;
        }
        if (!$successful) {
            ServerBackupRestore::transition((int) $restore['id'], ServerBackupRestore::STATUS_PENDING, ServerBackupRestore::STATUS_FAILED, 'The server could not be set up on the node, so the backup was not restored');

            return;
        }
        self::startRestore($server, $node, $restore);
    }

    /**
     * Send the queued restore to Wings.
     */
    public static function startRestore(array $server, array $node, array $restore): bool
    {
        $restoreId = (int) $restore['id'];
        // Claim the restore first: a second install callback for the same server stops here and
        // cannot touch the state of the attempt that won.
        if (!ServerBackupRestore::transition($restoreId, ServerBackupRestore::STATUS_PENDING, ServerBackupRestore::STATUS_RUNNING)) {
            return false;
        }
        $serverId = (int) $server['id'];
        if (($server['status'] ?? null) !== 'suspended') {
            self::moveServerStatus($serverId, (string) ($server['status'] ?? 'installed'), 'restoring_backup');
        }
        $fail = static function (string $message) use ($restoreId, $serverId, $server): bool {
            if (ServerBackupRestore::transition($restoreId, ServerBackupRestore::STATUS_RUNNING, ServerBackupRestore::STATUS_FAILED, $message)) {
                self::moveServerStatus($serverId, 'restoring_backup', 'installed');
            }
            App::getInstance(true)->getLogger()->error('Restoring backup onto new server ' . ($server['uuid'] ?? '?') . ' failed: ' . $message);

            return false;
        };

        $backup = Backup::getBackupById((int) $restore['backup_id']);
        if (!$backup) {
            return $fail('The backup was deleted before it could be restored');
        }
        $source = self::sourceServerFor($backup);
        if ($source === null || empty($source['uuid'])) {
            return $fail('The server this backup was made of is unknown');
        }

        $downloadUrl = null;
        $headers = [];
        if (BackupStorageService::isRemote($backup)) {
            try {
                $src = BackupStorageService::restoreSource($backup, $source);
                $downloadUrl = $src['download_url'];
                $headers = $src['headers'];
            } catch (StorageException $e) {
                return $fail($e->getMessage());
            } catch (\Throwable $e) {
                return $fail('Failed to prepare the backup download: ' . $e->getMessage());
            }
        }

        try {
            $wings = self::wingsFor($node);
            $daemonAdapter = BackupAdapterResolver::toDaemonAdapter(self::adapterOf($backup), $wings);
            $response = $wings->getServer()->restoreBackup(
                (string) $server['uuid'],
                (string) $backup['uuid'],
                $daemonAdapter,
                true,
                $downloadUrl,
                $headers,
                (string) $source['uuid']
            );
            if (!$response->isSuccessful()) {
                return $fail('Wings refused the restore: ' . $response->getError());
            }
        } catch (\Throwable $e) {
            return $fail('Could not reach Wings to restore the backup: ' . $e->getMessage());
        }

        try {
            ServerActivity::createActivity([
                'server_id' => (int) $server['id'],
                'node_id' => (int) $server['node_id'],
                'user_id' => !empty($restore['created_by']) ? (int) $restore['created_by'] : null,
                'event' => 'backup_restore_as_new_started',
                'metadata' => json_encode([
                    'backup_uuid' => $backup['uuid'],
                    'source_server_uuid' => $source['uuid'],
                    'adapter' => self::adapterOf($backup),
                ]),
            ]);
        } catch (\Throwable) {
            // Activity is best effort.
        }

        return true;
    }

    /**
     * Called from the Wings restore status callback. Finds the restore the panel recorded for
     * this report (a server created from a backup, or a kept backup restored onto a server) and
     * finishes it. Returns the server the restore ran on, or null when the panel did not record
     * a restore for it (an ordinary restore of a server's own backup).
     *
     * @param array<string, mixed> $body
     *
     * @throws ServerFromBackupException when the result could not be saved; Wings retries
     *
     * @return array<string, mixed>|null
     */
    public static function onRestoreReported(array $node, string $backupUuid, array $body): ?array
    {
        $backupUuid = strtolower(trim($backupUuid));
        $serverUuid = isset($body['server_uuid']) && is_string($body['server_uuid']) ? strtolower(trim($body['server_uuid'])) : '';
        if ($serverUuid !== '') {
            $server = Server::getServerByUuidAndNodeId($serverUuid, (int) $node['id']);
            $restore = $server ? ServerBackupRestore::runningFor((int) $server['id'], $backupUuid) : null;
        } else {
            // Older Wings do not name the server; use the restore the panel started on this node.
            $restore = ServerBackupRestore::runningForBackupOnNode($backupUuid, (int) $node['id']);
            $server = $restore ? Server::getServerById((int) $restore['server_id']) : null;
        }
        if ($restore === null || !$server) {
            return null;
        }
        $successful = (bool) ($body['successful'] ?? false);
        $finished = self::finishRestore($restore, $server, $successful);
        if ($finished['start']) {
            try {
                self::wingsFor($node)->getServer()->startServer((string) $server['uuid']);
            } catch (\Throwable $e) {
                App::getInstance(true)->getLogger()->warning('Server ' . $server['uuid'] . ' was restored from a backup but could not be started: ' . $e->getMessage());
            }
        }

        return $server;
    }

    /**
     * Which of a server's finished backups can be kept when it is deleted. Backups in S3 or a
     * cloud destination always can; local and PBS backups only when the node can keep them.
     *
     * @throws ServerFromBackupException when the node could not be asked and the server has
     *                                   backups on it, so they are not removed by mistake
     *
     * @return array{disks: list<string>, node_keeps: bool, node_backups: int}
     */
    public static function planKeepOnDelete(array $server, ?array $node): array
    {
        $disks = [BackupAdapterResolver::ADAPTER_S3, BackupAdapterResolver::ADAPTER_RESUMABLE];
        // 'proxmox-backup-server': rows written before the adapter was normalized.
        $nodeDisks = [BackupAdapterResolver::ADAPTER_WINGS, BackupAdapterResolver::ADAPTER_PBS, 'proxmox-backup-server'];
        $nodeBackups = Backup::countFinishedByDisks((int) ($server['id'] ?? 0), $nodeDisks);
        $features = $node !== null ? self::nodeFeatures($node) : [];
        if ($features === null) {
            if ($nodeBackups > 0) {
                throw new ServerFromBackupException('Could not ask the node whether it can keep this server\'s backups. Try again, or delete the server without keeping its backups.', 'NODE_FEATURES_UNAVAILABLE', 503);
            }
            $features = [];
        }
        $nodeKeeps = !empty($features[self::FEATURE_KEEP_ON_DELETE]);
        if ($nodeKeeps) {
            $disks = array_merge($disks, $nodeDisks);
        }

        return ['disks' => $disks, 'node_keeps' => $nodeKeeps, 'node_backups' => $nodeBackups];
    }

    /**
     * What keeping backups would do for a server, for the delete dialogs. node_keeps is null when
     * the node could not be asked.
     *
     * @return array{node_keeps: bool|null, node_backups: int, remote_backups: int}
     */
    public static function keepInfo(array $server): array
    {
        $serverId = (int) ($server['id'] ?? 0);
        $node = Node::getNodeById((int) ($server['node_id'] ?? 0));
        $features = $node ? self::nodeFeatures($node) : [];

        return [
            'node_keeps' => $features === null ? null : !empty($features[self::FEATURE_KEEP_ON_DELETE]),
            'node_backups' => Backup::countFinishedByDisks($serverId, [BackupAdapterResolver::ADAPTER_WINGS, BackupAdapterResolver::ADAPTER_PBS, 'proxmox-backup-server']),
            'remote_backups' => Backup::countFinishedByDisks($serverId, [BackupAdapterResolver::ADAPTER_S3, BackupAdapterResolver::ADAPTER_RESUMABLE]),
        ];
    }

    /**
     * Keep the planned backups. Runs inside the server delete transaction.
     *
     * @param array{disks: list<string>, node_keeps: bool, node_backups: int} $plan
     */
    public static function applyKeepOnDelete(array $server, array $plan, ?\PDO $pdo = null): int
    {
        return Backup::keepForDeletedServer($server, $plan['disks'], $pdo);
    }

    /**
     * Delete a kept backup: the archive on the node or in remote storage, then the record.
     *
     * @throws ServerFromBackupException
     */
    public static function deleteKept(array $backup): void
    {
        if (!self::isKept($backup)) {
            throw new ServerFromBackupException('Only backups of deleted servers can be deleted here', 'BACKUP_NOT_KEPT', 422);
        }
        if ((int) ($backup['is_locked'] ?? 0) === 1) {
            throw new ServerFromBackupException('Backup is locked', 'BACKUP_LOCKED', 423);
        }
        if (ServerBackupRestore::hasActiveForBackup((int) $backup['id'])) {
            throw new ServerFromBackupException('This backup is being restored right now. Delete it once the restore has finished.', 'BACKUP_RESTORE_IN_PROGRESS', 409);
        }
        try {
            self::deleteKeptFromStorage($backup);
        } catch (ServerFromBackupException $e) {
            BackupDeletionFailures::record((int) $backup['id'], $e->getMessage());

            throw $e;
        }
        if (!Backup::deleteBackup((int) $backup['id'])) {
            throw new ServerFromBackupException('Failed to delete backup record', 'DELETION_FAILED', 500);
        }
    }

    /**
     * Remove a kept backup from the node or remote storage without touching its row.
     *
     * @throws ServerFromBackupException
     */
    public static function deleteKeptFromStorage(array $backup): void
    {
        $source = self::sourceServerFor($backup);
        if (BackupStorageService::isRemote($backup)) {
            if ($source !== null) {
                try {
                    BackupStorageService::deleteObject($backup, $source);
                } catch (\Throwable $e) {
                    throw new ServerFromBackupException('Failed to delete backup from remote storage: ' . $e->getMessage(), 'REMOTE_DELETE_FAILED', 502);
                }
            }
        } elseif ($source !== null && !empty($source['node_id'])) {
            $node = Node::getNodeById((int) $source['node_id']);
            if ($node) {
                $snapshot = self::adapterOf($backup) === BackupAdapterResolver::ADAPTER_PBS ? trim((string) ($backup['checksum'] ?? '')) : '';
                try {
                    $response = self::wingsFor($node)->getServer()->deleteKeptBackup((string) $source['uuid'], (string) $backup['uuid'], $snapshot !== '' ? $snapshot : null);
                } catch (\Throwable $e) {
                    throw new ServerFromBackupException('Could not reach Wings to delete the backup: ' . $e->getMessage(), 'WINGS_ERROR', 502);
                }
                if (!$response->isSuccessful() && $response->getStatusCode() !== 404) {
                    throw new ServerFromBackupException('Failed to delete the backup on Wings: ' . $response->getError(), 'WINGS_ERROR', 502);
                }
            }
        }
    }

    /**
     * Download link for a backup that may no longer have a server.
     *
     * @throws ServerFromBackupException
     */
    public static function downloadUrl(array $backup, array $user): string
    {
        if ((int) ($backup['is_successful'] ?? 0) !== 1) {
            throw new ServerFromBackupException('Backup is not available for download', 'BACKUP_NOT_SUCCESSFUL', 400);
        }
        if (self::adapterOf($backup) === BackupAdapterResolver::ADAPTER_PBS) {
            throw new ServerFromBackupException('Proxmox Backup Server backups cannot be downloaded as a file', 'PBS_DOWNLOAD_UNSUPPORTED', 400);
        }
        $source = self::sourceServerFor($backup);
        if ($source === null) {
            throw new ServerFromBackupException('The server this backup was made of is unknown', 'BACKUP_SOURCE_UNKNOWN', 422);
        }
        if (BackupStorageService::isRemote($backup)) {
            try {
                return BackupStorageService::downloadUrl($backup, $source);
            } catch (StorageException $e) {
                throw new ServerFromBackupException($e->getMessage(), $e->errorCode(), $e->status());
            }
        }
        $node = !empty($source['node_id']) ? Node::getNodeById((int) $source['node_id']) : null;
        if (!$node) {
            throw new ServerFromBackupException('Node not found', 'NODE_NOT_FOUND', 404);
        }
        $kept = empty($source['id']);
        if ($kept && !self::nodeSupports($node, self::FEATURE_KEEP_ON_DELETE)) {
            throw new ServerFromBackupException('This node runs a Wings version that cannot serve backups of deleted servers. Update FeatherWings on the node first.', 'NODE_KEEP_UNSUPPORTED', 422);
        }
        $wingsBaseUrl = WingsUrlHelper::buildFromNode($node);
        $jwt = new \App\Services\Wings\Services\JwtService((string) $node['daemon_token'], \App\Helpers\AppUrlHelper::wingsRemoteUrl(), $wingsBaseUrl);
        $claims = [
            'type' => 'backup',
            'backup_uuid' => (string) $backup['uuid'],
            'operation' => 'download',
            'scope' => \App\Enums\NodeJwtScope::BackupDownload->value,
        ];
        if ($kept) {
            $claims['kept'] = true;
        }
        $token = $jwt->getTokenGenerator()->generateWingsApiToken(
            (string) $source['uuid'],
            (string) ($user['uuid'] ?? ''),
            ['backup.download'],
            \App\Helpers\AppUrlHelper::wingsRemoteUrl(),
            $wingsBaseUrl,
            $claims
        );

        return rtrim($wingsBaseUrl, '/') . '/download/backup?token=' . rawurlencode($token);
    }

    /**
     * Values for the create-server wizard. Uses the settings stored with the backup, or the
     * current settings of its server when the backup predates them. Without either, the
     * wizard is filled in by hand.
     *
     * @return array<string, mixed>
     */
    public static function prefill(array $backup): array
    {
        $snapshot = BackupServerSnapshot::decode($backup['server_snapshot'] ?? null);
        $source = 'backup';
        if ($snapshot === null && !empty($backup['server_id'])) {
            $server = Server::getServerById((int) $backup['server_id']);
            if ($server) {
                $snapshot = BackupServerSnapshot::build($server);
                $source = 'server';
            }
        }
        $result = ['source' => 'none', 'prefill' => null, 'warnings' => []];
        if ($snapshot !== null) {
            $converted = BackupServerSnapshot::toPrefill($snapshot);
            $result = ['source' => $source, 'prefill' => $converted['prefill'], 'warnings' => $converted['warnings']];
        }

        return $result;
    }

    /**
     * Shape a backup row for the API.
     *
     * @return array<string, mixed>
     */
    public static function present(array $backup): array
    {
        $source = self::sourceServerFor($backup);
        $nodeId = isset($source['node_id']) ? (int) $source['node_id'] : (isset($backup['node_id']) ? (int) $backup['node_id'] : null);
        $node = $nodeId ? Node::getNodeById($nodeId) : null;

        return [
            'id' => (int) $backup['id'],
            'uuid' => (string) $backup['uuid'],
            'name' => (string) ($backup['name'] ?? ''),
            'adapter' => self::adapterOf($backup),
            'bytes' => (int) ($backup['bytes'] ?? 0),
            'is_successful' => (int) ($backup['is_successful'] ?? 0) === 1,
            'is_locked' => (int) ($backup['is_locked'] ?? 0) === 1,
            'created_at' => $backup['created_at'] ?? null,
            'completed_at' => $backup['completed_at'] ?? null,
            'kept' => self::isKept($backup),
            'kept_at' => $backup['kept_at'] ?? null,
            'server_id' => !empty($backup['server_id']) ? (int) $backup['server_id'] : null,
            'source_server' => [
                'uuid' => $source['uuid'] ?? ($backup['source_server_uuid'] ?? null),
                'uuid_short' => $source['uuidShort'] ?? null,
                'name' => $source['name'] ?? ($backup['source_server_name'] ?? null),
            ],
            'owner_id' => isset($source['owner_id']) ? (int) $source['owner_id'] : (isset($backup['owner_id']) ? (int) $backup['owner_id'] : null),
            'node' => $node ? ['id' => (int) $node['id'], 'name' => (string) ($node['name'] ?? '')] : null,
            'has_snapshot' => BackupServerSnapshot::decode($backup['server_snapshot'] ?? null) !== null,
            'allowed_node_ids' => self::allowedNodeIds($backup),
            'restorable' => in_array(self::adapterOf($backup), self::RESTORABLE_ADAPTERS, true) && (int) ($backup['is_successful'] ?? 0) === 1,
        ];
    }

    /**
     * Mark the restore finished and give the server back its normal status in one transaction.
     *
     * @throws ServerFromBackupException
     *
     * @return array{moved: bool, start: bool}
     */
    private static function finishRestore(array $restore, array $server, bool $successful): array
    {
        $pdo = \App\Chat\Database::getPdoConnection();
        $serverId = (int) $server['id'];
        try {
            $pdo->beginTransaction();
            $lock = $pdo->prepare('SELECT `status`, `suspended` FROM featherpanel_servers WHERE id = :id FOR UPDATE');
            $lock->execute(['id' => $serverId]);
            $current = $lock->fetch(\PDO::FETCH_ASSOC) ?: [];
            $move = $pdo->prepare('UPDATE featherpanel_server_backup_restores SET status = :to, error = :error WHERE id = :id AND status = :from');
            $move->execute([
                'to' => $successful ? ServerBackupRestore::STATUS_COMPLETED : ServerBackupRestore::STATUS_FAILED,
                'error' => $successful ? null : 'Wings reported that the backup could not be restored',
                'id' => (int) $restore['id'],
                'from' => ServerBackupRestore::STATUS_RUNNING,
            ]);
            if ($move->rowCount() === 0) {
                // Another report already finished it.
                $pdo->commit();

                return ['moved' => false, 'start' => false];
            }
            self::moveServerStatus($serverId, 'restoring_backup', 'installed', $pdo);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            App::getInstance(true)->getLogger()->error('Failed to save the restore result for server ' . ($server['uuid'] ?? '?') . ': ' . $e->getMessage());

            throw new ServerFromBackupException('Failed to save the restore result', 'RESTORE_FINISH_FAILED', 500);
        }
        $suspended = ($current['status'] ?? null) === 'suspended' || !empty($current['suspended']);

        return ['moved' => true, 'start' => $successful && !empty($restore['start_on_completion']) && !$suspended];
    }
}
