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
 * PluginSettings class for managing plugin settings in the database.
 *
 * This class provides secure and advanced methods for managing plugin settings
 * with proper error handling, input validation, and transaction support.
 */
class PluginSettings extends PluginDB
{
    /**
     * Set a setting in the database with validation and error handling.
     *
     * @param string $identifier The identifier of the plugin
     * @param string $key The key of the setting
     * @param array $settings The settings to set
     *
     * @throws \PDOException If database operation fails
     * @throws \InvalidArgumentException If input validation fails
     */
    public static function setSettings(string $identifier, string $key, array $settings): void
    {
        self::validateInput($identifier, $key);

        $conn = Database::getPdoConnection();
        $maxAttempts = 3;

        for ($attempt = 1; $attempt <= $maxAttempts; ++$attempt) {
            // Join a transaction the caller already opened instead of failing on it, and never
            // roll it back or commit it here: that belongs to the caller.
            $joinedTransaction = $conn->inTransaction();

            try {
                if (!$joinedTransaction) {
                    $conn->beginTransaction();
                }

                // Check if setting already exists. A concurrent transaction may update
                // the row after this snapshot read, so MariaDB can reject the later UPDATE
                // with ER_CHECKREAD (1020) when innodb_snapshot_isolation is enabled.
                $stmt = $conn->prepare('
                    SELECT id
                    FROM featherpanel_addons_settings
                    WHERE identifier = :identifier
                    AND `key` = :key
                    LIMIT 1
                ');

                $stmt->execute([
                    ':identifier' => self::sanitizeInput($identifier),
                    ':key' => self::sanitizeInput($key),
                ]);

                $exists = $stmt->fetch(\PDO::FETCH_ASSOC);
                // Store raw string values: JSON and other structured settings must not pass through
                // htmlspecialchars() (used by sanitizeInput), or quotes become entities and break decode.
                // Identifier/key are still validated; PDO parameters prevent SQL injection on the value.
                $value = $settings['value'] ?? '';
                if (!is_string($value)) {
                    $value = (string) $value;
                }
                if ($value === PluginSettingCrypto::MASK && PluginSettingCrypto::isSensitiveType(PluginSettingCrypto::fieldType($identifier, $key))) {
                    if (!$joinedTransaction) {
                        $conn->rollBack();
                    }

                    return;
                }

                $value = PluginSettingCrypto::encryptIfSensitive($identifier, $key, $value);

                if ($exists) {
                    $stmt = $conn->prepare("
                        UPDATE featherpanel_addons_settings
                        SET value = :value,
                            date = CURRENT_TIMESTAMP,
                            deleted = 'false'
                        WHERE identifier = :identifier
                        AND `key` = :key
                    ");
                } else {
                    $stmt = $conn->prepare("
                        INSERT INTO featherpanel_addons_settings
                        (identifier, `key`, value, locked, deleted, date)
                        VALUES (:identifier, :key, :value, 'false', 'false', CURRENT_TIMESTAMP)
                    ");
                }

                $stmt->execute([
                    ':identifier' => $identifier,
                    ':key' => $key,
                    ':value' => $value,
                ]);

                if (!$joinedTransaction) {
                    $conn->commit();
                }

                return;
            } catch (\PDOException $e) {
                if (!$joinedTransaction && $conn->inTransaction()) {
                    $conn->rollBack();
                }

                // MariaDB already rolled back the whole transaction on 1020, so inside a
                // caller's transaction the error is passed on for the caller to retry.
                if (!$joinedTransaction && $attempt < $maxAttempts && self::isRecordChangedError($e)) {
                    // Start a fresh transaction so the next SELECT sees the latest committed row.
                    usleep(10000 * $attempt);

                    continue;
                }

                throw new \PDOException('Failed to set setting: ' . $e->getMessage(), (int) $e->getCode(), $e);
            } catch (\Throwable $e) {
                if (!$joinedTransaction && $conn->inTransaction()) {
                    $conn->rollBack();
                }

                throw $e;
            }
        }
    }

    public static function setSetting(string $identifier, string $key, string $value): void
    {
        self::setSettings($identifier, $key, ['value' => $value]);
    }

    /**
     * Delete a setting from the database with transaction support.
     *
     * @param string $identifier The identifier of the plugin
     * @param string $key The key of the setting
     *
     * @throws \PDOException If database operation fails
     * @throws \InvalidArgumentException If input validation fails
     */
    public static function deleteSettings(string $identifier, string $key): void
    {
        self::validateInput($identifier, $key);
    
        $conn = Database::getPdoConnection();
        $joinedTransaction = $conn->inTransaction();
    
        try {
            if (!$joinedTransaction) {
                $conn->beginTransaction();
            }
    
            $stmt = $conn->prepare("
                UPDATE featherpanel_addons_settings
                SET deleted = 'true',
                    date = CURRENT_TIMESTAMP
                WHERE identifier = :identifier
                AND `key` = :key
            ");
    
            $stmt->execute([
                ':identifier' => self::sanitizeInput($identifier),
                ':key' => self::sanitizeInput($key),
            ]);
    
            if (!$joinedTransaction) {
                $conn->commit();
            }
        } catch (\PDOException $e) {
            if (!$joinedTransaction && $conn->inTransaction()) {
                $conn->rollBack();
            }
    
            throw new \PDOException(
                'Failed to delete setting: ' . $e->getMessage(),
                (int) $e->getCode(),
                $e
            );
        } catch (\Throwable $e) {
            if (!$joinedTransaction && $conn->inTransaction()) {
                $conn->rollBack();
            }
    
            throw $e;
        }
    }

    /**
     * Get a setting from the database with proper error handling.
     *
     * @param string $identifier The identifier of the plugin
     * @param string $key The key of the setting
     *
     * @throws \PDOException If database operation fails
     * @throws \InvalidArgumentException If input validation fails
     *
     * @return string The value of the setting
     */
    public static function getSetting(string $identifier, string $key): ?string
    {
        self::validateInput($identifier, $key);

        $conn = Database::getPdoConnection();

        try {
            $stmt = $conn->prepare("
					SELECT value 
					FROM featherpanel_addons_settings 
					WHERE identifier = :identifier 
					AND `key` = :key 
					AND deleted = 'false'
					LIMIT 1
				");

            $stmt->execute([
                ':identifier' => self::sanitizeInput($identifier),
                ':key' => self::sanitizeInput($key),
            ]);

            $result = $stmt->fetch(\PDO::FETCH_ASSOC);

            return $result ? PluginSettingCrypto::decryptValue((string) $result['value']) : null;
        } catch (\PDOException $e) {
            throw new \PDOException('Failed to get setting: ' . $e->getMessage());
        }
    }

    /**
     * Get all settings for a plugin with proper error handling.
     *
     * @param string $identifier The identifier of the plugin
     *
     * @throws \PDOException If database operation fails
     * @throws \InvalidArgumentException If input validation fails
     *
     * @return array All settings for the plugin
     */
    public static function getSettings(string $identifier): array
    {
        self::validateInput($identifier);

        $conn = Database::getPdoConnection();

        try {
            $stmt = $conn->prepare("
					SELECT * 
					FROM featherpanel_addons_settings 
					WHERE identifier = :identifier 
					AND deleted = 'false'
				");

            $stmt->execute([
                ':identifier' => self::sanitizeInput($identifier),
            ]);

            return $stmt->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\PDOException $e) {
            throw new \PDOException('Failed to get settings: ' . $e->getMessage());
        }
    }

    /**
     * Get the stored settings of a plugin as a key => value map.
     *
     * @param string $identifier The identifier of the plugin
     *
     * @throws \PDOException If database operation fails
     *
     * @return array<string, string>
     */
    public static function getSettingValues(string $identifier): array
    {
        $values = [];
        foreach (self::getSettings($identifier) as $row) {
            if (isset($row['key'])) {
                $values[(string) $row['key']] = PluginSettingCrypto::decryptValue((string) ($row['value'] ?? ''));
            }
        }

        return $values;
    }

    /**
     * Save the `default` of every setting declared in conf.yml that is not stored yet.
     *
     * Existing values are never overwritten, so this is safe to call on install,
     * on update and when the admin settings page is opened.
     *
     * @param string $identifier The identifier of the plugin
     * @param array|null $schema The `config:` block of conf.yml (loaded from the plugin when null)
     *
     * @throws \PDOException If database operation fails
     *
     * @return array<string, string> The defaults that were saved
     */
    public static function applyDefaults(string $identifier, ?array $schema = null): array
    {
        if ($schema === null) {
            $schema = PluginConfig::getPluginRequiredAdminConfig($identifier);
        }

        $missing = PluginSettingsSchema::missingDefaults($schema, array_keys(self::getSettingValues($identifier)));
        foreach ($missing as $key => $value) {
            self::setSettings($identifier, $key, ['value' => $value]);
        }

        return $missing;
    }

    /**
     * Permanently remove every setting row for a plugin (used by clean uninstall).
     */
    public static function deleteAllSettings(string $identifier): int
    {
        self::validateInput($identifier);

        $conn = Database::getPdoConnection();
        $stmt = $conn->prepare('DELETE FROM featherpanel_addons_settings WHERE identifier = :identifier');
        $stmt->execute([':identifier' => self::sanitizeInput($identifier)]);

        return $stmt->rowCount();
    }

    /**
     * Check whether a PDO error is MariaDB/MySQL ER_CHECKREAD (1020).
     *
     * @param \PDOException $exception The database exception
     */
    private static function isRecordChangedError(\PDOException $exception): bool
    {
        return isset($exception->errorInfo[1]) && (int) $exception->errorInfo[1] === 1020;
    }

    /**
     * Validate input parameters.
     *
     * @param string $identifier The identifier to validate
     * @param string|null $key The key to validate (optional)
     *
     * @throws \InvalidArgumentException If validation fails
     */
    private static function validateInput(string $identifier, ?string $key = null): void
    {
        if (empty($identifier) || strlen($identifier) > 255) {
            throw new \InvalidArgumentException('Invalid identifier');
        }

        if ($key !== null && (empty($key) || strlen($key) > 255)) {
            throw new \InvalidArgumentException('Invalid key');
        }
    }

    /**
     * Sanitize input to prevent SQL injection.
     *
     * @param string $input The input to sanitize
     *
     * @return string The sanitized input
     */
    private static function sanitizeInput(string $input): string
    {
        return htmlspecialchars(strip_tags($input), ENT_QUOTES, 'UTF-8');
    }
}
