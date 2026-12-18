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

namespace App\Services\Spells;

use App\App;
use App\Chat\Spell;
use App\Chat\Server;
use App\Chat\Database;
use App\Chat\SpellRevision;
use App\Chat\SpellVariable;
use App\Config\ConfigInterface;
use App\Helpers\SafeUrlFetcher;
use App\Services\Placement\PlacementLock;
use App\Controllers\Admin\SpellsController;
use App\Services\FeatherCloud\MythicEggsClient;

/**
 * Version history, update checks, safe updates, pinning and rollback for spells.
 */
class SpellVersionService
{
    public const SOURCE_FEATHERCLOUD = 'feathercloud';
    public const SOURCE_URL = 'url';

    /** Columns only this service writes; the regular spell editor must not set them. */
    public const TRACKING_COLUMNS = [
        'upstream_identifier',
        'upstream_hash',
        'upstream_version',
        'upstream_latest_hash',
        'upstream_latest_version',
        'upstream_checked_at',
        'update_pinned',
        'upstream_content_match',
    ];

    public const REMOVED_KEEP = 'keep';
    public const REMOVED_DELETE = 'delete';

    /**
     * Snapshot of the spell as it is stored right now.
     */
    public static function currentSnapshot(int $spellId): ?array
    {
        $spell = Spell::getSpellById($spellId);
        if (!$spell) {
            return null;
        }

        return SpellSnapshot::fromRows($spell, SpellVariable::getVariablesBySpellId($spellId));
    }

    /**
     * Store the current state of a spell as a new revision. Nothing is stored when the
     * spell did not change since the last revision, unless $force is set.
     */
    public static function record(
        int $spellId,
        string $source,
        ?string $changelog = null,
        ?string $versionLabel = null,
        ?string $userUuid = null,
        array $metadata = [],
        bool $force = false,
        bool $required = false,
    ): ?array {
        try {
            $snapshot = self::currentSnapshot($spellId);
            if ($snapshot === null) {
                return null;
            }
            $hash = SpellSnapshot::hash($snapshot);
            $latest = SpellRevision::latest($spellId);
            if (!$force && $latest !== null && $latest['snapshot_hash'] === $hash) {
                return $latest;
            }
            if ($changelog === null && $latest !== null) {
                $changelog = ucfirst(SpellSnapshot::summarize(SpellSnapshot::diff($latest['snapshot'], $snapshot)));
            }
            $id = SpellRevision::create($spellId, $source, $snapshot, $hash, $changelog, $versionLabel, $metadata, $userUuid);
            if ($id === false) {
                if ($required) {
                    throw new SpellVersionException('Could not store the spell revision', 'SPELL_REVISION_STORE_FAILED', 500);
                }

                return null;
            }

            return SpellRevision::latest($spellId);
        } catch (\Throwable $e) {
            if ($required) {
                throw $e instanceof SpellVersionException ? $e : new SpellVersionException('Could not store the spell revision: ' . $e->getMessage(), 'SPELL_REVISION_STORE_FAILED', 500, $e);
            }
            // History must never block the change that triggered it.
            App::getInstance(true)->getLogger()->warning('Could not store spell revision for spell ' . $spellId . ': ' . $e->getMessage());

            return null;
        }
    }

    /**
     * Spells created before version history get their current state as revision 1
     * before anything changes them, so there is always something to go back to.
     */
    public static function ensureBaseline(int $spellId, ?string $userUuid = null): void
    {
        try {
            if (SpellRevision::countForSpell($spellId) === 0) {
                self::record($spellId, 'baseline', 'State before version history', null, $userUuid);
            }
        } catch (\Throwable $e) {
            App::getInstance(true)->getLogger()->warning('Could not store baseline revision for spell ' . $spellId . ': ' . $e->getMessage());
        }
    }

    /**
     * Where updates for this spell come from, or null when it has none.
     *
     * @return array{type: string, identifier: string}|null
     */
    public static function upstreamSource(array $spell): ?array
    {
        $identifier = trim((string) ($spell['upstream_identifier'] ?? ''));
        if ($identifier !== '') {
            return ['type' => self::SOURCE_FEATHERCLOUD, 'identifier' => $identifier];
        }
        $url = trim((string) ($spell['update_url'] ?? ''));
        if ($url !== '' && preg_match('#^https?://#i', $url)) {
            return ['type' => self::SOURCE_URL, 'identifier' => $url];
        }

        return null;
    }

