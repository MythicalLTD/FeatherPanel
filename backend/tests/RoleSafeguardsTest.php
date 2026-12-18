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

namespace App\Tests;

use App\App;
use App\Chat\Role;
use App\Chat\User;
use App\Permissions;
use App\Chat\Database;
use App\Chat\Permission;
use App\Config\ConfigFactory;
use App\Config\ConfigInterface;
use App\Helpers\RoleSafeguards;
use PHPUnit\Framework\TestCase;
use App\Helpers\PermissionHelper;
use App\Controllers\Admin\RolesController;
use App\Controllers\Admin\UsersController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use App\Controllers\Admin\PermissionsController;

/**
 * Deleting roles (including the shipped ones) with anti-lockout safeguards and
 * permission hierarchy checks. Every test runs inside a transaction that is
 * rolled back, so the shipped roles and other accounts are left untouched.
 */
class RoleSafeguardsTest extends TestCase
{
    private const STAFF_PERMISSIONS = [
        Permissions::ADMIN_ROLES_VIEW,
        Permissions::ADMIN_ROLES_EDIT,
        Permissions::ADMIN_ROLES_DELETE,
        Permissions::ADMIN_ROLES_PERMISSIONS_VIEW,
        Permissions::ADMIN_ROLES_PERMISSIONS_CREATE,
        Permissions::ADMIN_ROLES_PERMISSIONS_EDIT,
        Permissions::ADMIN_ROLES_PERMISSIONS_DELETE,
        Permissions::ADMIN_USERS_VIEW,
        Permissions::ADMIN_USERS_EDIT,
    ];
    private \PDO $pdo;

    private string $suffix;

    private int $rootRole;

    private int $staffRole;

    /** @var array<string, mixed> */
    private array $root;

    /** @var array<string, mixed> */
    private array $staff;

    protected function setUp(): void
    {
        parent::setUp();
        App::getInstance(false, true, true);
        $this->pdo = Database::getPdoConnection();
        ConfigFactory::resetRequestCache();
        App::getInstance(true)->getConfig()->setSetting(ConfigInterface::APP_DEFAULT_ROLE_ID, null);
        $this->pdo->beginTransaction();
        $this->suffix = bin2hex(random_bytes(4));

        $this->rootRole = $this->createRole('rs_root', [Permissions::ADMIN_ROOT]);
        $this->staffRole = $this->createRole('rs_staff', self::STAFF_PERMISSIONS);
        $this->root = $this->createUser('rsroot', $this->rootRole);
        $this->staff = $this->createUser('rsstaff', $this->staffRole);
    }

    protected function tearDown(): void
    {
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
        ConfigFactory::resetRequestCache();
        App::getInstance(true)->getConfig()->setSetting(ConfigInterface::APP_DEFAULT_ROLE_ID, null);
        PermissionHelper::resetRequestCache();
        parent::tearDown();
    }

    public function testShippedDefaultRoleCanBeDeletedWhenSafe(): void
    {
        $this->assertNotNull(Role::getById(3), 'seeded moderator role');
        $this->moveUsersOff(3);

        $response = $this->deleteRole($this->root, 3);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $this->assertNull(Role::getById(3));
    }

    public function testAssignedUsersBlockDeletionUntilMovedAndAreNeverRemoved(): void
    {
        $this->moveUsersOff(2);
        $member = $this->createUser('rsmember', 2);

        $blocked = $this->deleteRole($this->root, 2);
        $this->assertGuard($blocked, RoleSafeguards::ROLE_HAS_USERS, 409);
        $this->assertSame(1, $this->json($blocked)['data']['user_count']);
        $this->assertNotNull(Role::getById(2));

        $invalid = $this->deleteRole($this->root, 2, 2);
        $this->assertGuard($invalid, RoleSafeguards::INVALID_REASSIGN_ROLE, 400);
        $missing = $this->deleteRole($this->root, 2, 99999999);
        $this->assertGuard($missing, RoleSafeguards::INVALID_REASSIGN_ROLE, 400);

        $moved = $this->deleteRole($this->root, 2, 3);
        $this->assertSame(200, $moved->getStatusCode(), (string) $moved->getContent());
        $this->assertSame(1, $this->json($moved)['data']['reassigned_users']);
        $this->assertNull(Role::getById(2));

        $after = User::getUserByUuid($member['uuid']);
        $this->assertNotNull($after, 'the account must survive its role being deleted');
        $this->assertSame(3, (int) $after['role_id']);
    }

