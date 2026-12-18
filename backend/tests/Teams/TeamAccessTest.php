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

namespace Tests\Teams;

use App\Permissions;
use App\TeamPermissions;
use App\Helpers\TeamAccess;
use App\SubuserPermissions;
use PHPUnit\Framework\TestCase;
use App\Helpers\SubuserPermissionChecker as C;

/**
 * Team hierarchy math and how team grants merge into the subuser permission checks.
 */
final class TeamAccessTest extends TestCase
{
    private const SERVER = 50;
    private const OWNER = 1;
    private const SUB = 2;
    private const TEAM_MEMBER = 3;
    private const BOTH = 4;
    private const STRANGER = 5;

    protected function setUp(): void
    {
        C::$ownerResolver = fn (int $sid): ?int => $sid === self::SERVER ? self::OWNER : null;
        C::$subuserResolver = fn (int $uid, int $sid): ?array => (in_array($uid, [self::SUB, self::BOTH], true) && $sid === self::SERVER)
            ? ['id' => 9, 'permissions' => json_encode([SubuserPermissions::FILE_READ])] : null;
        C::$roleNodesResolver = fn (int $uid): array => [];
        TeamAccess::$serverGrantResolver = fn (int $uid, int $sid): ?array => (in_array($uid, [self::TEAM_MEMBER, self::BOTH], true) && $sid === self::SERVER)
            ? ['permissions' => [SubuserPermissions::CONTROL_START, SubuserPermissions::WEBSOCKET_CONNECT], 'teams' => [['uuid' => 't-1', 'name' => 'Ops']]]
            : null;
    }

    protected function tearDown(): void
    {
        C::$ownerResolver = C::$subuserResolver = C::$roleNodesResolver = null;
        TeamAccess::$serverGrantResolver = null;
    }

    public function testOwnerOutranksEveryRole(): void
    {
        $this->assertSame(TeamAccess::OWNER_RANK, TeamAccess::rank(true, ['priority' => 999999]));
        $this->assertSame(30, TeamAccess::rank(false, ['priority' => 30]));
        $this->assertSame(0, TeamAccess::rank(false, null));
        $this->assertTrue(TeamAccess::outranks(TeamAccess::OWNER_RANK, 1000000));
        $this->assertTrue(TeamAccess::outranks(30, 20));
        $this->assertFalse(TeamAccess::outranks(30, 30), 'equal rank must not manage each other');
        $this->assertFalse(TeamAccess::outranks(20, 30));
    }

    public function testOwnerHoldsEveryNode(): void
    {
        $all = TeamAccess::permissions(true, null, null);
        foreach (TeamPermissions::TEAM_PERMISSIONS as $node) {
            $this->assertContains($node, $all);
        }
        $this->assertContains(SubuserPermissions::DATABASE_VIEW_PASSWORD, $all);
    }

    public function testMemberPermissionsAreRolePlusCustomAndDropUnknownNodes(): void
    {
        $role = ['priority' => 10, 'permissions' => json_encode([SubuserPermissions::FILE_READ, 'not.a.node'])];
        $member = ['custom_permissions' => json_encode([TeamPermissions::ACTIVITY_READ])];
        $perms = TeamAccess::permissions(false, $member, $role);
        sort($perms);
        $this->assertSame([SubuserPermissions::FILE_READ, TeamPermissions::ACTIVITY_READ], $perms);
        $this->assertSame([], TeamAccess::permissions(false, null, $role), 'non-members hold nothing');
        $this->assertSame([], TeamAccess::permissions(false, ['custom_permissions' => '{broken'], null));
    }

    public function testNotGrantableListsNodesTheActorLacks(): void
    {
        $actor = [SubuserPermissions::FILE_READ, TeamPermissions::MEMBERS_INVITE];
        $this->assertSame([], TeamAccess::notGrantable($actor, [SubuserPermissions::FILE_READ]));
        $this->assertSame([TeamPermissions::SETTINGS_UPDATE], TeamAccess::notGrantable($actor, [SubuserPermissions::FILE_READ, TeamPermissions::SETTINGS_UPDATE]));
    }

    public function testNormalizeRejectsUnknownNodesAndNonLists(): void
    {
        $this->assertSame([SubuserPermissions::FILE_READ], TeamPermissions::normalize([SubuserPermissions::FILE_READ, ' file.read ', '']));
        $this->assertNull(TeamPermissions::normalize(['admin.root']));
        $this->assertNull(TeamPermissions::normalize(['a' => 'file.read']));
        $this->assertNull(TeamPermissions::normalize('file.read'));
        $this->assertNull(TeamPermissions::normalize([123]));
    }

    public function testPanelAdminNodesAreNeverTeamNodes(): void
    {
        $this->assertNotContains(Permissions::ADMIN_ROOT, TeamPermissions::all());
        $this->assertNotContains(Permissions::ADMIN_SERVERS_EDIT, TeamPermissions::all());
        $this->assertSame([SubuserPermissions::FILE_READ], TeamPermissions::onlyServer([SubuserPermissions::FILE_READ, TeamPermissions::ROLES_MANAGE]));
    }

    public function testDefaultPresetsAreOrderedAndValid(): void
    {
        $presets = TeamPermissions::defaultRoles();
        $this->assertSame(['Manager', 'Operator', 'Viewer'], array_column($presets, 'name'));
        $this->assertGreaterThan($presets[1]['priority'], $presets[0]['priority']);
        $this->assertGreaterThan($presets[2]['priority'], $presets[1]['priority']);
        $this->assertSame([true], array_values(array_unique(array_filter(array_column($presets, 'is_default')))));
        foreach ($presets as $preset) {
            $this->assertSame($preset['permissions'], TeamPermissions::normalize($preset['permissions']));
            $this->assertNotContains(TeamPermissions::SETTINGS_UPDATE, $preset['permissions'], 'renaming the team stays with the owner by default');
        }
    }