    /**
     * Ask the source for the latest version without applying anything and remember the answer.
     *
     * @return array<string, mixed>
     */
    public static function check(array $spell): array
    {
        $spellId = (int) $spell['id'];
        $source = self::upstreamSource($spell);
        if ($source === null) {
            return self::status($spell, null);
        }

        $latestHash = null;
        $latestVersion = null;
        $upstream = null;
        if ($source['type'] === self::SOURCE_FEATHERCLOUD) {
            $meta = self::cloudEggMeta($source['identifier']);
            $latestHash = $meta['hash'];
            $latestVersion = $meta['version'];
        }

        $knownHash = $spell['upstream_hash'] ?? null;
        $updateAvailable = false;
        if ($latestHash !== null && is_string($knownHash) && $knownHash !== '') {
            $updateAvailable = !hash_equals($knownHash, $latestHash);
        } else {
            // Unknown baseline (URL sources, or spells installed before version tracking):
            // compare the content itself.
            $upstream = self::fetchUpstream($spell);
            $latestHash = $upstream['hash'];
            $latestVersion = $upstream['version'];
            if (is_string($knownHash) && $knownHash !== '') {
                $updateAvailable = !hash_equals($knownHash, $latestHash);
            } else {
                $current = self::currentSnapshot($spellId) ?? ['spell' => [], 'variables' => []];
                $target = self::targetSnapshot($current, $upstream['snapshot']);
                $updateAvailable = !SpellSnapshot::isEmptyDiff(SpellSnapshot::diff($current, $target, true));
                if (!$updateAvailable) {
                    // Same content: this is the version we run, remember it.
                    Spell::updateSpellById($spellId, [
                        'upstream_hash' => $latestHash,
                        'upstream_version' => $latestVersion,
                        'upstream_content_match' => 1,
                    ]);
                    $spell['upstream_hash'] = $latestHash;
                    $spell['upstream_version'] = $latestVersion;
                    $spell['upstream_content_match'] = 1;
                }
            }
        }

        $checkedAt = date('Y-m-d H:i:s');
        $match = $updateAvailable ? 0 : 1;
        Spell::updateSpellById($spellId, [
            'upstream_latest_hash' => $latestHash,
            'upstream_latest_version' => $latestVersion,
            'upstream_checked_at' => $checkedAt,
            'upstream_content_match' => $match,
        ]);
        $spell['upstream_latest_hash'] = $latestHash;
        $spell['upstream_latest_version'] = $latestVersion;
        $spell['upstream_checked_at'] = $checkedAt;
        $spell['upstream_content_match'] = $match;

        return self::status($spell, $updateAvailable);
    }

    /**
     * Version state as the admin UI shows it.
     *
     * @return array<string, mixed>
     */
    public static function status(array $spell, ?bool $updateAvailable = null): array
    {
        $source = self::upstreamSource($spell);
        if ($updateAvailable === null && $source !== null) {
            $known = (string) ($spell['upstream_hash'] ?? '');
            $latest = (string) ($spell['upstream_latest_hash'] ?? '');
            $updateAvailable = $latest !== '' && $known !== '' && !hash_equals($known, $latest);
            $contentMatch = $spell['upstream_content_match'] ?? null;
            if ($known === '' && $contentMatch !== null) {
                // No known upstream version (for example after a rollback): use the last content comparison.
                $updateAvailable = (int) $contentMatch === 0;
            }
        }

        return [
            'spell_id' => (int) $spell['id'],
            'source' => $source['type'] ?? null,
            'source_identifier' => $source['identifier'] ?? null,
            'current_version' => $spell['upstream_version'] ?? null,
            'latest_version' => $spell['upstream_latest_version'] ?? null,
            'checked_at' => $spell['upstream_checked_at'] ?? null,
            'pinned' => (int) ($spell['update_pinned'] ?? 0) === 1,
            'update_available' => $source !== null && (bool) $updateAvailable,
            'revision' => SpellRevision::latestNumber((int) $spell['id']),
        ];
    }

    /**
     * Everything an admin needs to decide on an update: what changes, what happens to every
     * server's variables, and which kept values break the new rules.
     *
     * @return array<string, mixed>
     */
    public static function previewUpdate(array $spell): array
    {
        $upstream = self::fetchUpstream($spell);
        $current = self::currentSnapshot((int) $spell['id']) ?? ['spell' => [], 'variables' => []];
        $target = self::targetSnapshot($current, $upstream['snapshot']);

        return [
            'status' => self::status($spell),
            'hash' => $upstream['hash'],
            'local_hash' => SpellSnapshot::hash($current),
            'version' => $upstream['version'],
            'source' => $upstream['source'],
        ] + self::describeChange((int) $spell['id'], $current, $target, true);
    }