    public function testReassignmentAlsoReadsTheJsonBody(): void
    {
        $this->moveUsersOff(2);
        $member = $this->createUser('rsbody', 2);
        $request = $this->request('DELETE', '/api/admin/roles/2', $this->root, ['reassign_role_id' => 3]);
        $response = (new RolesController())->delete($request, 2);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame(3, (int) User::getUserByUuid($member['uuid'])['role_id']);
    }

    public function testCannotDeleteOwnRole(): void
    {
        $response = $this->deleteRole($this->root, $this->rootRole, 3);

        $this->assertGuard($response, RoleSafeguards::OWN_ROLE, 409);
        $this->assertNotNull(Role::getById($this->rootRole));
    }

    public function testCannotDeleteTheLastRoleWithActiveRootAccounts(): void
    {
        // Only one active root account left: the one on the other root role.
        $otherRoot = $this->createRole('rs_root_two', [Permissions::ADMIN_ROOT]);
        $lastRoot = $this->createUser('rslastroot', $otherRoot);
        $this->banEveryRootAccountExcept([(int) $lastRoot['id']]);
        $bannedActor = User::getUserByUuid($this->root['uuid']);

        $toNormalRole = $this->deleteRole($bannedActor, $otherRoot, 3);
        $this->assertGuard($toNormalRole, RoleSafeguards::LAST_ROOT_ROLE, 409);
        $this->assertSame($otherRoot, (int) User::getUserByUuid($lastRoot['uuid'])['role_id']);

        $check = $this->json((new RolesController())->deleteCheck($this->request('GET', '/', $bannedActor), $otherRoot));
        $this->assertNotEmpty($check['data']['reassign_targets'], 'another root role is offered');
        $this->assertTrue($check['data']['grants_root']);
        foreach ($check['data']['reassign_targets'] as $target) {
            $this->assertTrue(RoleSafeguards::roleGrantsRoot((int) $target['id']), 'only root roles are offered for the last root role');
        }

        // Moving the last root account onto another root role keeps the panel manageable.
        $toRootRole = $this->deleteRole($bannedActor, $otherRoot, $this->rootRole);
        $this->assertSame(200, $toRootRole->getStatusCode(), (string) $toRootRole->getContent());
        $this->assertSame($this->rootRole, (int) User::getUserByUuid($lastRoot['uuid'])['role_id']);
    }

    public function testRemovingRootFromTheLastActiveRootRoleIsRefused(): void
    {
        $otherRoot = $this->createRole('rs_root_perm', [Permissions::ADMIN_ROOT]);
        $lastRoot = $this->createUser('rspermroot', $otherRoot);
        $this->banEveryRootAccountExcept([(int) $lastRoot['id']]);
        $bannedActor = User::getUserByUuid($this->root['uuid']);
        $row = $this->permissionRow($otherRoot, Permissions::ADMIN_ROOT);

        $delete = (new PermissionsController())->delete($this->request('DELETE', '/', $bannedActor), $row);
        $this->assertGuard($delete, RoleSafeguards::LAST_ROOT_ROLE, 409);

        $update = (new PermissionsController())->update(
            $this->request('PATCH', '/', $bannedActor, ['permission' => Permissions::ADMIN_ROLES_VIEW]),
            $row
        );
        $this->assertGuard($update, RoleSafeguards::LAST_ROOT_ROLE, 409);
        $this->assertTrue(RoleSafeguards::roleGrantsRoot($otherRoot));
    }

    public function testLastActiveRootAccountCannotBeBannedOrDemoted(): void
    {
        $this->banEveryRootAccountExcept([(int) $this->root['id']]);

        $ban = (new UsersController())->ban($this->request('POST', '/', $this->root, ['reason' => 'test reason text']), $this->root['uuid']);
        $this->assertGuard($ban, RoleSafeguards::LAST_ROOT_USER, 409);

        $this->assertTrue(RoleSafeguards::userChangeLocksOut($this->root, 3, false));
        $this->assertTrue(RoleSafeguards::userChangeLocksOut($this->root, null, true));
        $this->assertFalse(RoleSafeguards::userChangeLocksOut($this->root, $this->rootRole, false));

        $secondRoot = $this->createUser('rssecondroot', $this->rootRole);
        $this->assertFalse(RoleSafeguards::userChangeLocksOut($this->root, 3, false), 'another active root account remains');
        $this->assertNotNull($secondRoot);
    }

