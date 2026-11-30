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
use App\Plugins\Mixins\MixinManager;

class PluginProcessor
{
    private static array $pluginCache = [];
    private static array $validationCache = [];
    private static array $mixinCache = [];

    /**
     * Get the event class for a plugin.
     *
     * @param string $identifier The plugin identifier
     *
     * @return AppPlugin|null The event class instance or null if not found
     */
    public static function getEventProcessor(string $identifier): ?AppPlugin
    {
        // Return cached instance if available
        if (isset(self::$pluginCache[$identifier])) {
            return self::$pluginCache[$identifier];
        }

        $logger = App::getInstance(true)->getLogger();

        try {
            // Get and validate plugin config
            $config = PluginHelper::getPluginConfig($identifier);
            if (empty($config)) {
                $logger->warning('Invalid or empty config for plugin: ' . $identifier);

                return null;
            }

            $entryClass = $config['plugin']['name'];

            $eventClass = "App\\Addons\\{$identifier}\\{$entryClass}";
            $entryFile = PluginHelper::getPluginsDir() . '/' . $identifier . '/' . $entryClass . '.php';
            if (is_file($entryFile)) {
                $lint = PluginIsolation::lintFile($entryFile);
                if ($lint !== null) {
                    PluginIsolation::fail($identifier, 'lint', $lint, $entryFile);
                    self::$validationCache[$identifier] = false;

                    return null;
                }
            }
            if (!class_exists($eventClass)) {
                $discovered = self::discoverAppPluginClassInAddonRoot($identifier);
                if ($discovered !== null) {
                    $eventClass = $discovered;
                }
            }
            if (!class_exists($eventClass)) {
                $logger->warning("Event class not found: {$eventClass}");

                return null;
            }

            if (!is_subclass_of($eventClass, AppPlugin::class)) {
                $logger->warning("Class {$eventClass} does not implement AppPlugin");

                return null;
            }

            // Create and cache instance
            $instance = PluginIsolation::run($identifier, 'constructor', static function () use ($eventClass) {
                return new $eventClass();
            });
            if (!$instance instanceof AppPlugin) {
                return null;
            }
            self::$pluginCache[$identifier] = $instance;

            return $instance;
        } catch (\Throwable $e) {
            $logger->error('Failed to initialize plugin event processor: ' . $e->getMessage(), false);
            PluginIsolation::fail($identifier, 'constructor', $e);

            return null;
        }
    }

    /**
     * Check if a plugin has a valid event implementation.
     *
     * @param string $identifier The plugin identifier
     *
     * @return bool True if plugin has valid event, false otherwise
     */
    public static function hasValidEvent(string $identifier): bool
    {
        // Use cached validation result if available
        if (isset(self::$validationCache[$identifier])) {
            return self::$validationCache[$identifier];
        }

        $result = self::getEventProcessor($identifier) !== null;
        self::$validationCache[$identifier] = $result;

        return $result;
    }

    /**
     * Process an event for a plugin.
     *
     * @param string $identifier The plugin identifier
     * @param PluginEvents $event The event to process
     */
    /**
     * @return bool True when processEvents ran without isolating a failure
     */
    public static function process(string $identifier, PluginEvents $event): bool
    {
        $logger = App::getInstance(true)->getLogger();
        try {
            $processor = self::getEventProcessor($identifier);
            if ($processor === null) {
                $logger->warning('No valid event processor found for plugin: ' . $identifier);

                return false;
            }

            PluginIsolation::run($identifier, 'processEvents', static function () use ($processor, $event) {
                $processor->processEvents($event);
            });

            return !PluginIsolation::isQuarantined($identifier);
        } catch (\Throwable $e) {
            $logger->error('Failed to process plugin event', false);
            PluginIsolation::fail($identifier, 'processEvents', $e);

            return false;
        }
    }

