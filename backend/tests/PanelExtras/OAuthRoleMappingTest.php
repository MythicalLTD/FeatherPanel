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

namespace Tests\PanelExtras;

require_once __DIR__ . '/PanelFixture.php';

use App\Chat\Database;
use App\Chat\OAuthRoleMapping;
use PHPUnit\Framework\TestCase;
use App\Helpers\PermissionHelper;
use App\Services\Auth\OAuthRoleMapper;
use App\Controllers\Admin\OAuthRoleMappingsController;

/**
 * Claim to role rules: claim paths, priority, sync on login, hierarchy and the last root account.
 */
final class OAuthRoleMappingTest extends TestCase
{
    use PanelFixture;

    private const MIGRATION = '2026-12-11.23.41-oauth-role-mappings.sql';
    private string $provider = '';

    protected function setUp(): void
    {
        $this->bootPanel([self::MIGRATION]);
        // Rules of this test use their own provider key so a shared database does not interfere.
        $this->provider = 'oidc:px-' . $this->suffix;
    }

    protected function tearDown(): void
    {
        if (Database::tableExists('featherpanel_oauth_role_mappings') && $this->roleIds !== []) {
            $in = implode(',', array_map('intval', $this->roleIds));
            Database::getPdoConnection()->exec('DELETE FROM featherpanel_oauth_role_mappings WHERE role_id IN (' . $in . ')');
        }
        $this->cleanupPanel();
    }

    public function testMigrationCanRunAgain(): void
    {
        Database::getPdoConnection()->exec((string) file_get_contents(__DIR__ . '/../../storage/migrations/' . self::MIGRATION));
        $this->assertTrue(Database::tableExists('featherpanel_oauth_role_mappings'));
    }

    public function testClaimValuesSupportDotPathsArraysAndLiteralKeys(): void
    {
        $claims = [
            'groups' => ['panel-admin', 'staff', ''],
            'realm_access' => ['roles' => ['offline_access', 'panel-mod']],
            'resource_access' => ['featherpanel' => ['roles' => ['owner']]],
            'https://example.com/roles' => 'billing',
            'org' => [['name' => 'acme', 'id' => 7], ['name' => 'globex']],
            'email_verified' => true,
            'tier' => 3,
            'nested' => ['object' => ['k' => 'v']],
        ];
        $this->assertSame(['panel-admin', 'staff'], OAuthRoleMapper::claimValues($claims, 'groups'));
        $this->assertSame(['offline_access', 'panel-mod'], OAuthRoleMapper::claimValues($claims, 'realm_access.roles'));
        $this->assertSame(['owner'], OAuthRoleMapper::claimValues($claims, 'resource_access.featherpanel.roles'));
        $this->assertSame(['billing'], OAuthRoleMapper::claimValues($claims, 'https://example.com/roles'));
        $this->assertSame(['acme', 'globex'], OAuthRoleMapper::claimValues($claims, 'org.name'));
        $this->assertSame(['7'], OAuthRoleMapper::claimValues($claims, 'org.id'));
        $this->assertSame(['true'], OAuthRoleMapper::claimValues($claims, 'email_verified'));
        $this->assertSame(['3'], OAuthRoleMapper::claimValues($claims, 'tier'));
        $this->assertSame([], OAuthRoleMapper::claimValues($claims, 'nested.object'), 'objects are not values');
        $this->assertSame([], OAuthRoleMapper::claimValues($claims, 'missing.path'));
        $this->assertSame([], OAuthRoleMapper::claimValues($claims, ''));
    }

    public function testHighestPriorityEnabledMatchingRuleWins(): void
    {
        $rules = [
            ['id' => 1, 'provider' => '*', 'claim_key' => 'groups', 'claim_value' => 'staff', 'role_id' => 2, 'priority' => 100, 'enabled' => false],
            ['id' => 2, 'provider' => 'oidc:other', 'claim_key' => 'groups', 'claim_value' => 'staff', 'role_id' => 3, 'priority' => 90, 'enabled' => true],
            ['id' => 3, 'provider' => $this->provider, 'claim_key' => 'groups', 'claim_value' => 'panel-admin', 'role_id' => 4, 'priority' => 50, 'enabled' => true],
            ['id' => 4, 'provider' => '*', 'claim_key' => 'groups', 'claim_value' => 'staff', 'role_id' => 5, 'priority' => 10, 'enabled' => true],
            ['id' => 5, 'provider' => '*', 'claim_key' => 'email', 'claim_value' => '*', 'role_id' => 6, 'priority' => 0, 'enabled' => true],
        ];
        $this->assertSame(3, OAuthRoleMapper::match($this->provider, ['groups' => ['staff', 'panel-admin']], $rules)['id']);
        $this->assertSame(4, OAuthRoleMapper::match($this->provider, ['groups' => 'staff'], $rules)['id']);
        $this->assertSame(5, OAuthRoleMapper::match($this->provider, ['email' => 'a@b.c'], $rules)['id']);
        $this->assertNull(OAuthRoleMapper::match($this->provider, ['groups' => ['nobody']], $rules));
        $this->assertNull(OAuthRoleMapper::match($this->provider, ['groups' => ['Panel-Admin']], [$rules[2]]), 'values are case sensitive');
    }

