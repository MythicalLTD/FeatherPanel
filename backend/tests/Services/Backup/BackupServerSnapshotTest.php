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

namespace App\Tests\Services\Backup;

use App\App;
use PHPUnit\Framework\TestCase;
use App\Services\Backup\BackupServerSnapshot;

/**
 * build/encode/decode with array fixtures (no spell/realm/allocation DB joins).
 * toPrefill uses missing entity ids so Chat lookups return null without seeding.
 */
class BackupServerSnapshotTest extends TestCase
{
    public function testBuildFromServerRowWithoutDbJoins(): void
    {
        $server = [
            'id' => 0,
            'uuid' => 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee',
            'name' => 'Snap',
            'description' => 'desc',
            'owner_id' => 7,
            'node_id' => 3,
            'realms_id' => null,
            'spell_id' => null,
            'image' => 'ghcr.io/x',
            'startup' => 'java -jar server.jar',
            'memory' => 1024,
            'swap' => 0,
            'disk' => 5000,
            'io' => 500,
            'cpu' => 200,
            'threads' => '',
            'oom_disabled' => 1,
            'allocation_limit' => 5,
            'database_limit' => 2,
            'backup_limit' => 4,
            'allocation_id' => 0,
        ];

        $snap = BackupServerSnapshot::build($server);

        $this->assertSame(BackupServerSnapshot::VERSION, $snap['version']);
        $this->assertNotEmpty($snap['captured_at']);
        $this->assertSame('aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee', $snap['server']['uuid']);
        $this->assertSame('Snap', $snap['server']['name']);
        $this->assertSame(7, $snap['server']['owner_id']);
        $this->assertSame(1024, $snap['server']['memory']);
        $this->assertNull($snap['server']['threads']);
        $this->assertTrue($snap['server']['oom_disabled']);
        $this->assertNull($snap['spell']);
        $this->assertNull($snap['realm']);
        $this->assertSame([], $snap['variables']);
        $this->assertSame([], $snap['allocations']);
    }

    public function testBuildKeepsNonEmptyThreadsAsString(): void
    {
        $snap = BackupServerSnapshot::build([
            'id' => 0,
            'threads' => '0-3',
            'oom_disabled' => false,
        ]);
        $this->assertSame('0-3', $snap['server']['threads']);
        $this->assertFalse($snap['server']['oom_disabled']);
    }

    public function testEncodeDecodeRoundTrip(): void
    {
        $snapshot = [
            'version' => BackupServerSnapshot::VERSION,
            'captured_at' => '2026-01-01T00:00:00+00:00',
            'server' => ['name' => 'A', 'memory' => 512],
            'spell' => null,
            'realm' => null,
            'variables' => ['FOO' => 'bar'],
            'allocations' => [['ip' => '10.0.0.1', 'port' => 25565, 'is_primary' => true]],
        ];

        $json = BackupServerSnapshot::encode($snapshot);
        $this->assertIsString($json);
        $this->assertStringContainsString('"FOO":"bar"', $json);

        $decoded = BackupServerSnapshot::decode($json);
        $this->assertSame($snapshot, $decoded);
    }

    public function testEncodeRejectsOversizedPayload(): void
    {
        $huge = ['version' => 1, 'server' => ['startup' => str_repeat('x', 300000)]];
        $this->assertNull(BackupServerSnapshot::encode($huge));
    }

    public function testDecodeRejectsJunkAndUnknownVersions(): void
    {
        $this->assertNull(BackupServerSnapshot::decode(null));
        $this->assertNull(BackupServerSnapshot::decode(''));
        $this->assertNull(BackupServerSnapshot::decode('   '));
        $this->assertNull(BackupServerSnapshot::decode('not-json'));
        $this->assertNull(BackupServerSnapshot::decode('[1,2,3]'));
        $this->assertNull(BackupServerSnapshot::decode('{"version":1}'));
        $this->assertNull(BackupServerSnapshot::decode('{"version":1,"server":"nope"}'));
        $this->assertNull(BackupServerSnapshot::decode(json_encode([
            'version' => 0,
            'server' => ['name' => 'x'],
        ])));
        $this->assertNull(BackupServerSnapshot::decode(json_encode([
            'version' => BackupServerSnapshot::VERSION + 1,
            'server' => ['name' => 'x'],
        ])));
    }

    public function testToPrefillWithMissingEntitiesYieldsWarnings(): void
    {
        new App(false, false, true);

        $snapshot = [
            'version' => BackupServerSnapshot::VERSION,
            'server' => [
                'name' => 'Demo',
                'description' => 'from backup',
                'owner_id' => 999999999,
                'node_id' => 999999999,
                'realms_id' => 999999999,
                'spell_id' => 999999999,
                'image' => 'img:tag',
                'startup' => './run',
                'memory' => 2048,
                'swap' => 0,
                'disk' => 10000,
                'io' => 500,
                'cpu' => 100,
                'threads' => '1',
                'oom_disabled' => true,
                'allocation_limit' => 2,
                'database_limit' => 1,
                'backup_limit' => 3,
            ],
            'spell' => [
                'id' => 999999999,
                'uuid' => '00000000-0000-4000-8000-000000000099',
                'name' => 'GoneSpell',
            ],
            'realm' => null,
            'variables' => ['FOO' => 'bar'],
            'allocations' => [
                ['ip' => '1.2.3.4', 'port' => 25565, 'is_primary' => true],
                ['ip' => '1.2.3.4', 'port' => 25566, 'is_primary' => false],
            ],
        ];

        $out = BackupServerSnapshot::toPrefill($snapshot);

        $this->assertSame('Demo', $out['prefill']['name']);
        $this->assertSame('from backup', $out['prefill']['description']);
        $this->assertNull($out['prefill']['owner_id']);
        $this->assertNull($out['prefill']['node_id']);
        $this->assertNull($out['prefill']['realms_id']);
        $this->assertNull($out['prefill']['spell_id']);
        $this->assertSame('GoneSpell', $out['prefill']['spell_name']);
        $this->assertSame('img:tag', $out['prefill']['image']);
        $this->assertSame('./run', $out['prefill']['startup']);
        $this->assertSame(2048, $out['prefill']['memory']);
        $this->assertFalse($out['prefill']['oom_killer']);
        $this->assertSame(25565, $out['prefill']['primary_port']);
        $this->assertEquals((object) [], $out['prefill']['variables']);
        $this->assertContains('spell_missing', $out['warnings']);
        $this->assertContains('owner_missing', $out['warnings']);
    }

    public function testToPrefillHandlesEmptyServerSection(): void
    {
        new App(false, false, true);

        $out = BackupServerSnapshot::toPrefill(['version' => 1]);
        $this->assertSame('', $out['prefill']['name']);
        $this->assertNull($out['prefill']['spell_id']);
        $this->assertNull($out['prefill']['primary_port']);
        $this->assertContains('spell_missing', $out['warnings']);
    }
}
