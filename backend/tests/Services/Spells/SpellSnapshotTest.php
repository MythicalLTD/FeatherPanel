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

namespace App\Tests\Services\Spells;

use PHPUnit\Framework\TestCase;
use App\Services\Spells\SpellSnapshot;

/**
 * Pure snapshot helpers beyond the merge-focused coverage in SpellVariableMergeTest.
 */
class SpellSnapshotTest extends TestCase
{
    public function testNormalizeVariablesSkipsJunkAndDuplicates(): void
    {
        $vars = SpellSnapshot::normalizeVariables([
            'not-an-array',
            ['env_variable' => '  ', 'name' => 'empty'],
            ['env_variable' => ' FOO ', 'user_viewable' => 'true', 'user_editable' => 1, 'field_type' => 'NUMBER'],
            ['env_variable' => 'FOO', 'name' => 'second', 'rules' => 'required'],
            ['env_variable' => 'BAR', 'name' => '', 'field_type' => 'weird', 'description' => null],
        ]);

        $this->assertCount(2, $vars);
        $this->assertSame('FOO', $vars[0]['env_variable']);
        $this->assertSame('FOO', $vars[0]['name'], 'missing name falls back to env');
        $this->assertTrue($vars[0]['user_viewable']);
        $this->assertTrue($vars[0]['user_editable']);
        $this->assertSame('number', $vars[0]['field_type']);
        $this->assertSame('', $vars[1]['name'], 'explicit empty name is kept');
        $this->assertSame('text', $vars[1]['field_type']);
        $this->assertSame('', $vars[1]['description']);
    }

    public function testNormalizeFieldAndToColumnRoundTrip(): void
    {
        $this->assertTrue(SpellSnapshot::normalizeField('script_is_privileged', '1'));
        $this->assertFalse(SpellSnapshot::normalizeField('force_outgoing_ip', null));
        $this->assertSame(['a' => 1], SpellSnapshot::normalizeField('docker_images', '{"a":1}'));
        $this->assertNull(SpellSnapshot::normalizeField('features', '[]'));
        $this->assertNull(SpellSnapshot::normalizeField('features', ''));
        $this->assertSame('not-json', SpellSnapshot::normalizeField('config_files', 'not-json'));
        $this->assertSame(4, SpellSnapshot::normalizeField('config_from', '4'));
        $this->assertNull(SpellSnapshot::normalizeField('copy_script_from', 0));
        $this->assertNull(SpellSnapshot::normalizeField('name', ''));
        $this->assertSame('{"x":1}', SpellSnapshot::normalizeField('startup', ['x' => 1]));

        $this->assertSame(1, SpellSnapshot::toColumn('script_is_privileged', true));
        $this->assertSame(0, SpellSnapshot::toColumn('force_outgoing_ip', false));
        $this->assertNull(SpellSnapshot::toColumn('features', null));
        $this->assertNull(SpellSnapshot::toColumn('features', []));
        $this->assertSame('{"a":1}', SpellSnapshot::toColumn('docker_images', ['a' => 1]));
        $this->assertSame('keep', SpellSnapshot::toColumn('startup', 'keep'));
    }

    public function testFromRowsOmitsMissingInheritanceAndDecodesNestedJson(): void
    {
        $snap = SpellSnapshot::fromRows([
            'name' => 'Paper',
            'author' => 'me',
            'startup' => 'java',
            'config_files' => '"{\"server.properties\":{\"parser\":\"properties\"}}"',
            'script_is_privileged' => 0,
        ], [['env_variable' => 'A', 'name' => 'A']]);

        $this->assertArrayNotHasKey('config_from', $snap['spell']);
        $this->assertArrayNotHasKey('copy_script_from', $snap['spell']);
        $this->assertSame(['server.properties' => ['parser' => 'properties']], $snap['spell']['config_files']);
        $this->assertFalse($snap['spell']['script_is_privileged']);
    }

    public function testHashUpdatableOnlyIgnoresLocalIdentity(): void
    {
        $a = SpellSnapshot::fromRows([
            'name' => 'Local A', 'author' => 'me', 'startup' => 'java', 'update_url' => 'https://a',
        ], []);
        $b = SpellSnapshot::fromRows([
            'name' => 'Local B', 'author' => 'other', 'startup' => 'java', 'update_url' => 'https://b',
        ], []);

        $this->assertNotSame(SpellSnapshot::hash($a), SpellSnapshot::hash($b));
        $this->assertSame(SpellSnapshot::hash($a, true), SpellSnapshot::hash($b, true));
    }

    public function testDiffRemovedVariablesAndEmptySummarize(): void
    {
        $from = SpellSnapshot::fromRows(['startup' => 'java'], [
            ['env_variable' => 'KEEP', 'name' => 'Keep'],
            ['env_variable' => 'GONE', 'name' => 'Gone'],
        ]);
        $to = SpellSnapshot::fromRows(['startup' => 'java'], [
            ['env_variable' => 'KEEP', 'name' => 'Keep'],
        ]);
        $diff = SpellSnapshot::diff($from, $to);

        $this->assertSame(['GONE'], array_column($diff['variables']['removed'], 'env_variable'));
        $this->assertSame('1 variable removed', SpellSnapshot::summarize($diff));
        $this->assertFalse(SpellSnapshot::isEmptyDiff($diff));

        $same = SpellSnapshot::diff($to, $to);
        $this->assertTrue(SpellSnapshot::isEmptyDiff($same));
        $this->assertSame('no changes', SpellSnapshot::summarize($same));
    }

    public function testUpdatableDiffSkipsIdentityFields(): void
    {
        $from = SpellSnapshot::fromRows(['name' => 'A', 'startup' => 'old'], []);
        $to = SpellSnapshot::fromRows(['name' => 'B', 'startup' => 'new'], []);
        $diff = SpellSnapshot::diff($from, $to, true);

        $this->assertSame(['startup'], array_column($diff['fields'], 'field'));
    }

    public function testIndexVariablesKeepsFirstOccurrence(): void
    {
        $indexed = SpellSnapshot::indexVariables([
            ['env_variable' => 'A', 'name' => 'first'],
            ['env_variable' => '', 'name' => 'skip'],
            ['env_variable' => 'A', 'name' => 'second'],
            ['env_variable' => 'B', 'name' => 'bee'],
        ]);

        $this->assertSame(['A', 'B'], array_keys($indexed));
        $this->assertSame('first', $indexed['A']['name']);
    }
}