    /**
     * Apply the latest upstream version. $expectedHash must be the hash the admin previewed,
     * so a version published in between is never applied unseen.
     *
     * @param array{removed_variables?: string, notify_servers?: bool, changelog?: string|null, preview_local_hash?: string|null} $options
     *
     * @return array<string, mixed>
     */
    public static function applyUpdate(array $spell, string $expectedHash, array $options = [], ?string $userUuid = null): array
    {
        $spellId = (int) $spell['id'];
        if ((int) ($spell['update_pinned'] ?? 0) === 1) {
            throw new SpellVersionException('This spell is pinned to its current version. Unpin it to update.', 'SPELL_PINNED', 409);
        }
        $upstream = self::fetchUpstream($spell);
        if (!hash_equals($expectedHash, $upstream['hash'])) {
            throw new SpellVersionException('A newer version was published since the preview. Review the changes again.', 'SPELL_UPDATE_CHANGED', 409);
        }

        $versionLock = self::lockSpell($spellId);
        self::ensureBaseline($spellId, $userUuid);
        $current = self::currentSnapshot($spellId) ?? ['spell' => [], 'variables' => []];
        $target = self::targetSnapshot($current, $upstream['snapshot']);
        $diff = SpellSnapshot::diff($current, $target, true);
        $changelog = trim((string) ($options['changelog'] ?? ''));

        $pdo = Database::getPdoConnection();
        $pdo->beginTransaction();
        try {
            // The spell must still be the one the preview was built from, checked under the row lock.
            self::assertPreviewIsCurrent($spellId, $options['preview_local_hash'] ?? null, $pdo);
            $result = self::applySnapshot($spell, $target, SpellSnapshot::UPDATE_FIELDS, $options);

            Spell::updateSpellById($spellId, [
                'upstream_hash' => $upstream['hash'],
                'upstream_version' => $upstream['version'],
                'upstream_latest_hash' => $upstream['hash'],
                'upstream_latest_version' => $upstream['version'],
                'upstream_checked_at' => date('Y-m-d H:i:s'),
                'upstream_content_match' => 1,
            ]);

            $revision = self::record(
                $spellId,
                'update',
                $changelog !== '' ? $changelog : 'Updated from ' . ($upstream['source'] === self::SOURCE_FEATHERCLOUD ? 'FeatherCloud' : 'update URL') . ': ' . SpellSnapshot::summarize($diff),
                $upstream['version'],
                $userUuid,
                ['upstream_hash' => $upstream['hash'], 'upstream_version' => $upstream['version'], 'source' => $upstream['source']] + $result['metadata'],
                true,
                true
            );
            $pdo->commit();
        } catch (\Throwable $e) {
            self::rollbackTransaction($pdo);
            throw $e;
        }
        unset($versionLock);

        if (!empty($options['notify_servers'])) {
            self::notifyServers($spellId, $revision, SpellSnapshot::summarize($diff));
        }

        return ['revision' => $revision, 'diff' => $diff] + $result;
    }

    /**
     * Apply egg file content from another source (for example a custom Git repository) to an
     * existing spell the same way an update does: variables are merged, server values kept and
     * a revision recorded.
     *
     * @param array{removed_variables?: string, notify_servers?: bool} $options
     *
     * @return array<string, mixed>
     */
    public static function applyContent(array $spell, string $content, string $source, string $changelog, array $options = [], ?string $userUuid = null): array
    {
        $spellId = (int) $spell['id'];
        if ((int) ($spell['update_pinned'] ?? 0) === 1) {
            throw new SpellVersionException('This spell is pinned to its current version. Unpin it to update.', 'SPELL_PINNED', 409);
        }
        $upstream = self::snapshotFromContent($content, (int) ($spell['realm_id'] ?? 0));

        $versionLock = self::lockSpell($spellId);
        self::ensureBaseline($spellId, $userUuid);
        $current = self::currentSnapshot($spellId) ?? ['spell' => [], 'variables' => []];
        $target = self::targetSnapshot($current, $upstream);
        $diff = SpellSnapshot::diff($current, $target, true);

        $pdo = Database::getPdoConnection();
        $pdo->beginTransaction();
        try {
            $result = self::applySnapshot($spell, $target, SpellSnapshot::UPDATE_FIELDS, $options);
            $revision = self::record(
                $spellId,
                $source,
                $changelog . ': ' . SpellSnapshot::summarize($diff),
                self::versionFromContent($content),
                $userUuid,
                ['source' => $source, 'content_hash' => hash('sha256', $content)] + $result['metadata'],
                true,
                true
            );
            $pdo->commit();
        } catch (\Throwable $e) {
            self::rollbackTransaction($pdo);
            throw $e;
        }
        unset($versionLock);

        if (!empty($options['notify_servers'])) {
            self::notifyServers($spellId, $revision, SpellSnapshot::summarize($diff));
        }

        return ['revision' => $revision, 'diff' => $diff] + $result;
    }

