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

use App\Chat\DnsHost;
use App\Chat\WebNode;
use App\Helpers\ApiResponse;
use OpenApi\Attributes as OA;
use App\Helpers\DnsProvisioner;
use App\Services\NodeVisibilityService;
use App\Helpers\Validation\RequestValidator;
use App\Plugins\Events\Events\DnsHostsEvent;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

class DnsHostsController
{
    #[OA\Get(path: '/api/admin/dns-hosts', summary: 'List DNS hosts', tags: ['Admin - DNS Hosts'])]
    public function index(Request $request): Response
    {
        $visible = array_filter(
            DnsHost::listAll(),
            static fn (array $host): bool => NodeVisibilityService::canViewScoped($request->attributes->get('user'), 'web', $host['web_node_id'] ?? null)
        );
        $hosts = array_values(array_map(static fn (array $host): array => DnsHost::sanitizeForApi($host), $visible));

        return ApiResponse::success(['hosts' => $hosts], 'OK', 200);
    }

    #[OA\Get(path: '/api/admin/dns-hosts/{id}', summary: 'Show DNS host', tags: ['Admin - DNS Hosts'])]
    public function show(Request $request, int $id): Response
    {
        $host = DnsHost::getById($id);
        if (!$host || !NodeVisibilityService::canViewScoped($request->attributes->get('user'), 'web', $host['web_node_id'] ?? null)) {
            return ApiResponse::error('DNS host not found', 'NOT_FOUND', 404);
        }

        return ApiResponse::success(['host' => DnsHost::sanitizeForApi($host)], 'OK', 200);
    }

    #[OA\Put(path: '/api/admin/dns-hosts', summary: 'Create DNS host', tags: ['Admin - DNS Hosts'])]
    public function create(Request $request): Response
    {
        $body = RequestValidator::json($request, [
            'name' => 'required|string|max:191|single_line',
            'provider' => 'sometimes|nullable|string|in:node',
            'web_node_id' => 'required|integer|min:1|max:2147483647',
        ]);
        if ($body instanceof Response) {
            return $body;
        }

        $error = $this->validate($body, true);
        if ($error !== null) {
            return $error;
        }
        if (!NodeVisibilityService::canManageScoped($request->attributes->get('user'), 'web', $body['web_node_id'] ?? null)) {
            return ApiResponse::error('You cannot manage hosts outside your own node visibility scope', 'NODE_VISIBILITY_SCOPE_EXCEEDED', 403);
        }

        $body['provider'] = 'node';
        $id = DnsHost::create($body);
        if ($id === false) {
            return ApiResponse::error('Failed to create DNS host', 'CREATE_FAILED', 500);
        }

        $host = DnsHost::getById($id);

        self::emitPluginEvent(DnsHostsEvent::onDnsHostCreated(), [
            'host' => DnsHost::sanitizeForApi($host ?? []),
        ]);

        return ApiResponse::success(['host' => DnsHost::sanitizeForApi($host ?? [])], 'Created', 201);
    }

    #[OA\Patch(path: '/api/admin/dns-hosts/{id}', summary: 'Update DNS host', tags: ['Admin - DNS Hosts'])]
    public function update(Request $request, int $id): Response
    {
        $existing = DnsHost::getById($id);
        if (!$existing || !NodeVisibilityService::canViewScoped($request->attributes->get('user'), 'web', $existing['web_node_id'] ?? null)) {
            return ApiResponse::error('DNS host not found', 'NOT_FOUND', 404);
        }
        if (!NodeVisibilityService::canManageScoped($request->attributes->get('user'), 'web', $existing['web_node_id'] ?? null)) {
            return ApiResponse::error('You cannot manage hosts outside your own node visibility scope', 'NODE_VISIBILITY_SCOPE_EXCEEDED', 403);
        }

        $body = RequestValidator::json($request, [
            'name' => 'sometimes|required|string|max:191|single_line',
            'provider' => 'sometimes|nullable|string|in:node',
            'web_node_id' => 'sometimes|nullable|integer|min:0|max:2147483647',
        ]);
        if ($body instanceof Response) {
            return $body;
        }

        $error = $this->validate($body, false);
        if ($error !== null) {
            return $error;
        }
        if (!NodeVisibilityService::canManageScoped($request->attributes->get('user'), 'web', array_key_exists('web_node_id', $body) ? $body['web_node_id'] : ($existing['web_node_id'] ?? null))) {
            return ApiResponse::error('You cannot manage hosts outside your own node visibility scope', 'NODE_VISIBILITY_SCOPE_EXCEEDED', 403);
        }

        if (!DnsHost::update($id, $body)) {
            return ApiResponse::error('Failed to update DNS host', 'UPDATE_FAILED', 500);
        }

        $host = DnsHost::getById($id);

        self::emitPluginEvent(DnsHostsEvent::onDnsHostUpdated(), [
            'host_id' => $id,
            'host' => DnsHost::sanitizeForApi($host ?? []),
        ]);

        return ApiResponse::success(['host' => DnsHost::sanitizeForApi($host ?? [])], 'Updated', 200);
    }