    public function testBuildGrantsMergesTeamsAndSkipsTeamOnlyRoles(): void
    {
        $rows = [
            ['server_id' => 7, 'uuid' => 'a', 'name' => 'A', 'owner_id' => 99, 'member_id' => 1, 'custom_permissions' => null, 'role_permissions' => json_encode([SubuserPermissions::FILE_READ, TeamPermissions::ACTIVITY_READ])],
            ['server_id' => 7, 'uuid' => 'b', 'name' => 'B', 'owner_id' => 99, 'member_id' => 2, 'custom_permissions' => json_encode([SubuserPermissions::CONTROL_START]), 'role_permissions' => null],
            ['server_id' => 8, 'uuid' => 'c', 'name' => 'C', 'owner_id' => 99, 'member_id' => 3, 'custom_permissions' => null, 'role_permissions' => json_encode([TeamPermissions::ACTIVITY_READ])],
            ['server_id' => 9, 'uuid' => 'd', 'name' => 'D', 'owner_id' => 3, 'member_id' => null, 'custom_permissions' => null, 'role_permissions' => null],
        ];
        $grants = TeamAccess::buildGrants($rows, 3);
        $this->assertSame([SubuserPermissions::FILE_READ, SubuserPermissions::CONTROL_START], $grants[7]['permissions']);
        $this->assertSame(['a', 'b'], array_column($grants[7]['teams'], 'uuid'));
        $this->assertArrayNotHasKey(8, $grants, 'a role with only team nodes gives no server access');
        $this->assertSame(TeamPermissions::serverPermissions(), $grants[9]['permissions'], 'team owner gets every server node');
        $this->assertNotContains(TeamPermissions::ACTIVITY_READ, $grants[9]['permissions']);
    }

    public function testMergeKeepsRealSubuserRowAndAddsTeamNodes(): void
    {
        $merged = TeamAccess::merge(['id' => 4, 'permissions' => json_encode(['file.read'])], ['permissions' => ['control.start'], 'teams' => [['uuid' => 'x', 'name' => 'X']]], 1, 2);
        $this->assertSame(4, $merged['id']);
        $this->assertSame(['file.read', 'control.start'], json_decode($merged['permissions'], true));
        $synthetic = TeamAccess::merge(null, ['permissions' => ['control.start'], 'teams' => []], 1, 2);
        $this->assertNull($synthetic['id']);
        $this->assertTrue($synthetic['via_team']);
        $this->assertNull(TeamAccess::merge(null, ['permissions' => [], 'teams' => []], 1, 2));
        $this->assertNull(TeamAccess::merge(null, null, 1, 2));
    }

    public function testTeamMemberGetsOnlyTeamNodesOnServer(): void
    {
        $this->assertTrue(C::hasPermission(self::TEAM_MEMBER, self::SERVER, SubuserPermissions::CONTROL_START));
        $this->assertFalse(C::hasPermission(self::TEAM_MEMBER, self::SERVER, SubuserPermissions::FILE_DELETE));
        $this->assertFalse(C::hasPermission(self::TEAM_MEMBER, self::SERVER, SubuserPermissions::DATABASE_VIEW_PASSWORD));
        $this->assertTrue(C::isSubuser(self::TEAM_MEMBER, self::SERVER));
        $this->assertFalse(C::hasFullAccess(self::TEAM_MEMBER, self::SERVER), 'team access never equals owner access');
        $this->assertSame([SubuserPermissions::CONTROL_START, SubuserPermissions::WEBSOCKET_CONNECT], C::getPermissions(self::TEAM_MEMBER, self::SERVER));
        $this->assertFalse(C::canAssignPermissions(self::TEAM_MEMBER, self::SERVER, [SubuserPermissions::FILE_DELETE]));
    }

    public function testSubuserAndTeamPermissionsCombine(): void
    {
        $this->assertTrue(C::hasPermission(self::BOTH, self::SERVER, SubuserPermissions::FILE_READ));
        $this->assertTrue(C::hasPermission(self::BOTH, self::SERVER, SubuserPermissions::CONTROL_START));
        $this->assertFalse(C::hasPermission(self::BOTH, self::SERVER, SubuserPermissions::FILE_DELETE));
    }

    public function testPersonalOwnershipAndSubusersAreUnchanged(): void
    {
        $this->assertNull(C::getPermissions(self::OWNER, self::SERVER));
        $this->assertTrue(C::hasPermission(self::OWNER, self::SERVER, SubuserPermissions::DATABASE_VIEW_PASSWORD));
        $this->assertSame([SubuserPermissions::FILE_READ], C::getPermissions(self::SUB, self::SERVER));
        $this->assertFalse(C::hasPermission(self::SUB, self::SERVER, SubuserPermissions::CONTROL_START));
        $this->assertSame([], C::getPermissions(self::STRANGER, self::SERVER));
        $this->assertFalse(C::hasPermission(self::STRANGER, self::SERVER, SubuserPermissions::FILE_READ));
    }

    public function testEffectiveRowOnlyForTeamMembers(): void
    {
        $this->assertNotNull(TeamAccess::effectiveSubuserRow(self::TEAM_MEMBER, self::SERVER, null, true));
        $this->assertNull(TeamAccess::effectiveSubuserRow(self::STRANGER, self::SERVER, null, true));
    }
}