    /**
     * @return array<string, mixed>
     */
    public static function previewRollback(array $spell, int $revisionNumber): array
    {
        $revision = SpellRevision::get((int) $spell['id'], $revisionNumber);
        if ($revision === null) {
            throw new SpellVersionException('Revision not found', 'REVISION_NOT_FOUND', 404);
        }
        $current = self::currentSnapshot((int) $spell['id']) ?? ['spell' => [], 'variables' => []];

        return ['revision' => self::publicRevision($revision), 'local_hash' => SpellSnapshot::hash($current)] + self::describeChange((int) $spell['id'], $current, $revision['snapshot'], false);
    }

    /**
     * Restore an older revision. Server values follow the same rules as an update, and values
     * a previous update removed are put back when their variable returns.
     *
     * @param array{removed_variables?: string, notify_servers?: bool, preview_local_hash?: string|null} $options
     *
     * @return array<string, mixed>
     */
    public static function rollback(array $spell, int $revisionNumber, array $options = [], ?string $userUuid = null): array
    {
        $spellId = (int) $spell['id'];
        $revision = SpellRevision::get($spellId, $revisionNumber);
        if ($revision === null) {
            throw new SpellVersionException('Revision not found', 'REVISION_NOT_FOUND', 404);
        }
        $versionLock = self::lockSpell($spellId);
        self::ensureBaseline($spellId, $userUuid);
        $current = self::currentSnapshot($spellId) ?? ['spell' => [], 'variables' => []];
        $diff = SpellSnapshot::diff($current, $revision['snapshot']);

        $options['restore_values'] = self::removedValuesSince($spellId, $revisionNumber);

        $pdo = Database::getPdoConnection();
        $pdo->beginTransaction();
        try {
            self::assertPreviewIsCurrent($spellId, $options['preview_local_hash'] ?? null, $pdo);
            $result = self::applySnapshot($spell, $revision['snapshot'], SpellSnapshot::SPELL_FIELDS, $options);

            $upstreamHash = $revision['metadata']['upstream_hash'] ?? null;
            $track = [
                'upstream_hash' => is_string($upstreamHash) ? $upstreamHash : null,
                'upstream_version' => is_string($revision['metadata']['upstream_version'] ?? null) ? $revision['metadata']['upstream_version'] : null,
            ];
            if (!is_string($upstreamHash)) {
                // A local revision (import or edit): compare content with the source again on the next check.
                $track['upstream_content_match'] = null;
                $track['upstream_latest_hash'] = null;
            }
            Spell::updateSpellById($spellId, $track);

            $record = self::record(
                $spellId,
                'rollback',
                'Rolled back to revision ' . $revisionNumber . ': ' . SpellSnapshot::summarize($diff),
                $revision['version_label'] ?? null,
                $userUuid,
                ['rolled_back_to' => $revisionNumber] + (is_string($upstreamHash) ? ['upstream_hash' => $upstreamHash, 'upstream_version' => $revision['metadata']['upstream_version'] ?? null] : []) + $result['metadata'],
                true,
                true
            );
            $pdo->commit();
        } catch (\Throwable $e) {
            self::rollbackTransaction($pdo);
            throw $e;
        }
        unset($versionLock);

        if (!empty($options['notify_servers'])) {
            self::notifyServers($spellId, $record, 'rolled back to revision ' . $revisionNumber);
        }

        return ['revision' => $record, 'diff' => $diff] + $result;
    }

    public static function setPinned(int $spellId, bool $pinned): bool
    {
        return Spell::updateSpellById($spellId, ['update_pinned' => $pinned ? 1 : 0]);
    }

    /**
     * Link a spell to a FeatherCloud catalog egg (or unlink with null). The known version is
     * forgotten so the next check compares content.
     */
    public static function setUpstreamIdentifier(int $spellId, ?string $identifier): bool
    {
        $identifier = $identifier !== null ? trim($identifier) : null;

        return Spell::updateSpellById($spellId, [
            'upstream_identifier' => $identifier === '' ? null : $identifier,
            'upstream_content_match' => null,
            'upstream_hash' => null,
            'upstream_version' => null,
            'upstream_latest_hash' => null,
            'upstream_latest_version' => null,
            'upstream_checked_at' => null,
        ]);
    }

