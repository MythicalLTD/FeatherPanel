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

use App\Chat\Node;
use App\Chat\Spell;
use App\Chat\Server;
use App\Chat\Activity;
use App\Chat\Database;
use App\Chat\ServerVariable;
use App\Helpers\ApiResponse;
use App\CloudFlare\CloudFlareRealIP;
use App\Services\NodeVisibilityService;
use App\Chat\SpellConfigurationOverride;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use App\Services\Spells\SpellConfigurationResolver;

/**
 * Admin API for spell configurations (scoped overrides on top of spells).
 */
class SpellConfigurationsController
{
    public function index(Request $request): Response
    {
        $configs = SpellConfigurationOverride::all();

        return ApiResponse::success(['configurations' => $configs, 'total' => count($configs)], 'Spell configurations fetched successfully');
    }

    public function show(Request $request, int $id): Response
    {
        $config = SpellConfigurationOverride::getById($id);
        if (!$config) {
            return ApiResponse::error('Spell configuration not found', 'SPELL_CONFIGURATION_NOT_FOUND', 404);
        }

        return ApiResponse::success(['configuration' => $config], 'Spell configuration fetched successfully');
    }

    /**
     * Realms, spells, locations and nodes to pick scopes from.
     */
    public function options(Request $request): Response
    {
        $pdo = Database::getPdoConnection();
        $realms = $pdo->query('SELECT id, name FROM featherpanel_realms ORDER BY name ASC')->fetchAll(\PDO::FETCH_ASSOC);
        $spells = $pdo->query('SELECT id, name, realm_id FROM featherpanel_spells ORDER BY name ASC')->fetchAll(\PDO::FETCH_ASSOC);
        $locations = $pdo->query('SELECT id, name FROM featherpanel_locations ORDER BY name ASC')->fetchAll(\PDO::FETCH_ASSOC);
        $nodes = $pdo->query('SELECT id, name, location_id FROM featherpanel_nodes ORDER BY name ASC')->fetchAll(\PDO::FETCH_ASSOC);
        $visible = NodeVisibilityService::filterVisibleIds($request->attributes->get('user'), 'wings', array_map(static fn ($n) => (int) $n['id'], $nodes));
        $nodes = array_values(array_filter($nodes, static fn ($n) => in_array((int) $n['id'], $visible, true)));
        $cast = static fn (array $rows): array => array_map(static function (array $row): array {
            foreach (['id', 'realm_id', 'location_id'] as $key) {
                if (array_key_exists($key, $row)) {
                    $row[$key] = (int) $row[$key];
                }
            }

            return $row;
        }, $rows);

        return ApiResponse::success([
            'realms' => $cast($realms),
            'spells' => $cast($spells),
            'locations' => $cast($locations),
            'nodes' => $cast($nodes),
        ], 'Options fetched successfully');
    }

    public function create(Request $request): Response
    {
        [$data, $error] = self::readInput($request, true);
        if ($error !== null) {
            return $error;
        }
        $data['node_ids'] = NodeVisibilityService::keepOutOfScopeIds($request->attributes->get('user'), 'wings', [], $data['node_ids']);
        $id = SpellConfigurationOverride::create($data);
        if ($id === false) {
            return ApiResponse::error('Failed to create spell configuration', 'SPELL_CONFIGURATION_CREATE_FAILED', 500);
        }
        $config = SpellConfigurationOverride::getById($id);
        self::log($request, 'create_spell_configuration', 'Created spell configuration: ' . $data['name']);

        return ApiResponse::success(['configuration' => $config], 'Spell configuration created successfully', 201);
    }

    public function update(Request $request, int $id): Response
    {
        $existing = SpellConfigurationOverride::getById($id);
        if (!$existing) {
            return ApiResponse::error('Spell configuration not found', 'SPELL_CONFIGURATION_NOT_FOUND', 404);
        }
        [$data, $error] = self::readInput($request, false);
        if ($error !== null) {
            return $error;
        }
        if (array_key_exists('node_ids', $data)) {
            $data['node_ids'] = NodeVisibilityService::keepOutOfScopeIds($request->attributes->get('user'), 'wings', $existing['node_ids'], $data['node_ids']);
        }
        if (!SpellConfigurationOverride::update($id, $data)) {
            return ApiResponse::error('Failed to update spell configuration', 'SPELL_CONFIGURATION_UPDATE_FAILED', 500);
        }
        $config = SpellConfigurationOverride::getById($id);
        self::log($request, 'update_spell_configuration', 'Updated spell configuration: ' . ($config['name'] ?? $existing['name']));

        return ApiResponse::success(['configuration' => $config], 'Spell configuration updated successfully');
    }