    #[OA\Delete(path: '/api/admin/dns-hosts/{id}', summary: 'Delete DNS host', tags: ['Admin - DNS Hosts'])]
    public function delete(Request $request, int $id): Response
    {
        $existing = DnsHost::getById($id);
        if (!$existing || !NodeVisibilityService::canViewScoped($request->attributes->get('user'), 'web', $existing['web_node_id'] ?? null)) {
            return ApiResponse::error('DNS host not found', 'NOT_FOUND', 404);
        }
        if (!NodeVisibilityService::canManageScoped($request->attributes->get('user'), 'web', $existing['web_node_id'] ?? null)) {
            return ApiResponse::error('You cannot manage hosts outside your own node visibility scope', 'NODE_VISIBILITY_SCOPE_EXCEEDED', 403);
        }

        if (!DnsHost::delete($id)) {
            return ApiResponse::error('Failed to delete DNS host (it may still be in use)', 'DELETE_FAILED', 500);
        }

        self::emitPluginEvent(DnsHostsEvent::onDnsHostDeleted(), [
            'host_id' => $id,
            'host' => DnsHost::sanitizeForApi($existing),
        ]);

        return ApiResponse::success([], 'Deleted', 200);
    }

    #[OA\Post(path: '/api/admin/dns-hosts/{id}/test', summary: 'Test PowerDNS on DNS host web node', tags: ['Admin - DNS Hosts'])]
    public function test(Request $request, int $id): Response
    {
        $host = DnsHost::getById($id);
        if (!$host || !NodeVisibilityService::canViewScoped($request->attributes->get('user'), 'web', $host['web_node_id'] ?? null)) {
            return ApiResponse::error('DNS host not found', 'NOT_FOUND', 404);
        }

        $provider = DnsHost::createProvider($host);
        if ($provider === null) {
            return ApiResponse::error('PowerDNS web node is not configured', 'PROVIDER_UNAVAILABLE', 400);
        }

        try {
            $zones = $provider->listZones();
            $webNode = WebNode::getWebNodeById((int) ($host['web_node_id'] ?? 0));
            $delegation = $webNode
                ? DnsProvisioner::delegationHint($webNode, 'example.com')
                : null;

            return ApiResponse::success([
                'ok' => true,
                'zones' => $zones,
                'zone_count' => count($zones),
                'delegation' => $delegation,
            ], 'PowerDNS connection verified', 200);
        } catch (\Throwable $e) {
            return ApiResponse::error('PowerDNS test failed: ' . $e->getMessage(), 'TEST_FAILED', 502);
        }
    }

    /**
     * @param array<string, mixed> $body
     */
    private function validate(array $body, bool $creating): ?Response
    {
        if ($creating && trim((string) ($body['name'] ?? '')) === '') {
            return ApiResponse::error('name is required', 'VALIDATION_FAILED', 400);
        }

        $webNodeId = (int) ($body['web_node_id'] ?? 0);
        if ($creating && $webNodeId <= 0) {
            return ApiResponse::error('web_node_id is required', 'VALIDATION_FAILED', 400);
        }
        if ($webNodeId > 0 && WebNode::getWebNodeById($webNodeId) === null) {
            return ApiResponse::error('Web node not found', 'VALIDATION_FAILED', 400);
        }

        return null;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function emitPluginEvent(string $event, array $payload): void
    {
        global $eventManager;
        if (isset($eventManager) && $eventManager !== null) {
            $eventManager->emit($event, $payload);
        }
    }
}