    /**
     * Remember which upstream version a freshly installed spell came from.
     */
    public static function markInstalled(int $spellId, ?string $cloudIdentifier, ?string $content): void
    {
        try {
            $data = [];
            if ($cloudIdentifier !== null && $cloudIdentifier !== '') {
                // Only link the catalog egg. Its version is not read here: a newer egg published
                // between the download and this call would be recorded as installed. The installed
                // version stays unknown until the next check compares the content.
                $data['upstream_identifier'] = $cloudIdentifier;
            } elseif ($content !== null && $content !== '') {
                $hash = hash('sha256', $content);
                $data['upstream_hash'] = $hash;
                $data['upstream_latest_hash'] = $hash;
                $data['upstream_version'] = self::versionFromContent($content);
                $data['upstream_latest_version'] = $data['upstream_version'];
                $data['upstream_checked_at'] = date('Y-m-d H:i:s');
            }
            if ($data !== []) {
                Spell::updateSpellById($spellId, $data);
            }
        } catch (\Throwable $e) {
            App::getInstance(true)->getLogger()->warning('Could not store upstream version for spell ' . $spellId . ': ' . $e->getMessage());
        }
    }

    /**
     * Revision as returned by the API (snapshot and diff against its predecessor included).
     */
    public static function publicRevision(array $revision, bool $withSnapshot = false): array
    {
        $result = $revision;
        if (!$withSnapshot) {
            unset($result['snapshot']);
        }

        return $result;
    }

    /**
     * Download the latest upstream version and turn it into a snapshot.
     *
     * @return array{snapshot: array, hash: string, version: string|null, source: string}
     */
    public static function fetchUpstream(array $spell): array
    {
        $source = self::upstreamSource($spell);
        if ($source === null) {
            throw new SpellVersionException('This spell has no update source. Link it to a FeatherCloud egg or set an update URL.', 'SPELL_NO_UPDATE_SOURCE', 400);
        }

        $version = null;
        $hash = null;
        if ($source['type'] === self::SOURCE_FEATHERCLOUD) {
            $meta = self::cloudEggMeta($source['identifier']);
            $hash = $meta['hash'];
            $version = $meta['version'];
            try {
                $content = (new MythicEggsClient())->downloadEgg($source['identifier']);
            } catch (\Throwable $e) {
                throw new SpellVersionException('Could not download the egg from FeatherCloud: ' . $e->getMessage(), 'SPELL_UPSTREAM_FETCH_FAILED', 502, $e);
            }
        } else {
            if (!SafeUrlFetcher::isAllowedUrl($source['identifier'])) {
                throw new SpellVersionException('The update URL points to a private or unreachable address.', 'EGG_URL_NOT_ALLOWED', 400);
            }
            $content = SafeUrlFetcher::fetch($source['identifier'], EggImportParser::MAX_URL_BYTES, EggImportParser::URL_TIMEOUT);
            if ($content === false || $content === '') {
                throw new SpellVersionException('Could not download the egg from the update URL.', 'SPELL_UPSTREAM_FETCH_FAILED', 502);
            }
        }

        $hash ??= hash('sha256', $content);
        $version ??= self::versionFromContent($content);

        return [
            'snapshot' => self::snapshotFromContent($content, (int) ($spell['realm_id'] ?? 0)),
            'hash' => $hash,
            'version' => $version,
            'source' => $source['type'],
        ];
    }

    /**
     * Parse egg file content (PTDL, Pelican, FeatherPanel export) into a snapshot.
     */
    public static function snapshotFromContent(string $content, int $realmId): array
    {
        try {
            $mapped = SpellsController::mapEggToSpellData(EggImportParser::parse($content)['data'], max(1, $realmId));
        } catch (EggImportException $e) {
            throw new SpellVersionException('The upstream egg could not be read: ' . $e->getMessage(), $e->getErrorCode(), 422, $e);
        } catch (\InvalidArgumentException | \JsonException $e) {
            throw new SpellVersionException('The upstream egg could not be read: ' . $e->getMessage(), 'INVALID_EGG', 422, $e);
        }

        return SpellSnapshot::fromRows($mapped['spell'], $mapped['variables']);
    }

    /**
     * The current snapshot with everything an update may change taken from upstream.
     * The default Docker image stays when the new version still offers it.
     */
    public static function targetSnapshot(array $current, array $upstream): array
    {
        $target = $current;
        foreach (SpellSnapshot::UPDATE_FIELDS as $field) {
            $target['spell'][$field] = $upstream['spell'][$field] ?? null;
        }
        $images = is_array($target['spell']['docker_images'] ?? null) ? $target['spell']['docker_images'] : [];
        $currentDefault = $current['spell']['default_docker_image'] ?? null;
        if (is_string($currentDefault) && in_array($currentDefault, $images, true)) {
            $target['spell']['default_docker_image'] = $currentDefault;
        } elseif (!in_array($target['spell']['default_docker_image'] ?? null, $images, true)) {
            $target['spell']['default_docker_image'] = null;
        }
        $target['variables'] = $upstream['variables'] ?? [];

        return $target;
    }