    public function testLastRemainingRoleIsReported(): void
    {
        $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        $this->pdo->prepare('DELETE FROM featherpanel_roles WHERE id <> :id')->execute(['id' => $this->rootRole]);
        $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

        $evaluation = RoleSafeguards::evaluateDeletion($this->root, $this->rootRole, null);

        $this->assertContains(RoleSafeguards::LAST_ROLE, $evaluation['blockers']);
        $this->assertContains(RoleSafeguards::OWN_ROLE, $evaluation['blockers']);
    }

    public function testDefaultRegistrationRoleIsProtectedAndSignupsFollowTheNewDefault(): void
    {
        $this->assertSame(1, RoleSafeguards::defaultRegistrationRoleId(), 'seeded user role is the default');

        $blocked = $this->deleteRole($this->root, 1, 3);
        $this->assertGuard($blocked, RoleSafeguards::DEFAULT_REGISTRATION_ROLE, 409);

        $adminDefault = (new RolesController())->setDefaultRegistration($this->request('POST', '/', $this->root), $this->rootRole);
        $this->assertGuard($adminDefault, RoleSafeguards::DEFAULT_ROLE_HAS_ADMIN_PERMISSIONS, 400);
        $staffDefault = (new RolesController())->setDefaultRegistration($this->request('POST', '/', $this->root), $this->staffRole);
        $this->assertGuard($staffDefault, RoleSafeguards::DEFAULT_ROLE_HAS_ADMIN_PERMISSIONS, 400);

        $members = $this->createRole('rs_members', []);
        $set = (new RolesController())->setDefaultRegistration($this->request('POST', '/', $this->root), $members);
        $this->assertSame(200, $set->getStatusCode(), (string) $set->getContent());
        $this->assertSame($members, RoleSafeguards::defaultRegistrationRoleId());

        $deleted = $this->deleteRole($this->root, 1, $members);
        $this->assertSame(200, $deleted->getStatusCode(), (string) $deleted->getContent());
        $this->assertNull(Role::getById(1));

        $signup = $this->createUser('rssignup', null);
        $this->assertSame($members, (int) $signup['role_id'], 'new accounts get the default registration role');

        // Admin permissions can never be put on the role every sign-up receives.
        $grant = (new PermissionsController())->create($this->request('PUT', '/', $this->root, [
            'role_id' => $members,
            'permission' => Permissions::ADMIN_USERS_VIEW,
        ]));
        $this->assertGuard($grant, RoleSafeguards::DEFAULT_ROLE_ADMIN_PERMISSION_FORBIDDEN, 409);
    }

    public function testDefaultRegistrationFallsBackWhenTheConfiguredRoleIsGone(): void
    {
        App::getInstance(true)->getConfig()->setSetting(ConfigInterface::APP_DEFAULT_ROLE_ID, '99999999');
        $this->assertSame(1, RoleSafeguards::defaultRegistrationRoleId());

        $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        $this->pdo->exec('DELETE FROM featherpanel_roles WHERE id = 1');
        $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        $fallback = RoleSafeguards::defaultRegistrationRoleId();
        $this->assertNotNull($fallback);
        $this->assertNotSame(1, $fallback);
        $this->assertFalse(RoleSafeguards::roleHasAdminPermissions((int) $fallback), 'sign-ups never fall back to a staff role');

        $signup = $this->createUser('rsfallback', null);
        $this->assertSame($fallback, (int) $signup['role_id']);
    }

    public function testStaffCannotDeleteOrEditHigherRoles(): void
    {
        $rootDelete = $this->deleteRole($this->staff, $this->rootRole, 3);
        $this->assertGuard($rootDelete, RoleSafeguards::ROLE_OUTRANKS_ACTOR, 403);

        $higher = $this->createRole('rs_higher', [Permissions::ADMIN_ROLES_VIEW, Permissions::ADMIN_PLUGINS_INSTALL]);
        $higherDelete = $this->deleteRole($this->staff, $higher);
        $this->assertGuard($higherDelete, RoleSafeguards::ROLE_OUTRANKS_ACTOR, 403);
        $this->assertNotNull(Role::getById($higher));

        $edit = (new RolesController())->update($this->request('PATCH', '/', $this->staff, ['display_name' => 'Renamed']), $this->rootRole);
        $this->assertGuard($edit, RoleSafeguards::ROLE_OUTRANKS_ACTOR, 403);

        $lower = $this->createRole('rs_lower', [Permissions::ADMIN_ROLES_VIEW]);
        $lowerDelete = $this->deleteRole($this->staff, $lower);
        $this->assertSame(200, $lowerDelete->getStatusCode(), (string) $lowerDelete->getContent());
    }