    public function delete(Request $request, int $id): Response
    {
        $existing = SpellConfigurationOverride::getById($id);
        if (!$existing) {
            return ApiResponse::error('Spell configuration not found', 'SPELL_CONFIGURATION_NOT_FOUND', 404);
        }
        if (!SpellConfigurationOverride::delete($id)) {
            return ApiResponse::error('Failed to delete spell configuration', 'SPELL_CONFIGURATION_DELETE_FAILED', 500);
        }
        self::log($request, 'delete_spell_configuration', 'Deleted spell configuration: ' . $existing['name']);

        return ApiResponse::success([], 'Spell configuration deleted successfully');
    }

    /**
     * Show which configurations apply to a server, or to a spell on a node / in a location,
     * and the configuration that results. An unsaved draft can be included.
     */
    public function preview(Request $request): Response
    {
        $body = json_decode($request->getContent(), true);
        if (!is_array($body)) {
            return ApiResponse::error('Invalid JSON in request body', 'INVALID_JSON', 400);
        }

        $server = null;
        $node = null;
        if (!empty($body['server_id'])) {
            if (!is_numeric($body['server_id'])) {
                return ApiResponse::error('Invalid server ID', 'INVALID_SERVER_ID', 400);
            }
            $server = Server::getServerById((int) $body['server_id']);
            if (!$server) {
                return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
            }
            $spellId = (int) $server['spell_id'];
            $node = Node::getNodeById((int) $server['node_id']);
        } else {
            $spellId = is_numeric($body['spell_id'] ?? null) ? (int) $body['spell_id'] : 0;
            if (!empty($body['node_id'])) {
                $node = Node::getNodeById((int) $body['node_id']);
                if (!$node) {
                    return ApiResponse::error('Node not found', 'NODE_NOT_FOUND', 404);
                }
            } elseif (!empty($body['location_id']) && is_numeric($body['location_id'])) {
                $node = ['id' => 0, 'location_id' => (int) $body['location_id']];
            }
        }
        $user = $request->attributes->get('user');
        if ($node !== null && (int) $node['id'] > 0 && !NodeVisibilityService::canViewNode($user, 'wings', (int) $node['id'])) {
            return ApiResponse::error('Node not found', 'NODE_NOT_FOUND', 404);
        }

        $spell = Spell::getSpellById($spellId);
        if (!$spell) {
            return ApiResponse::error('Spell not found', 'SPELL_NOT_FOUND', 404);
        }
        $spell = Spell::resolveConfiguration($spell);
        $serverRow = $server ?? ['spell_id' => $spellId, 'realms_id' => (int) $spell['realm_id'], 'node_id' => $node['id'] ?? 0];

        $configs = SpellConfigurationOverride::enabled();
        if (isset($body['draft']) && is_array($body['draft'])) {
            [$draft, $error] = self::normalize($body['draft'], is_object(self::objectBody($request)->draft ?? null) ? self::objectBody($request)->draft : new \stdClass(), true);
            if ($error !== null) {
                return $error;
            }
            $draftId = is_numeric($body['draft']['id'] ?? null) ? (int) $body['draft']['id'] : 0;
            $configs = array_values(array_filter(SpellConfigurationOverride::all(), static fn ($c) => $c['enabled'] && $c['id'] !== $draftId));
            $decoded = SpellConfigurationOverride::decode(self::draftRow($draft, $draftId));
            $decoded['uuid'] = $draftId > 0 ? (SpellConfigurationOverride::getById($draftId)['uuid'] ?? 'draft') : 'draft';
            $configs[] = $decoded;
        }

        $context = SpellConfigurationResolver::context($serverRow, $node, $spell);
        $matching = SpellConfigurationResolver::matching($configs, $context);
        $resolved = SpellConfigurationResolver::apply($spell, $matching);

        $baseEnvironment = [];
        if ($server !== null) {
            foreach (ServerVariable::getServerVariablesWithDetails((int) $server['id']) as $variable) {
                $baseEnvironment[$variable['env_variable']] = $variable['variable_value'];
            }
        }
        $baseStartup = $server !== null && !empty($server['startup']) ? (string) $server['startup'] : ($spell['startup'] ?? null);
        $baseImage = $server !== null && trim((string) ($server['image'] ?? '')) !== '' ? (string) $server['image'] : Spell::resolveDefaultDockerImage($spell);

        $view = static fn (array $s, ?string $startup, ?string $image, array $env): array => [
            'startup' => $startup,
            'docker_image' => $image,
            'config_files' => SpellConfigurationResolver::decodeJson($s['config_files'] ?? null),
            'config_startup' => SpellConfigurationResolver::decodeJson($s['config_startup'] ?? null),
            'config_logs' => SpellConfigurationResolver::decodeJson($s['config_logs'] ?? null),
            'config_stop' => $s['config_stop'] ?? null,
            'features' => SpellConfigurationResolver::decodeJson($s['features'] ?? null),
            'environment' => (object) $env,
        ];

        return ApiResponse::success([
            'context' => $context,
            'server' => $server !== null ? ['id' => (int) $server['id'], 'name' => $server['name'], 'uuid' => $server['uuid']] : null,
            'spell' => ['id' => (int) $spell['id'], 'name' => $spell['name']],
            'applied' => $resolved['applied'],
            'base' => $view($spell, $baseStartup, $baseImage, $baseEnvironment),
            'effective' => $view(
                $resolved['spell'],
                $resolved['startup'] ?? $baseStartup,
                $resolved['docker_image'] ?? $baseImage,
                array_replace($baseEnvironment, $resolved['environment'])
            ),
        ], 'Preview generated successfully');
    }