    /**
     * Serializes changes to one spell and the revision they record, so two admins saving at the
     * same time cannot store their revisions in the wrong order. Keep the returned lock in a
     * variable until the revision is recorded; it is released when that variable goes out of scope.
     * Returns null when the lock could not be taken in time, and the change then goes on unlocked.
     */
    public static function lockSpell(int $spellId): ?PlacementLock
    {
        return PlacementLock::acquire(Database::getPdoConnection(), 'fp_spell_versions_' . $spellId, 15);
    }

    /**
     * Hash of the spell as it is stored now. A preview returns it as `local_hash`, and applying
     * the change sends it back, so a spell edited by someone else in between is not overwritten
     * with a plan the admin never saw.
     */
    public static function localHash(int $spellId): string
    {
        return SpellSnapshot::hash(self::currentSnapshot($spellId) ?? ['spell' => [], 'variables' => []]);
    }

    /**
     * Diff plus the variable plan for every server on the spell.
     *
     * @return array<string, mixed>
     */
    private static function describeChange(int $spellId, array $current, array $target, bool $updatableOnly): array
    {
        $variables = SpellVariable::getVariablesBySpellId($spellId);
        [$values, $names] = self::serverValues($spellId);
        $plan = SpellVariableMerge::plan($variables, $target['variables'] ?? [], $values, $names);

        return [
            'diff' => SpellSnapshot::diff($current, $target, $updatableOnly),
            'variable_plan' => $plan,
            'server_count' => count($values),
            'current' => $current,
            'target' => $target,
        ];
    }

    /**
     * @param list<string> $fields
     * @param array<string, mixed> $options
     *
     * @return array{metadata: array<string, mixed>, plan: array<string, mixed>}
     */
    private static function applySnapshot(array $spell, array $target, array $fields, array $options): array
    {
        $spellId = (int) $spell['id'];
        $removedMode = ($options['removed_variables'] ?? self::REMOVED_KEEP) === self::REMOVED_DELETE ? self::REMOVED_DELETE : self::REMOVED_KEEP;
        $restore = is_array($options['restore_values'] ?? null) ? $options['restore_values'] : [];

        $variables = SpellVariable::getVariablesBySpellId($spellId);
        [$values, $names] = self::serverValues($spellId);
        $plan = SpellVariableMerge::plan($variables, $target['variables'] ?? [], $values, $names);

        $byEnv = [];
        $ambiguous = [];
        foreach ($variables as $variable) {
            $key = trim((string) $variable['env_variable']);
            if ($key === '') {
                continue;
            }
            if (isset($byEnv[$key])) {
                $ambiguous[$key] = true;
                continue;
            }
            $byEnv[$key] = $variable;
        }
        if ($ambiguous !== []) {
            throw new SpellVersionException(
                'Several variables of this spell share the name ' . implode(', ', array_keys($ambiguous)) . ' (ignoring spaces). Rename or remove the duplicates first.',
                'SPELL_VARIABLE_NAME_AMBIGUOUS',
                409
            );
        }

        $pdo = Database::getPdoConnection();
        $ownTransaction = false;
        if (!$pdo->inTransaction()) {
            $ownTransaction = $pdo->beginTransaction();
        }
        try {
            $update = [];
            foreach ($fields as $field) {
                if (
                    in_array($field, SpellSnapshot::INHERITANCE_FIELDS, true)
                    && !array_key_exists($field, $target['spell'] ?? [])
                ) {
                    // The revision predates inheritance tracking: keep the current links.
                    continue;
                }
                $update[$field] = SpellSnapshot::toColumn($field, $target['spell'][$field] ?? null);
            }
            $update = self::dropInvalidInheritance($spell, $update);
            if (in_array('docker_images', $fields, true) || in_array('default_docker_image', $fields, true)) {
                $update['default_docker_image'] = Spell::sanitizeDefaultDockerImage(
                    is_string($update['default_docker_image'] ?? null) ? $update['default_docker_image'] : null,
                    is_string($update['docker_images'] ?? null) ? $update['docker_images'] : null
                );
            }
            if (!Spell::updateSpellById($spellId, $update)) {
                throw new SpellVersionException('Failed to update the spell', 'SPELL_UPDATE_FAILED', 500);
            }

            $insertValue = $pdo->prepare('INSERT INTO featherpanel_server_variables (`server_id`, `variable_id`, `variable_value`) VALUES (:server_id, :variable_id, :variable_value)');
            foreach (SpellSnapshot::normalizeVariables($target['variables'] ?? []) as $variable) {
                $env = $variable['env_variable'];
                $row = [
                    'name' => $variable['name'],
                    'description' => $variable['description'],
                    'env_variable' => $env,
                    'default_value' => $variable['default_value'],
                    'user_viewable' => $variable['user_viewable'] ? 'true' : 'false',
                    'user_editable' => $variable['user_editable'] ? 'true' : 'false',
                    'rules' => $variable['rules'],
                    'field_type' => $variable['field_type'],
                ];
                if (isset($byEnv[$env])) {
                    $variableId = (int) $byEnv[$env]['id'];
                    if (!SpellVariable::updateVariable($variableId, $row)) {
                        throw new SpellVersionException('Failed to update variable ' . $env, 'SPELL_UPDATE_FAILED', 500);
                    }
                } else {
                    $variableId = SpellVariable::createVariable(['spell_id' => $spellId] + $row);
                    if ($variableId === false) {
                        throw new SpellVersionException('Failed to add variable ' . $env, 'SPELL_UPDATE_FAILED', 500);
                    }
                }
                // Every server needs a value row, or Wings would start it without the variable.
                foreach ($values as $serverId => $serverValues) {
                    if (!array_key_exists($variableId, $serverValues)) {
                        $insertValue->execute([
                            'server_id' => $serverId,
                            'variable_id' => $variableId,
                            'variable_value' => (string) ($restore[$serverId][$env] ?? $variable['default_value']),
                        ]);
                    }
                }
            }

            $removedValues = [];
            if ($removedMode === self::REMOVED_DELETE) {
                foreach ($plan['removed'] as $env) {
                    foreach ($plan['servers'] as $server) {
                        if (array_key_exists($env, $server['removed'])) {
                            $removedValues[$server['server_id']][$env] = $server['removed'][$env];
                        }
                    }
                    SpellVariable::deleteVariable((int) $byEnv[$env]['id']);
                }
            }

            if ($ownTransaction) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($ownTransaction) {
                try {
                    $pdo->rollBack();
                } catch (\Throwable) {
                    // Already rolled back by the driver.
                }
            }
            throw $e instanceof SpellVersionException ? $e : new SpellVersionException('Failed to apply the spell version: ' . $e->getMessage(), 'SPELL_UPDATE_FAILED', 500, $e);
        }

        return [
            'metadata' => [
                'removed_variables' => $plan['removed'],
                'removed_mode' => $removedMode,
                'removed_values' => $removedValues,
                'invalid_values' => $plan['invalid_count'],
            ],
            'plan' => $plan,
        ];
    }