    public function testApplyOnFirstLoginAndSyncOnLaterLogins(): void
    {
        $mod = $this->makeRole('mod', ['admin.users.list']);
        $vip = $this->makeRole('vip', []);
        OAuthRoleMapping::create(['provider' => $this->provider, 'claim_key' => 'realm_access.roles', 'claim_value' => 'panel-mod', 'role_id' => $mod, 'priority' => 10, 'sync_on_login' => false, 'enabled' => true]);

        $new = $this->makeUser('fresh');
        $this->assertSame($mod, OAuthRoleMapper::apply($new, $this->provider, ['realm_access' => ['roles' => ['panel-mod']]], true));
        $this->assertSame($mod, (int) $this->reloadUser('fresh')['role_id']);

        // Without sync_on_login an existing account keeps its role.
        $existing = $this->makeUser('existing');
        $this->assertNull(OAuthRoleMapper::apply($existing, $this->provider, ['realm_access' => ['roles' => ['panel-mod']]], false));
        $this->assertSame(1, (int) $this->reloadUser('existing')['role_id']);

        // A higher priority rule with sync moves existing accounts on every login.
        OAuthRoleMapping::create(['provider' => '*', 'claim_key' => 'groups', 'claim_value' => 'vip', 'role_id' => $vip, 'priority' => 20, 'sync_on_login' => true, 'enabled' => true]);
        $this->assertSame($vip, OAuthRoleMapper::apply($this->users['existing'], $this->provider, ['groups' => ['vip'], 'realm_access' => ['roles' => ['panel-mod']]], false));
        $this->assertSame($vip, (int) $this->reloadUser('existing')['role_id']);
        $this->assertNull(OAuthRoleMapper::apply($this->users['existing'], $this->provider, ['groups' => ['vip']], false), 'no change when already mapped');

        // No matching claim: role stays.
        $this->assertNull(OAuthRoleMapper::apply($this->users['existing'], $this->provider, ['groups' => []], false));
        $this->assertSame($vip, (int) $this->reloadUser('existing')['role_id']);
    }

    public function testNeverDemotesTheLastRootAccount(): void
    {
        $root = $this->makeRole('root', ['admin.root']);
        $plain = $this->makeRole('plain', []);
        $user = $this->makeUser('lastroot', $root);
        OAuthRoleMapping::create(['provider' => $this->provider, 'claim_key' => 'groups', 'claim_value' => 'demote', 'role_id' => $plain, 'priority' => 1, 'sync_on_login' => true, 'enabled' => true]);

        $pdo = Database::getPdoConnection();
        $pdo->beginTransaction();
        try {
            // Make this the only active root account for the duration of the check.
            $others = $pdo->prepare("UPDATE featherpanel_users SET banned = 'true' WHERE id <> :id AND banned = 'false' AND role_id IN (SELECT role_id FROM featherpanel_permissions WHERE permission = 'admin.root')");
            $others->execute(['id' => $user['id']]);
            $this->assertNull(OAuthRoleMapper::apply($user, $this->provider, ['groups' => ['demote']], false));
            $this->assertSame($root, (int) $this->reloadUser('lastroot')['role_id']);
        } finally {
            $pdo->rollBack();
        }

        // With a second root account the rule applies.
        $this->makeUser('secondroot', $root);
        $this->assertSame($plain, OAuthRoleMapper::apply($this->reloadUser('lastroot'), $this->provider, ['groups' => ['demote']], false));
    }

