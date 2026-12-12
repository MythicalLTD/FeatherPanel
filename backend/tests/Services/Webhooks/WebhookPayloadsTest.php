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

namespace App\Tests\Services\Webhooks;

use PHPUnit\Framework\TestCase;
use App\Services\Webhooks\WebhookPayloads;

/**
 * Shape builders only. Owner lookups that hit Chat/DB are avoided by omitting owner ids or passing owner in $extra.
 */
class WebhookPayloadsTest extends TestCase
{
    public function testUserBuildsSafeShape(): void
    {
        $out = WebhookPayloads::user([
            'id' => '12',
            'uuid' => 'u-1',
            'external_id' => 'ext',
            'username' => 'alice',
            'email' => 'a@example.com',
            'first_name' => 'A',
            'last_name' => 'L',
            'role_id' => 3,
            'banned' => 1,
            'two_fa_enabled' => '1',
            'first_seen' => '2025-01-01',
            'password' => 'secret',
            'remember_token' => 'tok',
        ], ['source' => 'test']);

        $this->assertSame(12, $out['id']);
        $this->assertSame('alice', $out['username']);
        $this->assertTrue($out['banned']);
        $this->assertTrue($out['two_fa_enabled']);
        $this->assertSame('test', $out['source']);
        $this->assertArrayNotHasKey('password', $out);
        $this->assertArrayNotHasKey('remember_token', $out);
    }

    public function testUserNullRowDefaults(): void
    {
        $out = WebhookPayloads::user(null);
        $this->assertNull($out['id']);
        $this->assertNull($out['username']);
        $this->assertFalse($out['banned']);
        $this->assertFalse($out['two_fa_enabled']);
    }

    public function testUserRefShape(): void
    {
        $this->assertSame(
            [
                'id' => 7,
                'uuid' => 'uu',
                'username' => 'bob',
                'email' => 'b@example.com',
                'external_id' => null,
            ],
            WebhookPayloads::userRef([
                'id' => 7,
                'uuid' => 'uu',
                'username' => 'bob',
                'email' => 'b@example.com',
            ])
        );
    }

    public function testActorReturnsNullWithoutUuid(): void
    {
        $this->assertNull(WebhookPayloads::actor(null));
        $this->assertNull(WebhookPayloads::actor([]));
        $this->assertNull(WebhookPayloads::actor(['id' => 1, 'username' => 'x']));
    }

    public function testActorReturnsUserRef(): void
    {
        $actor = WebhookPayloads::actor(['id' => 1, 'uuid' => 'u', 'username' => 'x', 'email' => 'e']);
        $this->assertSame('u', $actor['uuid']);
        $this->assertSame('x', $actor['username']);
    }

    public function testChangedKeysFiltersInternalColumns(): void
    {
        $keys = WebhookPayloads::changedKeys([
            'username' => 'a',
            'remember_token' => 'x',
            'two_fa_key' => 'y',
            'email' => 'e',
            'updated_at' => 'now',
            'discord_oauth2_access_token' => 't',
        ]);
        $this->assertSame(['username', 'email'], $keys);
    }

    public function testServerShapeWithoutOwnerLookup(): void
    {
        $out = WebhookPayloads::server([
            'id' => 5,
            'uuid' => 'srv-uuid',
            'uuidShort' => 'short',
            'name' => 'Mine',
            'description' => 'desc',
            'status' => 'installing',
            'suspended' => 0,
            'owner_id' => null,
            'node_id' => 2,
            'realms_id' => 3,
            'spell_id' => 4,
            'allocation_id' => 6,
            'memory' => 1024,
            'swap' => 0,
            'disk' => 2048,
            'io' => 500,
            'cpu' => 200,
            'database_limit' => 1,
            'allocation_limit' => 2,
            'backup_limit' => 3,
            'startup' => 'java -jar server.jar',
            'image' => 'ghcr.io/example',
        ]);

        $this->assertSame(5, $out['id']);
        $this->assertSame('srv-uuid', $out['uuid']);
        $this->assertSame('short', $out['uuid_short']);
        $this->assertSame(3, $out['realm_id']);
        $this->assertSame(1024, $out['limits']['memory']);
        $this->assertSame(3, $out['feature_limits']['backups']);
        $this->assertArrayNotHasKey('startup', $out);
        $this->assertArrayNotHasKey('image', $out);
        $this->assertArrayNotHasKey('owner', $out);
    }