    public function testStaffCannotMoveUsersToAHigherRole(): void
    {
        $lower = $this->createRole('rs_lower_move', [Permissions::ADMIN_ROLES_VIEW]);
        $member = $this->createUser('rslowmember', $lower);
        $higher = $this->createRole('rs_higher_move', [Permissions::ADMIN_PLUGINS_INSTALL]);
        // Seeded roles carry ticket permissions the staff actor lacks, so use a role it can manage.
        $plain = $this->createRole('rs_plain_move', []);

        $toRoot = $this->deleteRole($this->staff, $lower, $this->rootRole);
        $this->assertGuard($toRoot, RoleSafeguards::REASSIGN_ROLE_OUTRANKS_ACTOR, 403);
        $toHigher = $this->deleteRole($this->staff, $lower, $higher);
        $this->assertGuard($toHigher, RoleSafeguards::REASSIGN_ROLE_OUTRANKS_ACTOR, 403);
        $this->assertSame($lower, (int) User::getUserByUuid($member['uuid'])['role_id']);

        $check = $this->json((new RolesController())->deleteCheck($this->request('GET', '/', $this->staff), $lower));
        $offered = array_map(static fn (array $target): int => (int) $target['id'], $check['data']['reassign_targets']);
        $this->assertNotContains($this->rootRole, $offered);
        $this->assertNotContains($higher, $offered);
        $this->assertContains($plain, $offered);

        $ok = $this->deleteRole($this->staff, $lower, $plain);
        $this->assertSame(200, $ok->getStatusCode(), (string) $ok->getContent());
        $this->assertSame($plain, (int) User::getUserByUuid($member['uuid'])['role_id']);
    }

    public function testStaffCannotChangePermissionsOfHigherRolesOrPickThemAsDefault(): void
    {
        $rootRow = $this->permissionRow($this->rootRole, Permissions::ADMIN_ROOT);
        $remove = (new PermissionsController())->delete($this->request('DELETE', '/', $this->staff), $rootRow);
        $this->assertGuard($remove, RoleSafeguards::ROLE_OUTRANKS_ACTOR, 403);
        $this->assertTrue(RoleSafeguards::roleGrantsRoot($this->rootRole));

        $add = (new PermissionsController())->create($this->request('PUT', '/', $this->staff, [
            'role_id' => $this->rootRole,
            'permission' => Permissions::ADMIN_ROLES_VIEW,
        ]));
        $this->assertGuard($add, RoleSafeguards::ROLE_OUTRANKS_ACTOR, 403);

        $lower = $this->createRole('rs_lower_perm', []);
        $lowerRow = $this->addPermission($lower, Permissions::ADMIN_ROLES_VIEW);
        $move = (new PermissionsController())->update(
            $this->request('PATCH', '/', $this->staff, ['role_id' => $this->rootRole]),
            $lowerRow
        );
        $this->assertGuard($move, RoleSafeguards::ROLE_OUTRANKS_ACTOR, 403);

        $grant = (new PermissionsController())->create($this->request('PUT', '/', $this->staff, [
            'role_id' => $lower,
            'permission' => Permissions::ADMIN_PLUGINS_INSTALL,
        ]));
        $this->assertSame('PERMISSION_GRANT_FORBIDDEN', $this->json($grant)['error_code']);

        $higher = $this->createRole('rs_higher_default', ['user.special.node']);
        $default = (new RolesController())->setDefaultRegistration($this->request('POST', '/', $this->staff), $higher);
        $this->assertGuard($default, RoleSafeguards::ROLE_OUTRANKS_ACTOR, 403);

        $plain = $this->createRole('rs_plain_default', []);
        $ok = (new RolesController())->setDefaultRegistration($this->request('POST', '/', $this->staff), $plain);
        $this->assertSame(200, $ok->getStatusCode(), (string) $ok->getContent());
    }

    public function testRoleListMarksProtectedRoles(): void
    {
        $member = $this->createUser('rslistmember', $this->staffRole);
        $data = $this->json((new RolesController())->index(Request::create('/api/admin/roles', 'GET', ['limit' => 100])))['data'];

        $this->assertSame(1, $data['default_registration_role_id']);
        $byId = [];
        foreach ($data['roles'] as $role) {
            $byId[(int) $role['id']] = $role;
        }
        $this->assertTrue($byId[$this->rootRole]['grants_root']);
        $this->assertFalse($byId[$this->staffRole]['grants_root']);
        $this->assertSame(2, $byId[$this->staffRole]['user_count']);
        $this->assertNotNull($member);
        if (isset($byId[1])) {
            $this->assertTrue($byId[1]['is_default_registration']);
        }
    }

