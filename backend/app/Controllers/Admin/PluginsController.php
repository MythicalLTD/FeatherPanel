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

namespace App\Controllers\Admin;

use App\App;
use App\Chat\Activity;
use App\Helpers\DemoGuard;
use App\Helpers\ApiResponse;
use App\Plugins\PluginState;
use App\Chat\InstalledPlugin;
use App\Plugins\PluginConfig;
use App\Plugins\PluginHealth;
use OpenApi\Attributes as OA;
use App\Helpers\PanelAssetUrl;
use App\Config\ConfigInterface;
use App\Helpers\SafeUrlFetcher;
use App\Plugins\PluginSettings;
use App\Plugins\PluginIsolation;
use App\Plugins\PluginMigrations;
use App\Plugins\PluginPermissions;
use App\Helpers\AddonPackageHelper;
use App\Plugins\PluginDependencies;
use App\CloudFlare\CloudFlareRealIP;
use App\Plugins\PluginSettingCrypto;
use App\Plugins\PluginSettingsSchema;
use App\Plugins\PluginFrontendScanner;
use App\Plugins\PluginRequiredConfigs;
use App\Plugins\PluginFrontendVisibility;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use App\Plugins\Events\Events\PluginsSettingsEvent;

#[OA\Schema(
    schema: 'PluginInfo',
    type: 'object',
    properties: [
        new OA\Property(property: 'plugin', type: 'object', properties: [
            new OA\Property(property: 'name', type: 'string', description: 'Plugin name'),
            new OA\Property(property: 'identifier', type: 'string', description: 'Plugin identifier'),
            new OA\Property(property: 'description', type: 'string', description: 'Plugin description'),
            new OA\Property(property: 'version', type: 'string', description: 'Plugin version'),
            new OA\Property(property: 'target', type: 'string', description: 'Target FeatherPanel version'),
            new OA\Property(property: 'author', type: 'array', items: new OA\Items(type: 'string'), description: 'Plugin authors'),
            new OA\Property(property: 'icon', type: 'string', description: 'Plugin icon URL'),
            new OA\Property(property: 'flags', type: 'array', items: new OA\Items(type: 'string'), description: 'Plugin flags'),
            new OA\Property(property: 'dependencies', type: 'array', items: new OA\Items(type: 'string'), description: 'Plugin dependencies'),
            new OA\Property(property: 'requiredConfigs', type: 'array', items: new OA\Items(type: 'string'), description: 'Required configuration keys'),
            new OA\Property(property: 'loaded', type: 'boolean', description: 'Whether plugin is loaded in memory'),
            new OA\Property(property: 'unmetDependencies', type: 'array', items: new OA\Items(type: 'string'), description: 'List of unmet dependencies'),
            new OA\Property(property: 'missingConfigs', type: 'array', items: new OA\Items(type: 'string'), description: 'List of missing required configurations'),
            new OA\Property(property: 'configured', type: 'boolean', description: 'False when required settings are missing or empty. The plugin stays loaded.'),
        ]),
        new OA\Property(property: 'configSchema', type: 'array', items: new OA\Items(type: 'object'), description: 'Plugin configuration schema'),
    ]
)]
#[OA\Schema(
    schema: 'PluginSettingUpdate',
    type: 'object',
    required: ['key', 'value'],
    properties: [
        new OA\Property(property: 'key', type: 'string', description: 'Setting key', minLength: 1),
        new OA\Property(property: 'value', type: 'string', description: 'Setting value', minLength: 1),
    ]
)]
#[OA\Schema(
    schema: 'PluginSettingRemove',
    type: 'object',
    required: ['key'],
    properties: [
        new OA\Property(property: 'key', type: 'string', description: 'Setting key to remove', minLength: 1),
    ]
)]
#[OA\Schema(
    schema: 'UrlInstall',
    type: 'object',
    required: ['url'],
    properties: [
        new OA\Property(property: 'url', type: 'string', description: 'URL to download addon from', format: 'uri'),
    ]
)]
class PluginsController
{
    #[OA\Get(
        path: '/api/admin/plugins',
        summary: 'Get all installed plugins',
        description: 'Retrieve a list of all installed plugins with their configuration, status, dependencies, and missing configurations.',
        tags: ['Admin - Plugins'],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Plugins retrieved successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'plugins', type: 'object', additionalProperties: new OA\AdditionalProperties(ref: '#/components/schemas/PluginInfo')),
                    ]
                )
            ),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden - Insufficient permissions'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to fetch plugins'),
        ]
    )]
    public function index(Request $request): Response
    {
        try {
            global $pluginManager;
            $loaded = $pluginManager->getLoadedMemoryPlugins();
            $allInstalled = method_exists($pluginManager, 'getPluginsWithoutLoader')
                ? $pluginManager->getPluginsWithoutLoader()
                : $loaded;

            if (!DemoGuard::isDemo()) {
                try {
                    PluginMigrations::runAllPending($allInstalled);
                } catch (\Throwable $e) {
                    App::getInstance(true)->getLogger()->warning('Failed to auto-run pending plugin migrations: ' . $e->getMessage());
                }
            }

            $pendingByPlugin = [];
            try {
                $pendingByPlugin = PluginMigrations::pendingByPlugin($allInstalled);
            } catch (\Throwable $e) {
                App::getInstance(true)->getLogger()->warning('Failed to list pending plugin migrations: ' . $e->getMessage());
            }

            $pluginsList = [];
            foreach ($allInstalled as $identifier) {
                // Read config even if not loaded
                $info = PluginConfig::getConfig($identifier);
                if (empty($info) || !isset($info['plugin'])) {
                    // Skip completely invalid directory entries
                    continue;
                }

                // Get enhanced config schema if available
                $configSchema = PluginConfig::getPluginRequiredAdminConfig($identifier);

                // Augment plugin info for frontend consumption
                $info = $this->addRuntimeStatus($identifier, $info, $loaded, $pendingByPlugin[$identifier] ?? []);
                $info['configSchema'] = $configSchema;
                if (isset($info['plugin']['icon']) && is_string($info['plugin']['icon'])) {
                    $rewritten = PanelAssetUrl::rewriteCloudStorageIcon($info['plugin']['icon']);
                    if ($rewritten !== null) {
                        $info['plugin']['icon'] = $rewritten;
                    }
                }
                $pluginsList[$identifier] = $info;
            }

            return ApiResponse::success([
                'plugins' => $pluginsList,
                'safeMode' => PluginIsolation::isSafeMode(),
            ], 'Successfully fetched plugins overview', 200);
        } catch (\Exception $e) {
            return ApiResponse::error('Failed to fetch plugins statistics: ' . $e->getMessage(), 'INTERNAL_SERVER_ERROR', 500);
        }
    }

    #[OA\Get(
        path: '/api/admin/plugins/{identifier}/config',
        summary: 'Get plugin configuration',
        description: 'Retrieve detailed configuration information for a specific plugin including settings and configuration schema.',
        tags: ['Admin - Plugins'],
        parameters: [
            new OA\Parameter(
                name: 'identifier',
                in: 'path',
                description: 'Plugin identifier',
                required: true,
                schema: new OA\Schema(type: 'string')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Plugin configuration retrieved successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'config', ref: '#/components/schemas/PluginInfo'),
                        new OA\Property(property: 'plugin', ref: '#/components/schemas/PluginInfo'),
                        new OA\Property(property: 'settings', type: 'object', additionalProperties: new OA\AdditionalProperties(type: 'string'), description: 'Plugin settings key-value pairs'),
                        new OA\Property(property: 'configSchema', type: 'array', items: new OA\Items(type: 'object'), description: 'Plugin configuration schema'),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Invalid plugin identifier'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden - Insufficient permissions'),
            new OA\Response(response: 404, description: 'Plugin not found'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to fetch plugin configuration'),
        ]
    )]
    public function getConfig(Request $request, string $identifier): Response
    {
        try {
            // Check if plugin exists by trying to load its config
            $info = PluginConfig::getConfig($identifier);
            if (empty($info) || !isset($info['plugin'])) {
                return ApiResponse::error('Plugin not found', 'PLUGIN_NOT_FOUND', 404, [
                    'identifier' => $identifier,
                ]);
            }

            // Save conf.yml defaults for settings that were never stored (plugins installed before defaults were applied).
            try {
                PluginSettings::applyDefaults($identifier, PluginConfig::getPluginRequiredAdminConfig($identifier));
            } catch (\Throwable $e) {
                App::getInstance(true)->getLogger()->warning(
                    'Failed to apply default settings for plugin ' . $identifier . ': ' . $e->getMessage()
                );
            }

            global $pluginManager;
            $info = $this->addRuntimeStatus($identifier, $info, $pluginManager->getLoadedMemoryPlugins());

            $settingsList = PluginSettingCrypto::maskSettings($identifier, PluginSettings::getSettingValues($identifier));

            // Get enhanced config schema if available
            $configSchema = PluginConfig::getPluginRequiredAdminConfig($identifier);

            // Get spell restrictions for server sidebar filtering
            $allowedOnlyOnSpells = PluginSettings::getSetting($identifier, 'plugin-sidebar-server-allowedOnlyOnSpells');
            $allowedSpellIds = [];
            if ($allowedOnlyOnSpells) {
                $decoded = json_decode($allowedOnlyOnSpells, true);
                if (is_array($decoded)) {
                    $allowedSpellIds = array_map('intval', $decoded);
                }
            }

            return ApiResponse::success([
                'config' => $info,
                'plugin' => $info,
                'settings' => $settingsList,
                'configSchema' => $configSchema,
                'allowedOnlyOnSpells' => $allowedSpellIds,
            ], 'Plugin config fetched successfully', 200);
        } catch (\Exception $e) {
            return ApiResponse::error('Failed to fetch plugin config: ' . $e->getMessage(), 'INTERNAL_SERVER_ERROR', 500);
        }
    }

    #[OA\Get(
        path: '/api/admin/plugins/{identifier}/visibility',
        summary: 'Get plugin frontend visibility controls',
        description: 'List widgets, sidebar routes, public pages, and UI-pack entries that admins can hide for a plugin.',
        tags: ['Admin - Plugins'],
        parameters: [
            new OA\Parameter(
                name: 'identifier',
                in: 'path',
                description: 'Plugin identifier',
                required: true,
                schema: new OA\Schema(type: 'string')
            ),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Plugin visibility controls retrieved successfully'),
            new OA\Response(response: 404, description: 'Plugin not found'),
        ]
    )]
    public function getVisibility(Request $request, string $identifier): Response
    {
        try {
            $info = PluginConfig::getConfig($identifier);
            if (empty($info) || !isset($info['plugin'])) {
                return ApiResponse::error('Plugin not found', 'PLUGIN_NOT_FOUND', 404);
            }

            $settings = PluginSettings::getSettings($identifier);
            $settingsList = [];
            foreach ($settings as $setting) {
                $settingsList[$setting['key']] = $setting['value'];
            }

            return ApiResponse::success([
                'visibility' => $this->buildVisibilityPayload($identifier, $settingsList),
            ], 'Plugin visibility controls fetched successfully', 200);
        } catch (\Exception $e) {
            return ApiResponse::error('Failed to fetch plugin visibility controls: ' . $e->getMessage(), 'INTERNAL_SERVER_ERROR', 500);
        }
    }

    #[OA\Post(
        path: '/api/admin/plugins/{identifier}/settings/set',
        summary: 'Set plugin setting',
        description: 'Set a specific setting value for a plugin. Logs the activity and emits events for tracking.',
        tags: ['Admin - Plugins'],
        parameters: [
            new OA\Parameter(
                name: 'identifier',
                in: 'path',
                description: 'Plugin identifier',
                required: true,
                schema: new OA\Schema(type: 'string')
            ),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/PluginSettingUpdate')
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'Plugin setting updated successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'identifier', type: 'string', description: 'Plugin identifier'),
                        new OA\Property(property: 'key', type: 'string', description: 'Setting key'),
                        new OA\Property(property: 'value', type: 'string', description: 'Setting value'),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Invalid JSON, missing key/value, invalid plugin identifier, or a value that fails the conf.yml required/validation rules (PLUGIN_SETTING_INVALID)'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden - Insufficient permissions'),
            new OA\Response(response: 404, description: 'Plugin not found'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to update setting'),
        ]
    )]
    public function setSettings(Request $request, string $identifier): Response
    {
        try {
            // Check if plugin exists by trying to load its config
            $info = PluginConfig::getConfig($identifier);
            if (empty($info) || !isset($info['plugin'])) {
                return ApiResponse::error('Plugin not found', 'PLUGIN_NOT_FOUND', 404);
            }

            $data = json_decode($request->getContent(), true);
            if (json_last_error() !== JSON_ERROR_NONE || !is_array($data)) {
                return ApiResponse::error('Invalid JSON in request body', 'INVALID_JSON', 400);
            }

            if (!isset($data['key']) || !is_string($data['key']) || $data['key'] === '') {
                return ApiResponse::error('Missing key parameter', 'MISSING_KEY', 400);
            }

            // '' and '0' are valid values (cleared field, numeric zero); only a missing value is an error.
            if (!array_key_exists('value', $data) || !is_scalar($data['value'])) {
                return ApiResponse::error('Missing value parameter', 'MISSING_VALUE', 400);
            }

            $key = $data['key'];
            $value = is_bool($data['value']) ? ($data['value'] ? 'true' : 'false') : (string) $data['value'];

            $field = PluginSettingsSchema::field(PluginConfig::getPluginRequiredAdminConfig($identifier), $key);
            if ($value === PluginSettingCrypto::MASK && $field !== null && PluginSettingCrypto::isSensitiveType($field['type'] ?? null)) {
                return ApiResponse::success([
                    'identifier' => $identifier,
                    'key' => $key,
                    'value' => PluginSettingCrypto::MASK,
                ], 'Setting unchanged', 200);
            }

            // Enforce `required` and `validation` from the conf.yml `config:` block for declared settings.
            if ($field !== null) {
                $errors = PluginSettingsSchema::validateValue($field, $value);
                if ($errors !== []) {
                    return ApiResponse::error(implode(' ', $errors), 'PLUGIN_SETTING_INVALID', 400, [
                        'key' => $key,
                        'errors' => $errors,
                    ]);
                }
            }

            try {
                PluginSettings::setSettings($identifier, $key, ['value' => $value]);
            } catch (\Throwable $e) {
                return ApiResponse::error('Could not store this setting', 'PLUGIN_SETTING_INVALID', 400);
            }

            // Log activity
            $admin = $request->attributes->get('user');
            Activity::createActivity([
                'user_uuid' => $admin['uuid'] ?? null,
                'name' => 'plugin_setting_update',
                'context' => "Updated setting $key for plugin $identifier",
                'ip_address' => CloudFlareRealIP::getRealIP(),
            ]);

            // Emit event if event manager is available
            global $eventManager;

            if (isset($eventManager) && $eventManager !== null) {
                $eventManager->emit(PluginsSettingsEvent::onPluginSettingUpdate(), [
                    'identifier' => $identifier,
                    'key' => $key,
                    'value' => $value,
                ]);
            }

            $responseValue = PluginSettingCrypto::isSensitiveType(PluginSettingCrypto::fieldType($identifier, $key))
                ? PluginSettingCrypto::MASK
                : $value;

            return ApiResponse::success([
                'identifier' => $identifier,
                'key' => $key,
                'value' => $responseValue,
            ], 'Setting updated successfully', 200);
        } catch (\Exception $e) {
            return ApiResponse::error('Failed to update setting: ' . $e->getMessage(), 'SETTING_UPDATE_FAILED', 500);
        }
    }

    #[OA\Post(
        path: '/api/admin/plugins/{identifier}/settings/remove',
        summary: 'Remove plugin setting',
        description: 'Remove a specific setting from a plugin. Logs the activity and emits events for tracking.',
        tags: ['Admin - Plugins'],
        parameters: [
            new OA\Parameter(
                name: 'identifier',
                in: 'path',
                description: 'Plugin identifier',
                required: true,
                schema: new OA\Schema(type: 'string')
            ),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/PluginSettingRemove')
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'Plugin setting removed successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'identifier', type: 'string', description: 'Plugin identifier'),
                        new OA\Property(property: 'key', type: 'string', description: 'Removed setting key'),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Invalid JSON, missing key, or invalid plugin identifier'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden - Insufficient permissions'),
            new OA\Response(response: 404, description: 'Plugin not found'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to remove setting'),
        ]
    )]
    public function removeSettings(Request $request, string $identifier): Response
    {
        try {
            // Check if plugin exists by trying to load its config
            $info = PluginConfig::getConfig($identifier);
            if (empty($info) || !isset($info['plugin'])) {
                return ApiResponse::error('Plugin not found', 'PLUGIN_NOT_FOUND', 404);
            }

            $data = json_decode($request->getContent(), true);
            if (json_last_error() !== JSON_ERROR_NONE || !is_array($data)) {
                return ApiResponse::error('Invalid JSON in request body', 'INVALID_JSON', 400);
            }

            if (!isset($data['key']) || empty($data['key'])) {
                return ApiResponse::error('Missing key parameter', 'MISSING_KEY', 400);
            }

            $key = $data['key'];

            // Log activity
            $admin = $request->attributes->get('user');
            Activity::createActivity([
                'user_uuid' => $admin['uuid'] ?? null,
                'name' => 'plugin_setting_delete',
                'context' => "Removed setting $key from plugin $identifier",
                'ip_address' => CloudFlareRealIP::getRealIP(),
            ]);

            // Emit event if event manager is available
            global $eventManager;

            if (isset($eventManager) && $eventManager !== null) {
                $eventManager->emit(PluginsSettingsEvent::onPluginSettingDelete(), [
                    'identifier' => $identifier,
                    'key' => $key,
                ]);
            }

            PluginSettings::deleteSettings($identifier, $key);

            return ApiResponse::success([
                'identifier' => $identifier,
                'key' => $key,
            ], 'Setting removed successfully', 200);
        } catch (\Exception $e) {
            return ApiResponse::error('Failed to remove setting: ' . $e->getMessage(), 'SETTING_REMOVE_FAILED', 500);
        }
    }

    #[OA\Post(
        path: '/api/admin/plugins/{identifier}/spell-restrictions',
        summary: 'Set plugin spell restrictions for server sidebar',
        description: 'Configure which server spells (server types) a plugin\'s sidebar items should be shown on. If empty, plugin shows on all server types. If set, plugin only shows on specified spell IDs.',
        tags: ['Admin - Plugins'],
        parameters: [
            new OA\Parameter(
                name: 'identifier',
                in: 'path',
                description: 'Plugin identifier',
                required: true,
                schema: new OA\Schema(type: 'string')
            ),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'allowedOnlyOnSpells', type: 'array', items: new OA\Items(type: 'integer'), description: 'Array of spell IDs where this plugin should be shown. Empty array means show on all spells.'),
                ]
            )
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'Spell restrictions updated successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'identifier', type: 'string', description: 'Plugin identifier'),
                        new OA\Property(property: 'allowedOnlyOnSpells', type: 'array', items: new OA\Items(type: 'integer'), description: 'Updated spell IDs'),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Invalid JSON or invalid plugin identifier'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden - Insufficient permissions'),
            new OA\Response(response: 404, description: 'Plugin not found'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to update spell restrictions'),
        ]
    )]
    public function setSpellRestrictions(Request $request, string $identifier): Response
    {
        try {
            // Check if plugin exists by trying to load its config
            $info = PluginConfig::getConfig($identifier);
            if (empty($info) || !isset($info['plugin'])) {
                return ApiResponse::error('Plugin not found', 'PLUGIN_NOT_FOUND', 404);
            }

            $data = json_decode($request->getContent(), true);
            if (json_last_error() !== JSON_ERROR_NONE || !is_array($data)) {
                return ApiResponse::error('Invalid JSON in request body', 'INVALID_JSON', 400);
            }

            $allowedOnlyOnSpells = $data['allowedOnlyOnSpells'] ?? [];
            if (!is_array($allowedOnlyOnSpells)) {
                return ApiResponse::error('allowedOnlyOnSpells must be an array', 'INVALID_ARRAY', 400);
            }

            // Validate all values are integers
            $validatedSpellIds = [];
            foreach ($allowedOnlyOnSpells as $spellId) {
                $spellIdInt = filter_var($spellId, FILTER_VALIDATE_INT);
                if ($spellIdInt === false || $spellIdInt <= 0) {
                    return ApiResponse::error('All spell IDs must be positive integers', 'INVALID_SPELL_ID', 400);
                }
                $validatedSpellIds[] = $spellIdInt;
            }

            // Save as JSON string
            PluginSettings::setSettings($identifier, 'plugin-sidebar-server-allowedOnlyOnSpells', [
                'value' => json_encode($validatedSpellIds),
            ]);

            // Log activity
            $admin = $request->attributes->get('user');
            Activity::createActivity([
                'user_uuid' => $admin['uuid'] ?? null,
                'name' => 'plugin_spell_restrictions_update',
                'context' => "Updated spell restrictions for plugin $identifier",
                'ip_address' => CloudFlareRealIP::getRealIP(),
            ]);

            return ApiResponse::success([
                'identifier' => $identifier,
                'allowedOnlyOnSpells' => $validatedSpellIds,
            ], 'Spell restrictions updated successfully', 200);
        } catch (\Exception $e) {
            return ApiResponse::error('Failed to update spell restrictions: ' . $e->getMessage(), 'SPELL_RESTRICTIONS_UPDATE_FAILED', 500);
        }
    }

    #[OA\Post(
        path: '/api/admin/plugins/{identifier}/uninstall',
        summary: 'Uninstall addon',
        description: 'Completely remove an addon from the system including its files, public assets, and database migrations. Calls the plugin uninstall hook if available.',
        tags: ['Admin - Plugins'],
        parameters: [
            new OA\Parameter(
                name: 'identifier',
                in: 'path',
                description: 'Addon identifier to uninstall',
                required: true,
                schema: new OA\Schema(type: 'string')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Addon uninstalled successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'message', type: 'string', description: 'Success message'),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Invalid addon identifier'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden - Insufficient permissions'),
            new OA\Response(response: 404, description: 'Addon not found'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to uninstall addon'),
        ]
    )]
    public function uninstall(Request $request, string $identifier): Response
    {
        if (($demoDeny = DemoGuard::denyIfDemo()) !== null) {
            return $demoDeny;
        }

        if (!preg_match('/^[a-zA-Z0-9_\-]+$/', $identifier)) {
            return ApiResponse::error('Invalid addon identifier', 'INVALID_IDENTIFIER', 400);
        }

        try {
            if (!defined('APP_ADDONS_DIR')) {
                define('APP_ADDONS_DIR', dirname(__DIR__, 3) . '/storage/addons');
            }
            $pluginDir = APP_ADDONS_DIR . '/' . $identifier;
            if (!file_exists($pluginDir)) {
                return ApiResponse::error('Addon not found', 'ADDON_NOT_FOUND', 404);
            }

            $payload = json_decode($request->getContent() ?: '{}', true);
            $cleanupRequested = is_array($payload) && filter_var($payload['cleanup'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $cleanupResult = null;
            if ($cleanupRequested) {
                $cleanupResult = PluginMigrations::cleanup($identifier);
            }

            $phpFiles = glob($pluginDir . '/*.php') ?: [];
            if (!empty($phpFiles)) {
                try {
                    require_once $phpFiles[0];
                    $className = basename($phpFiles[0], '.php');
                    $namespace = 'App\\Addons\\' . $identifier;
                    $full = $namespace . '\\' . $className;
                    if (class_exists($full) && method_exists($full, 'pluginUninstall')) {
                        $full::pluginUninstall();
                    }
                } catch (\Throwable $e) {
                    // Log the error but continue with uninstallation
                    App::getInstance(true)->getLogger()->error('Plugin uninstall hook failed for ' . $identifier . ': ' . $e->getMessage());
                }
            }

            @exec('rm -rf ' . escapeshellarg($pluginDir));

            // Remove exposed public assets link/dir at public/addons/{identifier}
            $publicAddonsBase = dirname(__DIR__, 3) . '/public/addons';
            $linkPath = $publicAddonsBase . '/' . $identifier;
            @exec('rm -rf ' . escapeshellarg($linkPath));

            // Remove exposed public components link/dir at public/components/{identifier}
            $publicComponentsBase = dirname(__DIR__, 3) . '/public/components';
            $linkPath = $publicComponentsBase . '/' . $identifier;
            @exec('rm -rf ' . escapeshellarg($linkPath));

            // Track uninstallation in database
            try {
                InstalledPlugin::markAsUninstalled($identifier);
            } catch (\Exception $e) {
                // Log but don't fail uninstallation
                App::getInstance(true)->getLogger()->warning('Failed to track plugin uninstallation: ' . $e->getMessage());
            }

            PluginState::resetCache();
            PluginPermissions::resetCache();

            return ApiResponse::success([
                'cleanup' => $cleanupResult,
            ], 'Addon uninstalled successfully', 200);
        } catch (\Exception $e) {
            return ApiResponse::error('Failed to uninstall addon: ' . $e->getMessage(), 'INTERNAL_SERVER_ERROR', 500);
        }
    }

    public function export(Request $request, string $identifier): Response
    {
        if (!preg_match('/^[a-zA-Z0-9_\-]+$/', $identifier)) {
            return ApiResponse::error('Invalid addon identifier', 'INVALID_IDENTIFIER', 400);
        }

        try {
            // Restrict export to developer mode only.
            $config = App::getInstance(true)->getConfig();
            if ($config->getSetting(ConfigInterface::APP_DEVELOPER_MODE, 'false') === 'false') {
                return ApiResponse::error(
                    'Plugin export is only available in developer mode.',
                    'DEVELOPER_MODE_REQUIRED',
                    403
                );
            }

            if (!defined('APP_ADDONS_DIR')) {
                define('APP_ADDONS_DIR', dirname(__DIR__, 3) . '/storage/addons');
            }
            $pluginDir = APP_ADDONS_DIR . '/' . $identifier;
            if (!file_exists($pluginDir)) {
                return ApiResponse::error('Addon not found', 'ADDON_NOT_FOUND', 404);
            }

            $tempDir = sys_get_temp_dir() . '/' . uniqid('featherpanel_', true);
            @mkdir($tempDir, 0755, true);
            $exportFile = $tempDir . '/' . $identifier . '.fpa';
            $pwd = CloudPluginsController::PASSWORD;

            $exclusions = $this->parseFeatherExportIgnore($pluginDir);
            $exclusions[] = '.featherexport';

            $zipCmd = sprintf(
                'cd %s && zip -r -P %s %s *',
                escapeshellarg($pluginDir),
                escapeshellarg($pwd),
                escapeshellarg($exportFile)
            );

            if (!empty($exclusions)) {
                $exclusionArgs = [];
                foreach ($exclusions as $pattern) {
                    $exclusionArgs[] = escapeshellarg($pattern);
                }
                if (!empty($exclusionArgs)) {
                    $zipCmd = sprintf(
                        'cd %s && zip -r -P %s %s * -x %s',
                        escapeshellarg($pluginDir),
                        escapeshellarg($pwd),
                        escapeshellarg($exportFile),
                        implode(' -x ', $exclusionArgs)
                    );
                }
            }

            exec($zipCmd, $out, $code);
            if ($code !== 0 || !file_exists($exportFile)) {
                @exec('rm -rf ' . escapeshellarg($tempDir));

                return ApiResponse::error('Failed to create export file', 'ADDON_EXPORT_FAILED', 500);
            }

            $content = file_get_contents($exportFile);
            @exec('rm -rf ' . escapeshellarg($tempDir));
            if ($content === false) {
                return ApiResponse::error('Failed to read export file', 'ADDON_EXPORT_READ_FAILED', 500);
            }

            return new Response(
                $content,
                200,
                [
                    'Content-Type' => 'application/zip',
                    'Content-Disposition' => 'attachment; filename="' . $identifier . '.fpa"',
                ]
            );
        } catch (\Exception $e) {
            return ApiResponse::error('Failed to export addon: ' . $e->getMessage(), 'INTERNAL_SERVER_ERROR', 500);
        }
    }

    #[OA\Post(
        path: '/api/admin/plugins/upload/install',
        summary: 'Install addon from uploaded file',
        description: 'Upload and install an addon from a .fpa file. Extracts the password-protected archive and installs the addon.',
        tags: ['Admin - Plugins'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType(
                mediaType: 'multipart/form-data',
                schema: new OA\Schema(
                    required: ['file'],
                    properties: [
                        new OA\Property(property: 'file', type: 'string', format: 'binary', description: 'Addon .fpa file to upload'),
                    ]
                )
            )
        ),
        responses: [
            new OA\Response(
                response: 201,
                description: 'Addon installed successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'identifier', type: 'string', description: 'Installed addon identifier'),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - No file uploaded, file upload error, or invalid file type'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden - Insufficient permissions'),
            new OA\Response(response: 409, description: 'Conflict - Addon already installed'),
            new OA\Response(response: 422, description: 'Unprocessable Entity - Failed to extract addon package or migrations failed'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to install addon'),
        ]
    )]
    public function uploadInstall(Request $request): Response
    {
        if (($demoDeny = DemoGuard::denyIfDemo()) !== null) {
            return $demoDeny;
        }

        try {
            $files = $request->files->all();
            if (empty($files) || !isset($files['file'])) {
                return ApiResponse::error('No file uploaded', 'NO_FILE_UPLOADED', 400);
            }

            $file = $files['file'];
            if ($file->getError() !== UPLOAD_ERR_OK) {
                return ApiResponse::error('File upload error', 'FILE_UPLOAD_ERROR', 400);
            }

            $originalName = (string) $file->getClientOriginalName();
            if (!preg_match('/\.fpa$/i', $originalName)) {
                return ApiResponse::error('Invalid file type, expected .fpa', 'INVALID_FILE_TYPE', 400);
            }

            if (!defined('APP_ADDONS_DIR')) {
                define('APP_ADDONS_DIR', dirname(__DIR__, 3) . '/storage/addons');
            }
            if (!is_dir(APP_ADDONS_DIR) && !@mkdir(APP_ADDONS_DIR, 0755, true)) {
                return ApiResponse::error('Failed to prepare addons directory', 'ADDONS_DIR_CREATE_FAILED', 500);
            }

            // Move to a temp file
            $tempFile = sys_get_temp_dir() . '/' . uniqid('featherpanel_', true) . '.fpa';
            $file->move(dirname($tempFile), basename($tempFile));

            // Extract (ZipArchive: AES marketplace packages + legacy ZipCrypto)
            $tempDir = sys_get_temp_dir() . '/' . uniqid('featherpanel_', true);
            $extracted = AddonPackageHelper::extract($tempFile, $tempDir, CloudPluginsController::PASSWORD);
            @unlink($tempFile);
            if (!$extracted) {
                @exec('rm -rf ' . escapeshellarg($tempDir));

                return ApiResponse::error('Failed to extract addon package', 'ADDON_EXTRACT_FAILED', 422);
            }

            return CloudPluginsController::getInstance()->performAddonInstall($tempDir, null);
        } catch (\Exception $e) {
            return ApiResponse::error('Failed to upload install addon: ' . $e->getMessage(), 'INTERNAL_SERVER_ERROR', 500);
        }
    }

    #[OA\Post(
        path: '/api/admin/plugins/upload/install-url',
        summary: 'Install addon from URL',
        description: 'Download and install an addon from a remote URL. Downloads the file and extracts the password-protected archive.',
        tags: ['Admin - Plugins'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/UrlInstall')
        ),
        responses: [
            new OA\Response(
                response: 201,
                description: 'Addon installed successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'identifier', type: 'string', description: 'Installed addon identifier'),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Invalid URL format'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden - Insufficient permissions'),
            new OA\Response(response: 409, description: 'Conflict - Addon already installed'),
            new OA\Response(response: 422, description: 'Unprocessable Entity - Failed to extract addon package or migrations failed'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to install addon or download file from URL'),
        ]
    )]
    public function uploadInstallFromUrl(Request $request): Response
    {
        if (($demoDeny = DemoGuard::denyIfDemo()) !== null) {
            return $demoDeny;
        }

        try {
            $body = json_decode($request->getContent(), true);
            $url = $body['url'] ?? null;
            if (!$url || !is_string($url) || !preg_match('/^https?:\/\//i', $url)) {
                return ApiResponse::error('Invalid URL', 'INVALID_URL', 400);
            }

            if (!defined('APP_ADDONS_DIR')) {
                define('APP_ADDONS_DIR', dirname(__DIR__, 3) . '/storage/addons');
            }
            if (!is_dir(APP_ADDONS_DIR) && !@mkdir(APP_ADDONS_DIR, 0755, true)) {
                return ApiResponse::error('Failed to prepare addons directory', 'ADDONS_DIR_CREATE_FAILED', 500);
            }

            $fileContent = SafeUrlFetcher::fetch($url);
            if ($fileContent === false) {
                return ApiResponse::error('Failed to download file from URL', 'DOWNLOAD_FAILED', 500);
            }
            $tempFile = sys_get_temp_dir() . '/' . uniqid('featherpanel_', true) . '.fpa';
            file_put_contents($tempFile, $fileContent);

            $tempDir = sys_get_temp_dir() . '/' . uniqid('featherpanel_', true);
            $extracted = AddonPackageHelper::extract($tempFile, $tempDir, CloudPluginsController::PASSWORD);
            @unlink($tempFile);
            if (!$extracted) {
                @exec('rm -rf ' . escapeshellarg($tempDir));

                return ApiResponse::error('Failed to extract addon package', 'ADDON_EXTRACT_FAILED', 422);
            }

            return CloudPluginsController::getInstance()->performAddonInstall($tempDir, null);
        } catch (\Exception $e) {
            return ApiResponse::error('Failed to install from URL: ' . $e->getMessage(), 'INTERNAL_SERVER_ERROR', 500);
        }
    }

    #[OA\Post(
        path: '/api/admin/plugins/{identifier}/resync-symlinks',
        summary: 'Resync plugin symlinks',
        description: 'Recreate symlinks for plugin public assets and frontend components without reinstalling the plugin. Useful when symlinks are broken or missing.',
        tags: ['Admin - Plugins'],
        parameters: [
            new OA\Parameter(
                name: 'identifier',
                in: 'path',
                description: 'Plugin identifier to resync symlinks for',
                required: true,
                schema: new OA\Schema(type: 'string')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Symlinks resynced successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'identifier', type: 'string', description: 'Plugin identifier'),
                        new OA\Property(property: 'public_assets', type: 'boolean', description: 'Whether public assets symlink was created'),
                        new OA\Property(property: 'frontend_components', type: 'boolean', description: 'Whether frontend components symlink was created'),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Invalid plugin identifier'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden - Insufficient permissions'),
            new OA\Response(response: 404, description: 'Plugin not found'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to resync symlinks'),
        ]
    )]
    public function resyncSymlinks(Request $request, string $identifier): Response
    {
        if (!preg_match('/^[a-zA-Z0-9_\-]+$/', $identifier)) {
            return ApiResponse::error('Invalid plugin identifier', 'INVALID_IDENTIFIER', 400);
        }

        try {
            if (!defined('APP_ADDONS_DIR')) {
                define('APP_ADDONS_DIR', dirname(__DIR__, 3) . '/storage/addons');
            }

            $pluginDir = APP_ADDONS_DIR . '/' . $identifier;
            if (!file_exists($pluginDir) || !is_dir($pluginDir)) {
                return ApiResponse::error('Plugin not found', 'PLUGIN_NOT_FOUND', 404);
            }

            $publicAssetsCreated = false;
            $frontendComponentsCreated = false;

            // Expose public assets at public/addons/{identifier} using ln -s (fallback to copy)
            $pluginPublic = $pluginDir . '/Public';
            $publicAddonsBase = dirname(__DIR__, 3) . '/public/addons';
            if (is_dir($pluginPublic)) {
                if (!is_dir($publicAddonsBase)) {
                    @mkdir($publicAddonsBase, 0755, true);
                }
                $linkPath = $publicAddonsBase . '/' . $identifier;
                @exec('rm -rf ' . escapeshellarg($linkPath));
                $lnCmd = 'ln -s ' . escapeshellarg($pluginPublic) . ' ' . escapeshellarg($linkPath);
                exec($lnCmd, $lnOut, $lnCode);
                if ($lnCode !== 0) {
                    @mkdir($linkPath, 0755, true);
                    $copyPubCmd = sprintf('cp -r %s/* %s', escapeshellarg($pluginPublic), escapeshellarg($linkPath));
                    exec($copyPubCmd);
                }
                $publicAssetsCreated = true;
            }

            // Expose Frontend/Components at public/components/{identifier} using ln -s (fallback to copy)
            $pluginComponents = $pluginDir . '/Frontend/Components';
            if (is_dir($pluginComponents)) {
                $publicComponentsBase = dirname(__DIR__, 3) . '/public/components';

                // Create /public/components directory if it doesn't exist
                if (!is_dir($publicComponentsBase)) {
                    @mkdir($publicComponentsBase, 0755, true);
                }

                // Create symlink at /public/components/{identifier}
                $linkPath = $publicComponentsBase . '/' . $identifier;
                @exec('rm -rf ' . escapeshellarg($linkPath));
                $lnCmd = 'ln -s ' . escapeshellarg($pluginComponents) . ' ' . escapeshellarg($linkPath);
                exec($lnCmd, $lnOut, $lnCode);

                // Fallback to copy if symlink fails
                if ($lnCode !== 0) {
                    @mkdir($linkPath, 0755, true);
                    $copyCmd = sprintf('cp -r %s/* %s', escapeshellarg($pluginComponents), escapeshellarg($linkPath));
                    exec($copyCmd);
                }
                $frontendComponentsCreated = true;
            }

            App::getInstance(true)->getLogger()->info("Resynced symlinks for plugin: {$identifier}");

            return ApiResponse::success([
                'identifier' => $identifier,
                'public_assets' => $publicAssetsCreated,
                'frontend_components' => $frontendComponentsCreated,
            ], 'Symlinks resynced successfully', 200);
        } catch (\Exception $e) {
            App::getInstance(true)->getLogger()->error('Failed to resync symlinks for ' . $identifier . ': ' . $e->getMessage());

            return ApiResponse::error('Failed to resync symlinks: ' . $e->getMessage(), 'INTERNAL_SERVER_ERROR', 500);
        }
    }

    public function setEnabled(Request $request, string $identifier): Response
    {
        if (($demoDeny = DemoGuard::denyIfDemo()) !== null) {
            return $demoDeny;
        }

        if (!preg_match('/^[a-zA-Z0-9_\-]+$/', $identifier)) {
            return ApiResponse::error('Invalid addon identifier', 'INVALID_IDENTIFIER', 400);
        }

        $payload = json_decode($request->getContent() ?: '{}', true);
        if (!is_array($payload) || !array_key_exists('enabled', $payload)) {
            return ApiResponse::error('Missing enabled flag', 'INVALID_PAYLOAD', 400);
        }

        $enabled = $payload['enabled'];
        if (is_string($enabled)) {
            $enabled = in_array(strtolower($enabled), ['1', 'true', 'yes', 'on'], true);
        } elseif (is_int($enabled)) {
            $enabled = $enabled === 1;
        } elseif (!is_bool($enabled)) {
            return ApiResponse::error('Invalid enabled flag', 'INVALID_PAYLOAD', 400);
        }

        $result = PluginState::setEnabled($identifier, (bool) $enabled);
        if (!$result['ok']) {
            $code = str_contains(strtolower($result['message']), 'not found') ? 404 : 400;

            return ApiResponse::error($result['message'], 'PLUGIN_STATE_FAILED', $code);
        }

        PluginPermissions::resetCache();
        $this->logPluginActivity($request, $identifier, $enabled ? 'plugin_enabled' : 'plugin_disabled');

        return ApiResponse::success([
            'identifier' => $identifier,
            'enabled' => $result['enabled'],
        ], $result['message'], 200);
    }

    public function retry(Request $request, string $identifier): Response
    {
        if (($demoDeny = DemoGuard::denyIfDemo()) !== null) {
            return $demoDeny;
        }

        if (!preg_match('/^[a-zA-Z0-9_\-]+$/', $identifier)) {
            return ApiResponse::error('Invalid addon identifier', 'INVALID_IDENTIFIER', 400);
        }

        $info = PluginConfig::getConfig($identifier);
        if (empty($info) || !isset($info['plugin'])) {
            return ApiResponse::error('Plugin not found', 'PLUGIN_NOT_FOUND', 404);
        }

        PluginIsolation::clearFailures($identifier);
        $result = PluginState::setEnabled($identifier, true);
        if (!$result['ok']) {
            $code = str_contains(strtolower($result['message']), 'not found') ? 404 : 400;

            return ApiResponse::error($result['message'], 'PLUGIN_STATE_FAILED', $code);
        }

        PluginPermissions::resetCache();
        $this->logPluginActivity($request, $identifier, 'plugin_retry');

        return ApiResponse::success([
            'identifier' => $identifier,
            'enabled' => true,
            'diagnostics' => PluginHealth::diagnostics($identifier),
        ], 'Plugin is ready to load again', 200);
    }

    public function runMigrations(Request $request, string $identifier): Response
    {
        if (($demoDeny = DemoGuard::denyIfDemo()) !== null) {
            return $demoDeny;
        }

        if (!preg_match('/^[a-zA-Z0-9_\-]+$/', $identifier)) {
            return ApiResponse::error('Invalid addon identifier', 'INVALID_IDENTIFIER', 400);
        }

        $info = PluginConfig::getConfig($identifier);
        if (empty($info) || !isset($info['plugin'])) {
            return ApiResponse::error('Plugin not found', 'PLUGIN_NOT_FOUND', 404);
        }

        $result = PluginMigrations::run($identifier);
        $this->logPluginActivity($request, $identifier, 'plugin_migrations_run', [
            'executed' => $result['executed'],
            'failed' => $result['failed'],
        ]);

        $status = $result['failed'] > 0 ? 207 : 200;

        return ApiResponse::success([
            'identifier' => $identifier,
            'pendingMigrations' => PluginMigrations::pending($identifier),
            'result' => $result,
        ], $result['failed'] > 0 ? 'Some plugin migrations failed' : 'Plugin migrations finished', $status);
    }

    public function runAllMigrations(Request $request): Response
    {
        if (($demoDeny = DemoGuard::denyIfDemo()) !== null) {
            return $demoDeny;
        }

        $result = PluginMigrations::runAllPending();

        return ApiResponse::success($result, 'Pending plugin migrations finished', $result['failed'] > 0 ? 207 : 200);
    }

    public function permissionCatalog(Request $request): Response
    {
        return ApiResponse::success([
            'admin' => PluginPermissions::adminCatalog(),
            'subuser' => PluginPermissions::subuserCatalog(),
        ], 'Plugin permission catalog fetched successfully', 200);
    }

    public function diagnostics(Request $request, string $identifier): Response
    {
        $info = PluginConfig::getConfig($identifier);
        if (empty($info) || !isset($info['plugin'])) {
            return ApiResponse::error('Plugin not found', 'PLUGIN_NOT_FOUND', 404);
        }

        return ApiResponse::success(PluginHealth::diagnostics($identifier), 'Plugin diagnostics fetched successfully', 200);
    }

    public function logs(Request $request, string $identifier): Response
    {
        $info = PluginConfig::getConfig($identifier);
        if (empty($info) || !isset($info['plugin'])) {
            return ApiResponse::error('Plugin not found', 'PLUGIN_NOT_FOUND', 404);
        }

        return ApiResponse::success([
            'lines' => PluginHealth::logTail($identifier),
        ], 'Plugin logs fetched successfully', 200);
    }

    private function addRuntimeStatus(string $identifier, array $info, array $loaded, ?array $pendingMigrations = null): array
    {
        $unmetDependencies = [];
        try {
            $unmetDependencies = PluginDependencies::getUnmetDependencies($info);
        } catch (\Throwable $e) {
            App::getInstance(true)->getLogger()->warning(
                'Failed to check dependencies for plugin ' . $identifier . ': ' . $e->getMessage()
            );
        }

        $missingConfigs = [];
        try {
            $missingConfigs = PluginRequiredConfigs::getMissingConfigs($identifier, $info);
        } catch (\Throwable $e) {
            App::getInstance(true)->getLogger()->warning(
                'Failed to check required configuration for plugin ' . $identifier . ': ' . $e->getMessage()
            );
        }

        $info['plugin']['loaded'] = in_array($identifier, $loaded, true);
        $info['plugin']['unmetDependencies'] = $unmetDependencies;
        $info['plugin']['missingConfigs'] = $missingConfigs;
        // The plugin stays loaded when settings are missing; the admin UI shows it as not configured.
        $info['plugin']['configured'] = $missingConfigs === [];
        $info['plugin']['enabled'] = PluginState::isEnabled($identifier);
        $pendingFiles = $pendingMigrations ?? PluginMigrations::pending($identifier);
        $info['plugin']['pendingMigrations'] = $pendingFiles;
        $info['plugin']['pendingMigrationCount'] = count($pendingFiles);
        $declared = PluginPermissions::fromConfig($identifier, $info);
        $info['plugin']['permissions'] = $declared['admin'];
        $info['plugin']['subuserPermissions'] = $declared['subuser'];
        $info['plugin']['cleanupTables'] = PluginMigrations::declaredTables($identifier);
        try {
            $health = PluginHealth::diagnostics($identifier);
            $info['plugin']['autoDisabled'] = !empty($health['autoDisabled']);
            $info['plugin']['autoDisabledReason'] = (string) ($health['autoDisabledReason'] ?? '');
            $info['plugin']['failureCount'] = (int) ($health['failureCount'] ?? 0);
            $info['plugin']['quarantined'] = !empty($health['quarantined']);
            $info['plugin']['lastError'] = $health['lastError'] ?? null;
        } catch (\Throwable $e) {
            $info['plugin']['autoDisabled'] = false;
            $info['plugin']['autoDisabledReason'] = '';
            $info['plugin']['failureCount'] = 0;
            $info['plugin']['quarantined'] = false;
            $info['plugin']['lastError'] = null;
        }

        return $info;
    }

    /**
     * @param array<string, string> $settings
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function buildVisibilityPayload(string $identifier, array $settings): array
    {
        return [
            'sidebar' => $this->sidebarVisibilityEntries($identifier, $settings),
            'widgets' => $this->widgetVisibilityEntries($identifier, $settings),
            'publicPages' => $this->publicPageVisibilityEntries($identifier, $settings),
            'uiPacks' => $this->uiPackVisibilityEntries($identifier, $settings),
        ];
    }

    /**
     * @param array<string, string> $settings
     *
     * @return list<array<string, mixed>>
     */
    private function sidebarVisibilityEntries(string $identifier, array $settings): array
    {
        $config = PluginFrontendScanner::readJsonFile($identifier, 'Frontend/sidebar.json');
        if ($config === null) {
            return [];
        }

        $entries = [];
        foreach (['server', 'vds', 'webspace', 'client', 'admin'] as $section) {
            if (!isset($config[$section]) || !is_array($config[$section])) {
                continue;
            }

            foreach ($config[$section] as $key => $item) {
                if (!is_array($item)) {
                    continue;
                }

                $id = $section . ':' . (string) $key;
                $entries[] = $this->visibilityEntry(
                    'sidebar',
                    $id,
                    (string) ($item['name'] ?? $item['title'] ?? $key),
                    $settings,
                    [
                        'section' => $section,
                        'path' => (string) $key,
                        'component' => isset($item['component']) ? (string) $item['component'] : null,
                        'redirect' => isset($item['redirect']) ? (string) $item['redirect'] : null,
                    ]
                );
            }
        }

        return $entries;
    }

    /**
     * @param array<string, string> $settings
     *
     * @return list<array<string, mixed>>
     */
    private function widgetVisibilityEntries(string $identifier, array $settings): array
    {
        $config = PluginFrontendScanner::readJsonFile($identifier, 'Frontend/widgets.json');
        if ($config === null) {
            return [];
        }

        $entries = [];
        foreach ($config as $widget) {
            if (!is_array($widget) || !isset($widget['id'])) {
                continue;
            }

            $entries[] = $this->visibilityEntry(
                'widget',
                (string) $widget['id'],
                (string) ($widget['title'] ?? $widget['id']),
                $settings,
                [
                    'page' => isset($widget['page']) ? (string) $widget['page'] : null,
                    'location' => isset($widget['location']) ? (string) $widget['location'] : null,
                    'component' => isset($widget['component']) ? (string) $widget['component'] : null,
                ]
            );
        }

        return $entries;
    }

    /**
     * @param array<string, string> $settings
     *
     * @return list<array<string, mixed>>
     */
    private function publicPageVisibilityEntries(string $identifier, array $settings): array
    {
        $config = PluginFrontendScanner::readJsonFile($identifier, 'Frontend/public.json');
        if ($config === null || !isset($config['pages']) || !is_array($config['pages'])) {
            return [];
        }

        $entries = [];
        foreach ($config['pages'] as $page) {
            if (!is_array($page) || !isset($page['path'])) {
                continue;
            }

            $path = $this->normalizePluginPath((string) $page['path']);
            if ($path === '') {
                continue;
            }

            $entries[] = $this->visibilityEntry(
                'public-page',
                $path,
                (string) ($page['name'] ?? $path),
                $settings,
                [
                    'path' => $path,
                    'component' => isset($page['component']) ? (string) $page['component'] : null,
                ]
            );
        }

        return $entries;
    }

    /**
     * @param array<string, string> $settings
     *
     * @return list<array<string, mixed>>
     */
    private function uiPackVisibilityEntries(string $identifier, array $settings): array
    {
        $config = PluginFrontendScanner::readJsonFile($identifier, 'Frontend/ui.json');
        if ($config === null) {
            return [];
        }

        $packs = [];
        if (isset($config['packs']) && is_array($config['packs'])) {
            $packs = $config['packs'];
        } elseif (isset($config['id']) || isset($config['shell']) || isset($config['pages'])) {
            $packs = [$config];
        }

        $entries = [];
        foreach ($packs as $pack) {
            if (!is_array($pack)) {
                continue;
            }

            $packId = preg_replace('/[^a-zA-Z0-9_\-]/', '', (string) ($pack['id'] ?? 'default')) ?: 'default';
            $entries[] = $this->visibilityEntry(
                'ui-pack',
                $packId,
                (string) ($pack['name'] ?? $packId),
                $settings,
                ['packId' => $packId]
            );

            if (isset($pack['pages']) && is_array($pack['pages'])) {
                foreach ($pack['pages'] as $page) {
                    if (!is_array($page)) {
                        continue;
                    }
                    $match = trim((string) ($page['match'] ?? ''));
                    if ($match === '') {
                        continue;
                    }
                    $entries[] = $this->visibilityEntry(
                        'ui-page',
                        $packId . ':' . $match,
                        $match,
                        $settings,
                        ['packId' => $packId, 'match' => $match]
                    );
                }
            }

            if (isset($pack['actions']) && is_array($pack['actions'])) {
                foreach ($pack['actions'] as $action) {
                    if (!is_array($action)) {
                        continue;
                    }
                    $actionId = (string) ($action['id'] ?? ($action['slot'] ?? '') . ':' . ($action['label'] ?? ''));
                    if (trim($actionId) === '') {
                        continue;
                    }
                    $entries[] = $this->visibilityEntry(
                        'ui-action',
                        $packId . ':' . $actionId,
                        (string) ($action['label'] ?? $actionId),
                        $settings,
                        [
                            'packId' => $packId,
                            'slot' => isset($action['slot']) ? (string) $action['slot'] : null,
                        ]
                    );
                }
            }
        }

        return $entries;
    }

    /**
     * @param array<string, string> $settings
     * @param array<string, mixed> $meta
     *
     * @return array<string, mixed>
     */
    private function visibilityEntry(string $scope, string $id, string $label, array $settings, array $meta = []): array
    {
        $settingKey = PluginFrontendVisibility::hiddenSettingKey($scope, $id);

        return array_filter([
            'scope' => $scope,
            'id' => $id,
            'label' => $label,
            'settingKey' => $settingKey,
            'hidden' => ($settings[$settingKey] ?? 'false') === 'true',
            'meta' => array_filter($meta, static fn ($value) => $value !== null && $value !== ''),
        ], static fn ($value) => $value !== null);
    }

    private function normalizePluginPath(string $path): string
    {
        $path = trim($path);
        if ($path === '') {
            return '';
        }

        if ($path[0] !== '/') {
            $path = '/' . $path;
        }

        $path = preg_replace('#/+#', '/', $path) ?? $path;

        return $path !== '/' ? rtrim($path, '/') : $path;
    }

    #[OA\Get(
        path: '/api/admin/plugins/{identifier}/export',
        summary: 'Export addon',
        description: 'Export an installed addon as a password-protected .fpa file for backup or distribution purposes.',
        tags: ['Admin - Plugins'],
        parameters: [
            new OA\Parameter(
                name: 'identifier',
                in: 'path',
                description: 'Addon identifier to export',
                required: true,
                schema: new OA\Schema(type: 'string')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Addon exported successfully',
                content: new OA\MediaType(
                    mediaType: 'application/zip',
                    schema: new OA\Schema(type: 'string', format: 'binary')
                ),
                headers: [
                    new OA\Header(
                        header: 'Content-Disposition',
                        description: 'Attachment filename',
                        schema: new OA\Schema(type: 'string', example: 'attachment; filename="addon-name.fpa"')
                    ),
                ]
            ),
            new OA\Response(response: 400, description: 'Bad request - Invalid addon identifier'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden - Insufficient permissions'),
            new OA\Response(response: 404, description: 'Addon not found'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to export addon'),
        ]
    )]
    /**
     * Parse .featherexport file to get exclusion patterns.
     * Supports comments (lines starting with #), blank lines, and glob patterns.
     *
     * @return array<string> Array of exclusion patterns
     */
    private function parseFeatherExportIgnore(string $pluginDir): array
    {
        $ignoreFile = rtrim($pluginDir, '/') . '/.featherexport';
        if (!file_exists($ignoreFile)) {
            return [];
        }

        $patterns = [];
        $lines = file($ignoreFile, FILE_IGNORE_NEW_LINES);
        if ($lines === false) {
            return [];
        }

        foreach ($lines as $line) {
            // Trim whitespace
            $line = trim($line);

            // Skip empty lines and comments
            if ($line === '' || strpos($line, '#') === 0) {
                continue;
            }

            // Remove inline comments
            $commentPos = strpos($line, '#');
            if ($commentPos !== false) {
                $line = trim(substr($line, 0, $commentPos));
            }

            if ($line !== '') {
                $patterns[] = $line;
            }
        }

        return $patterns;
    }

    /**
     * Plain sentence for the activity feed, in the same style as the other admin activity logs.
     *
     * @param array<string, mixed> $context
     */
    private function describePluginActivity(string $identifier, string $action, array $context = []): string
    {
        switch ($action) {
            case 'plugin_enabled':
                return "Enabled plugin {$identifier}";
            case 'plugin_disabled':
                return "Disabled plugin {$identifier}";
            case 'plugin_retry':
                return "Retried plugin {$identifier}";
            case 'plugin_migrations_run':
                $text = "Ran migrations for plugin {$identifier}";
                if (isset($context['executed']) || isset($context['failed'])) {
                    $executed = (int) ($context['executed'] ?? 0);
                    $failed = (int) ($context['failed'] ?? 0);
                    $text .= " ({$executed} executed, {$failed} failed)";
                }

                return $text;
            default:
                $label = trim((string) preg_replace('/[_\s]+/', ' ', $action));
                if (str_starts_with($label, 'plugin ')) {
                    $label = substr($label, 7);
                }

                return ucfirst($label !== '' ? $label : 'Changed') . " plugin {$identifier}";
        }
    }

    /**
     * @param array<string, mixed> $context
     */
    private function logPluginActivity(Request $request, string $identifier, string $action, array $context = []): void
    {
        try {
            $user = $request->attributes->get('user');
            Activity::createActivity([
                'user_uuid' => is_array($user) ? (string) ($user['uuid'] ?? '') : '',
                'name' => $action,
                'context' => $this->describePluginActivity($identifier, $action, $context),
                'ip_address' => CloudFlareRealIP::getRealIP(),
            ]);
        } catch (\Throwable $e) {
            App::getInstance(true)->getLogger()->warning('Failed to log plugin activity: ' . $e->getMessage());
        }
    }
}
