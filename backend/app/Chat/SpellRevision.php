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

namespace App\Chat;

/**
 * Stored versions of a spell (featherpanel_spell_revisions).
 */
class SpellRevision
{
    private static string $table = 'featherpanel_spell_revisions';

    /**
     * @param array<string, mixed> $snapshot
     * @param array<string, mixed> $metadata
     */
    public static function create(
        int $spellId,
        string $source,
        array $snapshot,
        string $hash,
        ?string $changelog = null,
        ?string $versionLabel = null,
        array $metadata = [],
        ?string $createdBy = null,
    ): int | false {
        if ($spellId <= 0) {
            return false;
        }
        $pdo = Database::getPdoConnection();
        $encodedSnapshot = json_encode($snapshot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $encodedMetadata = $metadata === [] ? null : json_encode($metadata, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($encodedSnapshot === false || $encodedMetadata === false) {
            return false;
        }

        // Two writers on one spell can race for the same number: retry on the unique key.
        for ($attempt = 0; $attempt < 3; ++$attempt) {
            $next = self::latestNumber($spellId) + 1;
            $stmt = $pdo->prepare('INSERT INTO ' . self::$table . ' (`spell_id`, `revision`, `source`, `version_label`, `changelog`, `snapshot`, `snapshot_hash`, `metadata`, `created_by`)
                VALUES (:spell_id, :revision, :source, :version_label, :changelog, :snapshot, :snapshot_hash, :metadata, :created_by)');
            try {
                $stmt->execute([
                    'spell_id' => $spellId,
                    'revision' => $next,
                    'source' => substr($source, 0, 32),
                    'version_label' => $versionLabel !== null ? mb_substr($versionLabel, 0, 191) : null,
                    'changelog' => $changelog,
                    'snapshot' => $encodedSnapshot,
                    'snapshot_hash' => $hash,
                    'metadata' => $encodedMetadata,
                    'created_by' => $createdBy,
                ]);

                return (int) $pdo->lastInsertId();
            } catch (\PDOException $e) {
                if ((string) $e->getCode() !== '23000') {
                    throw $e;
                }
            }
        }

        return false;
    }

    public static function latestNumber(int $spellId): int
    {
        $stmt = Database::getPdoConnection()->prepare('SELECT COALESCE(MAX(`revision`), 0) FROM ' . self::$table . ' WHERE spell_id = :spell_id');
        $stmt->execute(['spell_id' => $spellId]);

        return (int) $stmt->fetchColumn();
    }

    public static function latest(int $spellId): ?array
    {
        $stmt = Database::getPdoConnection()->prepare('SELECT * FROM ' . self::$table . ' WHERE spell_id = :spell_id ORDER BY `revision` DESC LIMIT 1');
        $stmt->execute(['spell_id' => $spellId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row ? self::decode($row) : null;
    }

    public static function get(int $spellId, int $revision): ?array
    {
        $stmt = Database::getPdoConnection()->prepare('SELECT * FROM ' . self::$table . ' WHERE spell_id = :spell_id AND `revision` = :revision LIMIT 1');
        $stmt->execute(['spell_id' => $spellId, 'revision' => $revision]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row ? self::decode($row) : null;
    }

    /**
     * Newest first, without the snapshots.
     *
     * @return list<array<string, mixed>>
     */
    public static function listForSpell(int $spellId, int $limit = 100): array
    {
        $limit = max(1, min(500, $limit));
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('SELECT `id`, `spell_id`, `revision`, `source`, `version_label`, `changelog`, `snapshot_hash`, `metadata`, `created_by`, `created_at`
            FROM ' . self::$table . ' WHERE spell_id = :spell_id ORDER BY `revision` DESC LIMIT ' . $limit);
        $stmt->execute(['spell_id' => $spellId]);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        // Usernames in a second query: the users table may use another collation than this one.
        $uuids = array_values(array_unique(array_filter(array_column($rows, 'created_by'), static fn ($uuid): bool => is_string($uuid) && $uuid !== '')));
        $usernames = [];
        if ($uuids !== []) {
            $users = $pdo->prepare('SELECT `uuid`, `username` FROM featherpanel_users WHERE `uuid` IN (' . implode(',', array_fill(0, count($uuids), '?')) . ')');
            $users->execute($uuids);
            foreach ($users->fetchAll(\PDO::FETCH_ASSOC) as $user) {
                $usernames[(string) $user['uuid']] = (string) $user['username'];
            }
        }

        return array_map(static function (array $row) use ($usernames): array {
            $row['created_by_username'] = $usernames[(string) ($row['created_by'] ?? '')] ?? null;
            $row['metadata'] = self::decodeJson($row['metadata'] ?? null);
            $row['revision'] = (int) $row['revision'];
            $row['id'] = (int) $row['id'];
            $row['spell_id'] = (int) $row['spell_id'];

            return $row;
        }, $rows);
    }

    /**
     * Metadata of the revisions after $revisionNumber, oldest first, without a limit.
     *
     * @return list<array<string, mixed>>
     */
    public static function metadataAfter(int $spellId, int $revisionNumber): array
    {
        $stmt = Database::getPdoConnection()->prepare('SELECT `revision`, `metadata` FROM ' . self::$table . ' WHERE spell_id = :spell_id AND `revision` > :revision ORDER BY `revision` ASC');
        $stmt->execute(['spell_id' => $spellId, 'revision' => $revisionNumber]);
        $result = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $result[] = ['revision' => (int) $row['revision'], 'metadata' => self::decodeJson($row['metadata'] ?? null)];
        }

        return $result;
    }

    public static function countForSpell(int $spellId): int
    {
        $stmt = Database::getPdoConnection()->prepare('SELECT COUNT(*) FROM ' . self::$table . ' WHERE spell_id = :spell_id');
        $stmt->execute(['spell_id' => $spellId]);

        return (int) $stmt->fetchColumn();
    }

    private static function decode(array $row): array
    {
        $row['snapshot'] = self::decodeJson($row['snapshot'] ?? null) ?? ['spell' => [], 'variables' => []];
        $row['metadata'] = self::decodeJson($row['metadata'] ?? null);
        $row['revision'] = (int) $row['revision'];
        $row['id'] = (int) $row['id'];
        $row['spell_id'] = (int) $row['spell_id'];

        return $row;
    }

    private static function decodeJson(mixed $value): ?array
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        $decoded = json_decode($value, true);

        return is_array($decoded) ? $decoded : null;
    }
}
