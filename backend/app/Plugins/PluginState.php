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

use App\App;
use App\Chat\Database;
use App\Runtime\WorkerRestart;

/**
 * Enable / disable state for installed addons.
 *
 * A missing row is treated as enabled so existing installs keep working.
 */
class PluginState
{
    /** @var array<string, bool>|null */
    private static ?array $cache = null;

    public static function resetCache(): void
    {
        self::$cache = null;
    }

    /**
     * @return array<string, bool> identifier => enabled
     */
    public static function all(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }

        try {
            $pdo = Database::getPdoConnection();
            $stmt = $pdo->query("SELECT name, enabled FROM featherpanel_addons WHERE deleted = 'false'");
            if ($stmt === false) {
                return [];
            }
            $states = [];
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                $name = (string) ($row['name'] ?? '');
                if ($name === '') {
                    continue;
                }
                $states[$name] = ($row['enabled'] ?? 'true') === 'true';
            }
            $stmt->closeCursor();
            self::$cache = $states;

            return self::$cache;
        } catch (\Throwable $e) {
            try {
                App::getInstance(true)->getLogger()->warning('Failed to load plugin enable states: ' . $e->getMessage());
            } catch (\Throwable $ignored) {
                // Leave the cache empty so the next call retries the query.
            }

            return [];
        }
    }

    public static function isEnabled(string $identifier): bool
    {
        if ($identifier === '' || ObsoleteAddons::isObsolete($identifier)) {
            return false;
        }

        $states = self::all();

        return $states[$identifier] ?? true;
    }

    /**
     * Persist the enabled flag, optionally invoking lifecycle hooks.
     *
     * @return array{ok: bool, enabled: bool, message: string}
     */
    public static function setEnabled(string $identifier, bool $enabled, bool $invokeHooks = true): array
    {
        if ($identifier === '' || !PluginConfig::isValidIdentifier($identifier)) {
            return ['ok' => false, 'enabled' => false, 'message' => 'Invalid plugin identifier'];
        }
        if (ObsoleteAddons::isObsolete($identifier)) {
            return ['ok' => false, 'enabled' => false, 'message' => 'This addon is obsolete'];
        }

        $config = PluginHelper::getPluginConfig($identifier);
        if ($config === [] || !isset($config['plugin'])) {
            return ['ok' => false, 'enabled' => false, 'message' => 'Plugin not found'];
        }

        $previous = self::isEnabled($identifier);
        try {
            self::upsert($identifier, $enabled);
        } catch (\Throwable $e) {
            return ['ok' => false, 'enabled' => $previous, 'message' => 'Failed to save plugin state: ' . $e->getMessage()];
        }

        self::resetCache();

        if ($enabled) {
            PluginIsolation::clearFailures($identifier);
        }

        if ($invokeHooks && $previous !== $enabled) {
            self::invokeLifecycleHook($identifier, $enabled ? 'pluginEnable' : 'pluginDisable');
        }

        try {
            WorkerRestart::request($enabled ? 'plugin-enabled:' . $identifier : 'plugin-disabled:' . $identifier);
        } catch (\Throwable $e) {
            App::getInstance(true)->getLogger()->warning('Failed to request worker restart after plugin state change: ' . $e->getMessage());
        }

        return ['ok' => true, 'enabled' => $enabled, 'message' => $enabled ? 'Plugin enabled' : 'Plugin disabled'];
    }

    /**
     * @return list<string>
     */
    public static function listEnabledIdentifiers(?array $candidates = null): array
    {
        if ($candidates === null) {
            $candidates = PluginFrontendScanner::listPluginIdentifiers(true);
        }

        $out = [];
        foreach ($candidates as $identifier) {
            if (!is_string($identifier) || $identifier === '') {
                continue;
            }
            if (self::isEnabled($identifier)) {
                $out[] = $identifier;
            }
        }

        return $out;
    }

    private static function upsert(string $identifier, bool $enabled): void
    {
        $pdo = Database::getPdoConnection();
        $flag = $enabled ? 'true' : 'false';
        $stmt = $pdo->prepare('SELECT id FROM featherpanel_addons WHERE name = :name LIMIT 1');
        $stmt->execute([':name' => $identifier]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($row) {
            $update = $pdo->prepare("UPDATE featherpanel_addons SET enabled = :enabled, deleted = 'false', date = CURRENT_TIMESTAMP WHERE name = :name");
            $update->execute([':enabled' => $flag, ':name' => $identifier]);

            return;
        }

        $insert = $pdo->prepare("INSERT INTO featherpanel_addons (name, enabled, locked, deleted, date) VALUES (:name, :enabled, 'false', 'false', CURRENT_TIMESTAMP)");
        $insert->execute([':name' => $identifier, ':enabled' => $flag]);
    }

    private static function invokeLifecycleHook(string $identifier, string $method): void
    {
        try {
            $class = PluginProcessor::resolveEntryClass($identifier);
            if ($class === null || !method_exists($class, $method)) {
                return;
            }
            $class::$method();
        } catch (\Throwable $e) {
            App::getInstance(true)->getLogger()->error(
                'Plugin ' . $identifier . ' ' . $method . ' hook failed: ' . $e->getMessage()
            );
        }
    }
}