    public function testAdminCrudRespectsRoleHierarchy(): void
    {
        $root = $this->makeRole('root', ['admin.root']);
        $settings = $this->makeRole('settings', ['admin.settings.view', 'admin.settings.edit']);
        $support = $this->makeRole('support', ['admin.settings.view']);
        $this->makeUser('root', $root);
        $this->makeUser('settingsadmin', $settings);
        PermissionHelper::forgetUser((string) $this->users['settingsadmin']['uuid']);
        $controller = new OAuthRoleMappingsController();

        [$status, $body] = $this->call($controller->create($this->req('root', [
            'provider' => '*', 'claim_key' => 'groups', 'claim_value' => 'panel-admin', 'role_id' => $root, 'priority' => 100, 'sync_on_login' => true, 'enabled' => true,
        ])));
        $this->assertSame(201, $status, json_encode($body));
        $rootMapping = (int) $body['data']['mapping']['id'];
        $this->assertTrue($body['data']['mapping']['sync_on_login']);

        // A settings admin cannot hand out a role with permissions they do not hold.
        [$status, $body] = $this->call($controller->create($this->req('settingsadmin', [
            'provider' => '*', 'claim_key' => 'groups', 'claim_value' => 'x', 'role_id' => $root,
        ])));
        $this->assertSame(403, $status);
        $this->assertSame('ROLE_OUTRANKS_ACTOR', $body['error_code']);
        $this->assertSame(403, $this->call($controller->update($this->req('settingsadmin', ['claim_value' => 'y']), $rootMapping))[0]);
        $this->assertSame(403, $this->call($controller->delete($this->req('settingsadmin'), $rootMapping))[0]);

        // ...but can manage rules for roles within their own permissions.
        [$status, $body] = $this->call($controller->create($this->req('settingsadmin', [
            'provider' => '*', 'claim_key' => 'org.name', 'claim_value' => 'acme', 'role_id' => $support, 'priority' => 5,
        ])));
        $this->assertSame(201, $status, json_encode($body));
        $own = (int) $body['data']['mapping']['id'];
        $this->assertFalse($body['data']['mapping']['sync_on_login']);
        $this->assertTrue($body['data']['mapping']['enabled']);
        [$status, $body] = $this->call($controller->update($this->req('settingsadmin', ['priority' => 7, 'enabled' => false]), $own));
        $this->assertSame(200, $status);
        $this->assertSame(7, $body['data']['mapping']['priority']);
        $this->assertFalse($body['data']['mapping']['enabled']);
        $this->assertSame('acme', $body['data']['mapping']['claim_value']);
        $this->assertSame(403, $this->call($controller->update($this->req('settingsadmin', ['role_id' => $root]), $own))[0]);

        [$status, $body] = $this->call($controller->index($this->req('settingsadmin')));
        $this->assertSame(200, $status);
        $mine = array_column($body['data']['mappings'], null, 'id');
        $this->assertFalse($mine[$rootMapping]['manageable']);
        $this->assertTrue($mine[$own]['manageable']);
        $roles = array_column($body['data']['roles'], 'assignable', 'id');
        $this->assertFalse($roles[$root]);
        $this->assertTrue($roles[$support]);
        $this->assertContains('*', array_column($body['data']['providers'], 'value'));

        // Validation.
        foreach ([
            ['provider' => 'oidc:does-not-exist', 'claim_key' => 'g', 'claim_value' => 'v', 'role_id' => $support],
            ['claim_key' => 'bad key!', 'claim_value' => 'v', 'role_id' => $support],
            ['claim_key' => 'a..b', 'claim_value' => 'v', 'role_id' => $support],
            ['claim_key' => 'g', 'claim_value' => '  ', 'role_id' => $support],
            ['claim_key' => 'g', 'claim_value' => 'v', 'role_id' => 999999999],
            ['claim_key' => 'g', 'claim_value' => 'v', 'role_id' => $support, 'sync_on_login' => 'yes'],
            ['claim_key' => 'g', 'claim_value' => 'v', 'role_id' => $support, 'priority' => 10000000],
        ] as $payload) {
            $this->assertSame(422, $this->call($controller->create($this->req('root', $payload)))[0], json_encode($payload));
        }

        $this->assertSame(200, $this->call($controller->delete($this->req('settingsadmin'), $own))[0]);
        $this->assertSame(404, $this->call($controller->delete($this->req('root'), $own))[0]);
        $this->assertSame(200, $this->call($controller->delete($this->req('root'), $rootMapping))[0]);
    }
}
