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

namespace App\Plugins;

use App\Chat\Database;

/**
 * Optional per-server plugin settings (conf.yml fields with `scope: server`).
 */
class PluginServerSettings
{
    public const TABLE = 'featherpanel_addons_server_settings';

    /**
     * @return array<string, string>
     */
    public static function getValues(string $identifier, string $serverUuid): array
    {
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('SELECT `key`, value FROM ' . self::TABLE . " WHERE identifier = :identifier AND server_uuid = :server_uuid AND deleted = 'false'");
        $stmt->execute([
            ':identifier' => $identifier,
            ':server_uuid' => $serverUuid,
        ]);
        $out = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $key = (string) ($row['key'] ?? '');
            if ($key === '') {
                continue;
            }
            $out[$key] = PluginSettingCrypto::decryptValue((string) ($row['value'] ?? ''));
        }
        $stmt->closeCursor();

        return $out;
    }

    public static function setValue(string $identifier, string $serverUuid, string $key, string $value): void
    {
        if ($identifier === '' || $serverUuid === '' || $key === '') {
            return;
        }
        if ($value === PluginSettingCrypto::MASK) {
            return;
        }
        $stored = PluginSettingCrypto::encryptIfSensitive($identifier, $key, $value);
        $pdo = Database::getPdoConnection();
        $stmt = $pdo->prepare('SELECT id FROM ' . self::TABLE . ' WHERE identifier = :identifier AND server_uuid = :server_uuid AND `key` = :key LIMIT 1');
        $stmt->execute([
            ':identifier' => $identifier,
            ':server_uuid' => $serverUuid,
            ':key' => $key,
        ]);
        $exists = $stmt->fetch(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        if ($exists) {
            $update = $pdo->prepare('UPDATE ' . self::TABLE . " SET value = :value, deleted = 'false', date = CURRENT_TIMESTAMP WHERE id = :id");
            $update->execute([':value' => $stored, ':id' => $exists['id']]);
            $update->closeCursor();

            return;
        }
        $insert = $pdo->prepare('INSERT INTO ' . self::TABLE . " (identifier, server_uuid, `key`, value, deleted, date) VALUES (:identifier, :server_uuid, :key, :value, 'false', CURRENT_TIMESTAMP)");
        $insert->execute([
            ':identifier' => $identifier,
            ':server_uuid' => $serverUuid,
            ':key' => $key,
            ':value' => $stored,
        ]);
        $insert->closeCursor();
    }

    /**
     * @param array<string, string> $values
     */
    public static function setValues(string $identifier, string $serverUuid, array $values): void
    {
        foreach ($values as $key => $value) {
            $key = (string) $key;
            if ($key === '') {
                continue;
            }
            self::setValue($identifier, $serverUuid, $key, (string) $value);
        }
    }

    public static function deleteAll(string $identifier, ?string $serverUuid = null): int
    {
        $pdo = Database::getPdoConnection();
        if ($serverUuid === null) {
            $stmt = $pdo->prepare('DELETE FROM ' . self::TABLE . ' WHERE identifier = :identifier');
            $stmt->execute([':identifier' => $identifier]);
        } else {
            $stmt = $pdo->prepare('DELETE FROM ' . self::TABLE . ' WHERE identifier = :identifier AND server_uuid = :server_uuid');
            $stmt->execute([':identifier' => $identifier, ':server_uuid' => $serverUuid]);
        }
        $count = $stmt->rowCount();
        $stmt->closeCursor();

        return $count;
    }
}
