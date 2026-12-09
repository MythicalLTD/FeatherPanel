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

use App\App;
use App\Chat\Role;
use App\Chat\Permission;
use App\Services\NodeVisibilityService;
use PHPUnit\Framework\TestCase;

class NodeVisibilityServiceTest extends TestCase
{
    private int $roleId;

    private string $userUuid = 'a4d5c6e7-1234-4abc-9def-0123456789ab';

    /**
     * @var array{uuid: string, role_id: int}
     */
    private array $user;

    protected function setUp(): void
    {
        parent::setUp();
        App::getInstance(false, true, true);

        $roleId = Role::createRole([
            'name' => 'node_visibility_' . bin2hex(random_bytes(6)),
            'display_name' => 'Node visibility test',
            'color' => '#123456',
        ]);
        $this->assertIsInt($roleId);

        $this->roleId = $roleId;
        $this->user = [
            'uuid' => $this->userUuid,
            'role_id' => $this->roleId,
        ];
    }

    protected function tearDown(): void
    {
        foreach (['wings', 'vm', 'web'] as $nodeType) {
            NodeVisibilityService::savePolicy('user', $this->userUuid, $nodeType, false, []);
            NodeVisibilityService::savePolicy('role', (string) $this->roleId, $nodeType, false, []);
        }

        Role::deleteRole($this->roleId);
        parent::tearDown();
    }

    public function testRoleAndUserPoliciesAreIntersected(): void
    {
        NodeVisibilityService::savePolicy('role', (string) $this->roleId, 'wings', true, [11, 12, 13]);
        NodeVisibilityService::savePolicy('user', $this->userUuid, 'wings', true, [12, 13, 14]);

        self::assertSame(
            [12, 13],
            NodeVisibilityService::getEffectiveAllowedNodeIds($this->user, 'wings')
        );
    }

    public function testAnEnabledEmptyPolicyDeniesEveryNode(): void
    {
        NodeVisibilityService::savePolicy('role', (string) $this->roleId, 'vm', true, []);

        self::assertSame(
            [],
            NodeVisibilityService::getEffectiveAllowedNodeIds($this->user, 'vm')
        );
        self::assertFalse(NodeVisibilityService::canViewNode($this->user, 'vm', 42));
    }

    public function testDisabledAndMissingPoliciesRemainUnrestricted(): void
    {
        self::assertNull(NodeVisibilityService::getEffectiveAllowedNodeIds($this->user, 'web'));

        NodeVisibilityService::savePolicy('role', (string) $this->roleId, 'web', true, [31, 32]);
        NodeVisibilityService::savePolicy('user', $this->userUuid, 'web', false, []);

        self::assertSame(
            [31, 32],
            NodeVisibilityService::getEffectiveAllowedNodeIds($this->user, 'web')
        );

        NodeVisibilityService::savePolicy('role', (string) $this->roleId, 'web', false, []);

        self::assertNull(NodeVisibilityService::getEffectiveAllowedNodeIds($this->user, 'web'));
    }

    public function testAdminRootDoesNotBypassVisibilityWithoutTheExplicitCapability(): void
    {
        NodeVisibilityService::savePolicy('role', (string) $this->roleId, 'wings', true, [51]);
        self::assertIsInt(Permission::createPermission([
            'role_id' => $this->roleId,
            'permission' => 'admin.root',
        ]));

        self::assertSame(
            [51],
            NodeVisibilityService::getEffectiveAllowedNodeIds($this->user, 'wings')
        );

        self::assertIsInt(Permission::createPermission([
            'role_id' => $this->roleId,
            'permission' => 'admin.root.bypass_visibility_restrictions',
        ]));

        self::assertNull(NodeVisibilityService::getEffectiveAllowedNodeIds($this->user, 'wings'));
    }

    public function testEachNodeFamilyHasIndependentPolicies(): void
    {
        NodeVisibilityService::savePolicy('role', (string) $this->roleId, 'wings', true, [61]);
        NodeVisibilityService::savePolicy('role', (string) $this->roleId, 'vm', true, [62]);

        self::assertSame([61], NodeVisibilityService::getEffectiveAllowedNodeIds($this->user, 'wings'));
        self::assertSame([62], NodeVisibilityService::getEffectiveAllowedNodeIds($this->user, 'vm'));
        self::assertNull(NodeVisibilityService::getEffectiveAllowedNodeIds($this->user, 'web'));
    }
}