    /**
     * @return array{0: array<string, mixed>, 1: Response|null}
     */
    private static function readInput(Request $request, bool $creating): array
    {
        $body = json_decode($request->getContent(), true);
        if (!is_array($body)) {
            return [[], ApiResponse::error('Invalid JSON in request body', 'INVALID_JSON', 400)];
        }

        return self::normalize($body, self::objectBody($request), $creating);
    }

    private static function objectBody(Request $request): object
    {
        $objects = json_decode($request->getContent());

        return is_object($objects) ? $objects : new \stdClass();
    }

    /**
     * Validate and normalize input. JSON override fields keep objects as objects.
     *
     * @param array<string, mixed> $body
     *
     * @return array{0: array<string, mixed>, 1: Response|null}
     */
    private static function normalize(array $body, object $objects, bool $creating): array
    {
        $data = [];
        $fail = static fn (string $message, string $code): array => [[], ApiResponse::error($message, $code, 400)];

        if ($creating || array_key_exists('name', $body)) {
            $name = is_string($body['name'] ?? null) ? trim($body['name']) : '';
            if ($name === '' || mb_strlen($name) > 191) {
                return $fail('Name is required and must be at most 191 characters', 'INVALID_NAME');
            }
            $data['name'] = $name;
        }
        if (array_key_exists('description', $body)) {
            $description = is_string($body['description']) ? trim($body['description']) : '';
            if (mb_strlen($description) > 2000) {
                return $fail('Description must be at most 2000 characters', 'INVALID_DESCRIPTION');
            }
            $data['description'] = $description === '' ? null : $description;
        }
        if ($creating || array_key_exists('priority', $body)) {
            $priority = $body['priority'] ?? 0;
            if (!is_numeric($priority) || (int) $priority < -100000 || (int) $priority > 100000) {
                return $fail('Priority must be a number between -100000 and 100000', 'INVALID_PRIORITY');
            }
            $data['priority'] = (int) $priority;
        }
        if ($creating || array_key_exists('enabled', $body)) {
            $data['enabled'] = filter_var($body['enabled'] ?? true, FILTER_VALIDATE_BOOLEAN);
        }
        foreach (SpellConfigurationOverride::SCOPE_FIELDS as $field) {
            if ($creating || array_key_exists($field, $body)) {
                $value = $body[$field] ?? [];
                if (!is_array($value)) {
                    return $fail('Scope ' . $field . ' must be a list of IDs', 'INVALID_SCOPE');
                }
                $data[$field] = SpellConfigurationOverride::idList($value);
            }
        }
        foreach (['config_files', 'config_startup', 'config_logs'] as $field) {
            if ($creating || array_key_exists($field, $body)) {
                $value = $objects->{$field} ?? null;
                if (is_string($value)) {
                    $value = trim($value) === '' ? null : json_decode($value);
                    if ($value === null && json_last_error() !== JSON_ERROR_NONE) {
                        return $fail('The ' . $field . ' override is not valid JSON', 'INVALID_OVERRIDE_JSON');
                    }
                }
                if ($value !== null && !is_object($value)) {
                    return $fail('The ' . $field . ' override must be a JSON object', 'INVALID_OVERRIDE_JSON');
                }
                $data[$field] = $value;
            }
        }
        if ($creating || array_key_exists('environment_overrides', $body)) {
            $env = $objects->environment_overrides ?? null;
            if (is_string($env)) {
                $env = trim($env) === '' ? null : json_decode($env);
            }
            if ($env !== null && !is_object($env)) {
                return $fail('Environment overrides must be an object of variable names and values', 'INVALID_ENVIRONMENT_OVERRIDES');
            }
            if ($env !== null) {
                foreach (get_object_vars($env) as $key => $value) {
                    if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,190}$/', (string) $key) || !(is_scalar($value) || $value === null)) {
                        return $fail('Environment overrides must be an object of variable names and values', 'INVALID_ENVIRONMENT_OVERRIDES');
                    }
                }
                if (get_object_vars($env) === []) {
                    $env = null;
                }
            }
            $data['environment_overrides'] = $env;
        }
        if ($creating || array_key_exists('features_override', $body)) {
            $features = $body['features_override'] ?? null;
            if (is_string($features)) {
                $features = trim($features) === '' ? null : json_decode($features, true);
            }
            if ($features !== null && (!is_array($features) || !array_is_list($features))) {
                return $fail('Features must be a list of feature names', 'INVALID_FEATURES_OVERRIDE');
            }
            if ($features !== null) {
                foreach ($features as $feature) {
                    if (!is_string($feature) || $feature === '' || mb_strlen($feature) > 191) {
                        return $fail('Features must be a list of feature names', 'INVALID_FEATURES_OVERRIDE');
                    }
                }
            }
            $data['features_override'] = $features;
        }
        $limits = ['config_stop' => 191, 'startup_override' => 10000, 'docker_image_override' => 191];
        foreach ($limits as $field => $max) {
            if ($creating || array_key_exists($field, $body)) {
                $value = $body[$field] ?? null;
                if ($value !== null && !is_string($value)) {
                    return $fail('Invalid value for ' . $field, 'INVALID_OVERRIDE_VALUE');
                }
                $value = $value === null ? null : ($field === 'startup_override' ? $value : trim($value));
                if ($value !== null && mb_strlen($value) > $max) {
                    return $fail('The ' . $field . ' override is too long', 'INVALID_OVERRIDE_VALUE');
                }
                $data[$field] = $value === null || trim($value) === '' ? null : $value;
            }
        }

        return [$data, null];
    }

    /**
     * Storage-like row for an unsaved draft so it can be decoded the same way.
     *
     * @param array<string, mixed> $draft
     *
     * @return array<string, mixed>
     */
    private static function draftRow(array $draft, int $id): array
    {
        $row = ['id' => $id, 'name' => $draft['name'] ?? '', 'priority' => $draft['priority'] ?? 0, 'enabled' => !empty($draft['enabled']) ? 1 : 0];
        foreach (SpellConfigurationOverride::SCOPE_FIELDS as $field) {
            $row[$field] = json_encode($draft[$field] ?? []);
        }
        foreach (SpellConfigurationOverride::JSON_FIELDS as $field) {
            $row[$field] = ($draft[$field] ?? null) === null ? null : json_encode($draft[$field]);
        }
        foreach (SpellConfigurationOverride::TEXT_FIELDS as $field) {
            $row[$field] = $draft[$field] ?? null;
        }

        return $row;
    }

    private static function log(Request $request, string $name, string $context): void
    {
        $admin = $request->attributes->get('user');
        Activity::createActivity([
            'user_uuid' => $admin['uuid'] ?? null,
            'name' => $name,
            'context' => $context,
            'ip_address' => CloudFlareRealIP::getRealIP(),
        ]);
    }
}
