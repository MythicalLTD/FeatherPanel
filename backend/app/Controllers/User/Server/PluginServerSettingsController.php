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

namespace App\Controllers\User\Server;

use App\Chat\Server;
use App\Helpers\ApiResponse;
use App\Plugins\PluginState;
use App\Plugins\PluginConfig;
use App\Plugins\PluginHelper;
use App\Plugins\PluginSettingCrypto;
use App\Plugins\PluginServerSettings;
use App\Plugins\PluginSettingsSchema;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

class PluginServerSettingsController
{
    public function show(Request $request, array $args): Response
    {
        $resolved = $this->resolve($request, $args);
        if ($resolved instanceof Response) {
            return $resolved;
        }
        [$identifier, $serverUuid, $fields] = $resolved;
        $values = PluginSettingCrypto::maskSettings($identifier, PluginServerSettings::getValues($identifier, $serverUuid));
        $schema = [];
        foreach ($fields as $field) {
            if (!PluginSettingsSchema::isServerScope($field)) {
                continue;
            }
            if (PluginSettingCrypto::isSensitiveType($field['type'] ?? null) && array_key_exists('default', $field) && $field['default'] !== '' && $field['default'] !== null) {
                $field['default'] = PluginSettingCrypto::MASK;
            }
            $schema[] = $field;
        }

        return ApiResponse::success([
            'identifier' => $identifier,
            'settings' => $values,
            'configSchema' => $schema,
        ], 'Plugin server settings fetched successfully', 200);
    }

    public function update(Request $request, array $args): Response
    {
        $resolved = $this->resolve($request, $args);
        if ($resolved instanceof Response) {
            return $resolved;
        }
        [$identifier, $serverUuid, $fields] = $resolved;
        $data = json_decode($request->getContent() ?: '{}', true);
        if (!is_array($data) || !isset($data['settings']) || !is_array($data['settings'])) {
            return ApiResponse::error('Missing settings object', 'MISSING_SETTINGS', 400);
        }
        $pending = [];
        foreach ($data['settings'] as $key => $value) {
            if (!is_string($key) || $key === '') {
                continue;
            }
            $field = $fields[$key] ?? null;
            if (!is_array($field) || !PluginSettingsSchema::isServerScope($field)) {
                continue;
            }
            if (!is_scalar($value) && $value !== null) {
                return ApiResponse::error('Invalid value for ' . $key, 'PLUGIN_SETTING_INVALID', 400, [
                    'key' => $key,
                    'errors' => ['Value must be a scalar.'],
                ]);
            }
            $stringValue = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
            if ($stringValue === PluginSettingCrypto::MASK && PluginSettingCrypto::isSensitiveType($field['type'] ?? null)) {
                continue;
            }
            $errors = PluginSettingsSchema::validateValue($field, $stringValue);
            if ($errors !== []) {
                return ApiResponse::error(implode(' ', $errors), 'PLUGIN_SETTING_INVALID', 400, [
                    'key' => $key,
                    'errors' => $errors,
                ]);
            }
            $pending[] = [$key, $stringValue];
        }
        $saved = [];
        try {
            foreach ($pending as [$key, $stringValue]) {
                PluginServerSettings::setValue($identifier, $serverUuid, $key, $stringValue);
                $saved[] = $key;
            }
        } catch (\Throwable $e) {
            return ApiResponse::error('Could not store this setting', 'PLUGIN_SETTING_INVALID', 400);
        }

        return ApiResponse::success([
            'identifier' => $identifier,
            'updated' => $saved,
            'settings' => PluginSettingCrypto::maskSettings($identifier, PluginServerSettings::getValues($identifier, $serverUuid)),
        ], 'Plugin server settings updated successfully', 200);
    }

    /**
     * @return array{0: string, 1: string, 2: array<string, array<string, mixed>>}|Response
     */
    private function resolve(Request $request, array $args): array | Response
    {
        $identifier = $args['identifier'] ?? '';
        if (!is_string($identifier) || $identifier === '' || !PluginState::isEnabled($identifier)) {
            return ApiResponse::error('Plugin not found', 'PLUGIN_NOT_FOUND', 404);
        }
        $info = PluginConfig::getConfig($identifier);
        if (empty($info) || !isset($info['plugin'])) {
            return ApiResponse::error('Plugin not found', 'PLUGIN_NOT_FOUND', 404);
        }
        $server = $request->attributes->get('resolved_server');
        if (!is_array($server)) {
            $uuidShort = $args['uuidShort'] ?? $request->attributes->get('server');
            $server = is_string($uuidShort) ? Server::getServerByUuidShort($uuidShort) : null;
        }
        if (!is_array($server) || empty($server['uuid'])) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }
        $fields = PluginSettingsSchema::fields(PluginHelper::getPluginConfig($identifier)['config'] ?? []);

        return [$identifier, (string) $server['uuid'], $fields];
    }
}