    /**
     * Get mixin for a specific plugin.
     *
     * @param string $identifier The plugin identifier
     * @param string $mixinId The mixin identifier
     *
     * @return object|null The mixin instance or null if not found
     */
    public static function getMixin(string $identifier, string $mixinId): ?object
    {
        $cacheKey = "{$identifier}:{$mixinId}";

        // Return cached result if available
        if (isset(self::$mixinCache[$cacheKey])) {
            return self::$mixinCache[$cacheKey];
        }

        $logger = App::getInstance(true)->getLogger();
        try {
            $mixin = MixinManager::getMixin($identifier, $mixinId);

            if ($mixin === null) {
                $logger->warning("Mixin '{$mixinId}' not found for plugin: {$identifier}");

                return null;
            }

            // Cache the result
            self::$mixinCache[$cacheKey] = $mixin;

            return $mixin;
        } catch (\Throwable $e) {
            $logger->error("Failed to get mixin '{$mixinId}' for plugin '{$identifier}': " . $e->getMessage());

            return null;
        }
    }

    /**
     * Get all mixins for a plugin.
     *
     * @param string $identifier The plugin identifier
     *
     * @return array The mixins associated with the plugin
     */
    public static function getMixins(string $identifier): array
    {
        try {
            return MixinManager::getMixinsForPlugin($identifier);
        } catch (\Throwable $e) {
            $logger = App::getInstance(true)->getLogger();
            $logger->error("Failed to get mixins for plugin '{$identifier}': " . $e->getMessage());

            return [];
        }
    }

    /**
     * Check if a plugin has a specific mixin.
     *
     * @param string $identifier The plugin identifier
     * @param string $mixinId The mixin identifier
     *
     * @return bool True if the plugin has the mixin, false otherwise
     */
    public static function hasMixin(string $identifier, string $mixinId): bool
    {
        try {
            return MixinManager::pluginHasMixin($identifier, $mixinId);
        } catch (\Throwable $e) {
            $logger = App::getInstance(true)->getLogger();
            $logger->error("Failed to check if plugin '{$identifier}' has mixin '{$mixinId}': " . $e->getMessage());

            return false;
        }
    }

    /**
     * Resolve the AppPlugin entry class name for an addon without instantiating it.
     */
    public static function resolveEntryClass(string $identifier): ?string
    {
        $config = PluginHelper::getPluginConfig($identifier);
        $eventClass = null;
        if (!empty($config['plugin']['name']) && is_string($config['plugin']['name'])) {
            $eventClass = "App\\Addons\\{$identifier}\\{$config['plugin']['name']}";
            if (!class_exists($eventClass)) {
                $eventClass = null;
            }
        }
        if ($eventClass === null) {
            $eventClass = self::discoverAppPluginClassInAddonRoot($identifier);
        }
        if ($eventClass === null || !class_exists($eventClass) || !is_subclass_of($eventClass, AppPlugin::class)) {
            return null;
        }

        return $eventClass;
    }

    /**
     * When plugin.name in conf.yml does not match the AppPlugin entry class (for example
     * after a copy-paste between similar addons), locate the single AppPlugin implementation
     * shipped at the root of the addon directory.
     */
    private static function discoverAppPluginClassInAddonRoot(string $identifier): ?string
    {
        $dir = PluginHelper::getPluginsDir() . '/' . $identifier;
        if (!is_dir($dir)) {
            return null;
        }

        $candidates = [];
        foreach (glob($dir . '/*.php') ?: [] as $file) {
            $lint = PluginIsolation::lintFile($file);
            if ($lint !== null) {
                PluginIsolation::fail($identifier, 'lint', $lint, $file);
                continue;
            }
            $basename = basename($file, '.php');
            $class = "App\\Addons\\{$identifier}\\{$basename}";
            try {
                if (class_exists($class) && is_subclass_of($class, AppPlugin::class)) {
                    $candidates[] = $class;
                }
            } catch (\Throwable $e) {
                PluginIsolation::fail($identifier, 'autoload', $e, $file);
            }
        }

        if (count($candidates) === 1) {
            return $candidates[0];
        }

        if (count($candidates) > 1) {
            App::getInstance(true)->getLogger()->warning(
                'Multiple AppPlugin classes in addon root for ' . $identifier
                . '; set plugin.name in conf.yml to the correct entry class name.'
            );
        }

        return null;
    }
}