    public function testServerAcceptsOwnerInExtraWithoutDb(): void
    {
        $owner = WebhookPayloads::userRef(['id' => 9, 'uuid' => 'ou', 'username' => 'own', 'email' => 'o@e']);
        $out = WebhookPayloads::server(['id' => 1, 'owner_id' => 9, 'name' => 'S'], ['owner' => $owner]);
        $this->assertSame($owner, $out['owner']);
        $this->assertSame(9, $out['owner_id']);
    }

    public function testBackupWrapsBackupAndServer(): void
    {
        $out = WebhookPayloads::backup(
            [
                'id' => 1,
                'uuid' => 'b-uuid',
                'name' => 'daily',
                'is_successful' => 1,
                'is_locked' => '0',
                'bytes' => 100,
                'checksum' => 'sha1:abc',
                'disk' => 'wings',
                'completed_at' => '2025-01-02',
                'created_at' => '2025-01-01',
            ],
            ['id' => 5, 'uuid' => 's-uuid', 'name' => 'Srv', 'owner_id' => null]
        );

        $this->assertSame('b-uuid', $out['backup']['uuid']);
        $this->assertTrue($out['backup']['successful']);
        $this->assertFalse($out['backup']['locked']);
        $this->assertSame('wings', $out['backup']['adapter']);
        $this->assertSame(5, $out['server']['id']);
        $this->assertSame('Srv', $out['server']['name']);
    }

    public function testVdsShapeWithoutOwnerLookup(): void
    {
        $out = WebhookPayloads::vds([
            'id' => 8,
            'vmid' => 100,
            'vm_node_id' => 1,
            'vm_type' => 'qemu',
            'hostname' => 'vds1',
            'status' => 'running',
            'suspended' => false,
            'ip_address' => '10.0.0.1',
            'memory' => 2048,
            'cpus' => 2,
            'cores' => 2,
            'disk_gb' => 40,
            'user_uuid' => null,
            'root_password' => 'secret',
        ]);

        $this->assertSame(8, $out['id']);
        $this->assertSame('qemu', $out['type']);
        $this->assertSame('10.0.0.1', $out['ip_address']);
        $this->assertArrayNotHasKey('root_password', $out);
        $this->assertArrayNotHasKey('owner', $out);
    }

    public function testWebspaceShapeWithoutOwnerLookup(): void
    {
        $out = WebhookPayloads::webspace([
            'id' => 3,
            'uuid' => 'ws-uuid',
            'uuidShort' => 'ws',
            'name' => 'Site',
            'status' => 'active',
            'web_node_id' => 1,
            'webplate_id' => 2,
            'hosting_package_id' => 4,
            'owner_id' => null,
            'disk' => 5000,
        ]);

        $this->assertSame(3, $out['id']);
        $this->assertSame('ws', $out['uuid_short']);
        $this->assertSame(5000, $out['disk']);
        $this->assertArrayNotHasKey('owner', $out);
    }

    public function testEmptyStringsBecomeNullForStrings(): void
    {
        $out = WebhookPayloads::user(['uuid' => '', 'username' => '', 'email' => '']);
        $this->assertNull($out['uuid']);
        $this->assertNull($out['username']);
        $this->assertNull($out['email']);
    }

    public function testBoolCoercion(): void
    {
        $this->assertTrue(WebhookPayloads::user(['banned' => 'yes'])['banned']);
        $this->assertTrue(WebhookPayloads::user(['banned' => 'true'])['banned']);
        $this->assertFalse(WebhookPayloads::user(['banned' => 'false'])['banned']);
        $this->assertFalse(WebhookPayloads::user(['banned' => 2])['banned']);
    }
}