    /**
     * Values that updates after $revisionNumber deleted, newest last, per server and variable.
     *
     * @return array<int, array<string, string>>
     */
    private static function removedValuesSince(int $spellId, int $revisionNumber): array
    {
        $result = [];
        // Every later revision counts, also when the spell has more than 500 revisions.
        $revisions = SpellRevision::metadataAfter($spellId, $revisionNumber);
        foreach ($revisions as $revision) {
            foreach ((array) ($revision['metadata']['removed_values'] ?? []) as $serverId => $values) {
                foreach ((array) $values as $env => $value) {
                    // The first removal holds the value the server had before.
                    $result[(int) $serverId][(string) $env] ??= (string) $value;
                }
            }
        }

        return $result;
    }

    /**
     * @return array{0: array<int, array<int, string>>, 1: array<int, string>}
     */
    private static function serverValues(int $spellId): array
    {
        $values = [];
        $names = [];
        foreach (Server::getServersBySpellId($spellId) as $server) {
            $values[(int) $server['id']] = [];
            $names[(int) $server['id']] = (string) ($server['name'] ?? ('#' . $server['id']));
        }
        if ($values === []) {
            return [$values, $names];
        }
        $stmt = Database::getPdoConnection()->prepare('SELECT sv.server_id, sv.variable_id, sv.variable_value FROM featherpanel_server_variables sv
            INNER JOIN featherpanel_servers s ON s.id = sv.server_id WHERE s.spell_id = :spell_id');
        $stmt->execute(['spell_id' => $spellId]);
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $values[(int) $row['server_id']][(int) $row['variable_id']] = (string) $row['variable_value'];
        }

        return [$values, $names];
    }