    /**
     * @param list<string> $permissions
     */
    private function createRole(string $name, array $permissions): int
    {
        $this->pdo->prepare('INSERT INTO featherpanel_roles (name, display_name, color) VALUES (:name, :display, :color)')
            ->execute(['name' => $name . '_' . $this->suffix, 'display' => $name, 'color' => '#123456']);
        $id = (int) $this->pdo->lastInsertId();
        foreach ($permissions as $permission) {
            $this->addPermission($id, $permission);
        }
        PermissionHelper::clearRolePermissionCache($id);

        return $id;
    }

    private function addPermission(int $roleId, string $permission): int
    {
        $this->pdo->prepare('INSERT INTO featherpanel_permissions (role_id, permission) VALUES (:role, :permission)')
            ->execute(['role' => $roleId, 'permission' => $permission]);
        PermissionHelper::clearRolePermissionCache($roleId);

        return (int) $this->pdo->lastInsertId();
    }

    private function permissionRow(int $roleId, string $permission): int
    {
        foreach (Permission::getPermissionsByRoleId($roleId) as $row) {
            if ($row['permission'] === $permission) {
                return (int) $row['id'];
            }
        }
        $this->fail('permission row not found');
    }

    /**
     * @return array<string, mixed>
     */
    private function createUser(string $name, ?int $roleId): array
    {
        $uuid = sprintf('%08x-%04x-4%03x-a%03x-%012x', random_int(0, 0xFFFFFFFF), random_int(0, 0xFFFF), random_int(0, 0xFFF), random_int(0, 0xFFF), random_int(0, 0xFFFFFFFFFFFF));
        $data = [
            'uuid' => $uuid,
            'username' => substr($name . $this->suffix, 0, 32),
            'first_name' => 'Role',
            'last_name' => 'Test',
            'email' => $name . $this->suffix . '@example.com',
            'password' => password_hash('TestPassword123', PASSWORD_BCRYPT),
        ];
        if ($roleId !== null) {
            $data['role_id'] = $roleId;
        }
        $this->assertNotFalse(User::createUser($data));
        $user = User::getUserByUuid($uuid);
        $this->assertNotNull($user);

        return $user;
    }

    /**
     * Ban every active root account except the given ones (rolled back after the test).
     *
     * @param list<int> $keepUserIds
     */
    private function banEveryRootAccountExcept(array $keepUserIds): void
    {
        $roots = RoleSafeguards::rootRoleIds();
        $in = implode(',', array_map('intval', $roots));
        $keep = implode(',', array_map('intval', $keepUserIds));
        $this->pdo->exec("UPDATE featherpanel_users SET banned = 'true' WHERE role_id IN ($in) AND id NOT IN ($keep)");
        $this->assertSame(count($keepUserIds), RoleSafeguards::activeRootUserCount());
    }

    private function moveUsersOff(int $roleId): void
    {
        $this->pdo->prepare('UPDATE featherpanel_users SET role_id = :to WHERE role_id = :from')
            ->execute(['to' => $this->staffRole, 'from' => $roleId]);
    }

    private function deleteRole(array $actor, int $roleId, ?int $reassignTo = null): Response
    {
        $query = $reassignTo !== null ? '?reassign_role_id=' . $reassignTo : '';
        $request = Request::create('/api/admin/roles/' . $roleId . $query, 'DELETE');
        $request->attributes->set('user', $actor);

        return (new RolesController())->delete($request, $roleId);
    }

    /**
     * @param array<string, mixed>|null $body
     */
    private function request(string $method, string $path, array $actor, ?array $body = null): Request
    {
        $request = Request::create($path, $method, [], [], [], [], $body !== null ? (string) json_encode($body) : null);
        $request->attributes->set('user', $actor);

        return $request;
    }

    private function assertGuard(Response $response, string $code, int $status): void
    {
        $body = $this->json($response);
        $this->assertSame($code, $body['error_code'] ?? null, (string) $response->getContent());
        $this->assertSame($status, $response->getStatusCode());
    }

    /**
     * @return array<string, mixed>
     */
    private function json(Response $response): array
    {
        $decoded = json_decode((string) $response->getContent(), true);
        $this->assertIsArray($decoded);

        return $decoded;
    }
}
