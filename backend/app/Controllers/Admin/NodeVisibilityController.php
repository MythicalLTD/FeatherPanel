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

use App\Chat\Role;
use App\Chat\User;
use App\Chat\Activity;
use App\Chat\Permission;
use App\Helpers\AdminRank;
use App\Helpers\ApiResponse;
use App\Services\NodeVisibilityService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class NodeVisibilityController
{
    public function show(Request $request, string $nodeType, string $subjectType, string $subjectId): Response
    {
        $subject = $this->resolveSubject($request, $subjectType, $subjectId);
        if ($subject instanceof Response) {
            return $subject;
        }

        $subjectId = $subjectType === 'role' ? (string) (int) $subject['id'] : (string) $subject['uuid'];
        $policy = NodeVisibilityService::getPolicy($subjectType, $subjectId, $nodeType);
        $actorAllowedNodeIds = NodeVisibilityService::getEffectiveAllowedNodeIds($request->attributes->get('user'), $nodeType);
        $nodes = NodeVisibilityService::getAvailableNodes($nodeType);
        if ($actorAllowedNodeIds !== null) {
            $allowedLookup = array_fill_keys($actorAllowedNodeIds, true);
            $nodes = array_values(array_filter(
                $nodes,
                static fn (array $node): bool => isset($allowedLookup[(int) $node['id']])
            ));
            // Do not disclose IDs in the target policy that this actor is not allowed to see.
            $policy['node_ids'] = array_values(array_intersect($policy['node_ids'], $actorAllowedNodeIds));
        }

        return ApiResponse::success([
            'policy' => $policy,
            'nodes' => $nodes,
        ], 'Node visibility policy fetched successfully', 200);
    }

    public function update(Request $request, string $nodeType, string $subjectType, string $subjectId): Response
    {
        $subject = $this->resolveSubject($request, $subjectType, $subjectId);
        if ($subject instanceof Response) {
            return $subject;
        }

        $subjectId = $subjectType === 'role' ? (string) (int) $subject['id'] : (string) $subject['uuid'];
        $data = json_decode($request->getContent(), true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($data)) {
            return ApiResponse::error('Invalid JSON in request body', 'INVALID_JSON', 400);
        }
        if (!array_key_exists('enabled', $data) || !is_bool($data['enabled'])) {
            return ApiResponse::error('enabled must be a boolean', 'INVALID_POLICY_STATE', 400);
        }

        $actorAllowedNodeIds = NodeVisibilityService::getEffectiveAllowedNodeIds($request->attributes->get('user'), $nodeType);
        if (!$data['enabled'] && $actorAllowedNodeIds !== null) {
            return ApiResponse::error('A restricted administrator cannot disable a node visibility policy', 'NODE_VISIBILITY_SCOPE_EXCEEDED', 403);
        }

        $nodeIds = $data['node_ids'] ?? [];
        if (!is_array($nodeIds)) {
            return ApiResponse::error('node_ids must be an array', 'INVALID_NODE_IDS', 400);
        }

        $nodeIds = array_values(array_unique(array_filter(
            array_map(static fn ($id): int => is_numeric($id) ? (int) $id : 0, $nodeIds),
            static fn (int $id): bool => $id > 0
        )));

        if ($data['enabled']) {
            $validIds = NodeVisibilityService::validNodeIds($nodeType, $nodeIds);
            if ($actorAllowedNodeIds !== null && array_diff($validIds, $actorAllowedNodeIds) !== []) {
                return ApiResponse::error('You cannot assign nodes outside your own visibility scope', 'NODE_VISIBILITY_SCOPE_EXCEEDED', 403);
            }
            if (count($validIds) !== count($nodeIds)) {
                return ApiResponse::error('One or more selected nodes do not exist in this node family', 'INVALID_NODE_IDS', 400);
            }
        } else {
            $nodeIds = [];
        }

        $actor = $request->attributes->get('user');
        $enabled = $data['enabled'];
        // Read, merge and save as one unit so two saves of the same policy cannot interleave.
        $nodeIds = NodeVisibilityService::withPolicyLock(
            $subjectType,
            $subjectId,
            $nodeType,
            static function () use ($subjectType, $subjectId, $nodeType, $enabled, $nodeIds, $actorAllowedNodeIds, $actor): array {
                if ($enabled && $actorAllowedNodeIds !== null) {
                    // Keep the nodes of the target that lie outside the actor's own scope.
                    $current = NodeVisibilityService::getPolicy($subjectType, $subjectId, $nodeType);
                    if ($current['enabled']) {
                        $nodeIds = NodeVisibilityService::keepOutOfScopeIds($actor, $nodeType, $current['node_ids'], $nodeIds);
                    }
                }
                NodeVisibilityService::savePolicy($subjectType, $subjectId, $nodeType, $enabled, $nodeIds);

                return $nodeIds;
            }
        );

        Activity::createActivity([
            'user_uuid' => $actor['uuid'] ?? null,
            'name' => 'update_node_visibility_policy',
            'context' => 'Updated ' . $nodeType . ' node visibility for ' . $subjectType . ' ' . $subjectId
                . ': ' . ($data['enabled'] ? count($nodeIds) . ' allowed nodes' : 'restriction disabled'),
            'ip_address' => \App\CloudFlare\CloudFlareRealIP::getRealIP(),
        ]);

        $policy = NodeVisibilityService::getPolicy($subjectType, $subjectId, $nodeType);
        if ($actorAllowedNodeIds !== null) {
            // Same rule as show(): do not disclose target nodes outside the actor's scope.
            $policy['node_ids'] = array_values(array_intersect($policy['node_ids'], $actorAllowedNodeIds));
        }

        return ApiResponse::success([
            'policy' => $policy,
        ], 'Node visibility policy updated successfully', 200);
    }

    private function resolveSubject(Request $request, string $subjectType, string $subjectId): array | Response
    {
        $actor = $request->attributes->get('user');

        if ($subjectType === 'user') {
            $target = User::getUserByUuid($subjectId);
            if (!$target) {
                return ApiResponse::error('User not found', 'USER_NOT_FOUND', 404);
            }
            $rankError = AdminRank::check($actor, $target);
            if ($rankError !== null) {
                return ApiResponse::error($rankError, 'TARGET_OUTRANKS_ACTOR', 403);
            }

            return $target;
        }

        if ($subjectType === 'role') {
            if (!ctype_digit($subjectId) || (int) $subjectId <= 0) {
                return ApiResponse::error('Invalid role ID', 'INVALID_ROLE_ID', 400);
            }
            $role = Role::getById((int) $subjectId);
            if (!$role) {
                return ApiResponse::error('Role not found', 'ROLE_NOT_FOUND', 404);
            }

            $permissions = Permission::getPermissionsByRoleId((int) $subjectId);
            $isRootLevel = in_array('admin.root', array_column($permissions, 'permission'), true);
            if ($isRootLevel && !AdminRank::isRoot($actor)) {
                return ApiResponse::error('Only a full administrator can modify restrictions for a root-level role', 'TARGET_OUTRANKS_ACTOR', 403);
            }

            return $role;
        }

        return ApiResponse::error('Invalid policy subject type', 'INVALID_SUBJECT_TYPE', 400);
    }
}