    private static function notifyServers(int $spellId, ?array $revision, string $summary): void
    {
        $notice = json_encode([
            'revision' => $revision['revision'] ?? null,
            'version' => $revision['version_label'] ?? null,
            'summary' => $summary,
            'at' => date('c'),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $stmt = Database::getPdoConnection()->prepare('UPDATE featherpanel_servers SET spell_change_notice = :notice WHERE spell_id = :spell_id');
        $stmt->execute(['notice' => $notice, 'spell_id' => $spellId]);
    }

    /**
     * @return array{hash: string|null, version: string|null}
     */
    private static function cloudEggMeta(string $identifier): array
    {
        $enabled = App::getInstance(true)->getConfig()->getSetting(ConfigInterface::FEATHERCLOUD_EGGS_ENABLED, 'true') ?? 'true';
        if ($enabled !== 'true') {
            throw new SpellVersionException('FeatherCloud eggs are turned off in the settings.', 'FEATHERCLOUD_EGGS_DISABLED', 400);
        }
        try {
            $egg = (new MythicEggsClient())->getEgg($identifier)['data'];
        } catch (\Throwable $e) {
            throw new SpellVersionException('Could not reach FeatherCloud for egg ' . $identifier . ': ' . $e->getMessage(), 'SPELL_UPSTREAM_FETCH_FAILED', 502, $e);
        }
        $hash = is_string($egg['hash'] ?? null) && preg_match('/^[a-f0-9]{64}$/i', $egg['hash']) ? strtolower($egg['hash']) : null;
        $version = is_string($egg['version'] ?? null) && $egg['version'] !== '' ? $egg['version'] : null;
        if ($version === null && is_string($egg['lastUpdated'] ?? null) && $egg['lastUpdated'] !== '') {
            $timestamp = strtotime($egg['lastUpdated']);
            $version = $timestamp !== false ? gmdate('Y-m-d H:i', $timestamp) . ' UTC' : null;
        }

        return ['hash' => $hash, 'version' => $version];
    }

    private static function versionFromContent(string $content): ?string
    {
        try {
            $data = EggImportParser::parse($content)['data'];
        } catch (\Throwable) {
            return null;
        }
        foreach ([$data['exported_at'] ?? null, $data['_featherpanel']['export_info']['exported_at'] ?? null] as $candidate) {
            if (is_string($candidate) && $candidate !== '') {
                return mb_substr($candidate, 0, 191);
            }
        }

        return null;
    }

    /**
     * A rollback can bring back a link to a spell that was deleted or moved to another realm,
     * or that now points back here. Drop such a link instead of restoring a broken chain.
     *
     * @param array<string, mixed> $update
     *
     * @return array<string, mixed>
     */
    private static function dropInvalidInheritance(array $spell, array $update): array
    {
        $spellId = (int) $spell['id'];
        foreach (SpellSnapshot::INHERITANCE_FIELDS as $field) {
            if (!array_key_exists($field, $update) || $update[$field] === null) {
                continue;
            }
            $parentId = (int) $update[$field];
            $parent = $parentId > 0 && $parentId !== $spellId ? Spell::getSpellById($parentId) : null;
            if (!$parent || (int) $parent['realm_id'] !== (int) $spell['realm_id']) {
                $update[$field] = null;
                continue;
            }
            // Walk up from the parent: reaching this spell again would close a cycle.
            $seen = [$spellId => true];
            $queue = [$parent];
            while ($queue !== []) {
                $node = array_shift($queue);
                $nodeId = (int) $node['id'];
                if (isset($seen[$nodeId])) {
                    $update[$field] = null;
                    break;
                }
                $seen[$nodeId] = true;
                foreach (SpellSnapshot::INHERITANCE_FIELDS as $link) {
                    $nextId = (int) ($node[$link] ?? 0);
                    $next = $nextId > 0 ? Spell::getSpellById($nextId) : null;
                    if ($next) {
                        $queue[] = $next;
                    }
                }
            }
        }

        return $update;
    }

    /**
     * Lock the spell row and check it still matches the preview. Call inside the write transaction.
     */
    private static function assertPreviewIsCurrent(int $spellId, mixed $expectedLocalHash, \PDO $pdo): void
    {
        $stmt = $pdo->prepare('SELECT `id` FROM featherpanel_spells WHERE `id` = :id FOR UPDATE');
        $stmt->execute(['id' => $spellId]);
        if (!is_string($expectedLocalHash) || $expectedLocalHash === '') {
            return;
        }
        if (!hash_equals($expectedLocalHash, self::localHash($spellId))) {
            throw new SpellVersionException('This spell was changed since the preview. Review the changes again.', 'SPELL_LOCAL_CHANGED', 409);
        }
    }

    private static function rollbackTransaction(\PDO $pdo): void
    {
        try {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        } catch (\Throwable) {
            // Already rolled back by the driver.
        }
    }
}
