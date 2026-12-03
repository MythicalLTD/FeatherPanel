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

use PHPUnit\Framework\TestCase;
use App\Services\Spells\SpellSnapshot;
use App\Services\Spells\SpellVariableMerge;
use App\Services\Spells\SpellVersionService;

class SpellVariableMergeTest extends TestCase
{
    public function testUnchangedVariablesKeepServerValues(): void
    {
        $current = [$this->variable(1, 'SERVER_JARFILE', 'server.jar', 'required|string'), $this->variable(2, 'VERSION', 'latest', 'required|string')];
        $target = [$this->variable(0, 'SERVER_JARFILE', 'server.jar', 'required|string'), $this->variable(0, 'VERSION', 'latest', 'required|string')];
        $plan = SpellVariableMerge::plan($current, $target, [10 => [1 => 'paper.jar', 2 => '1.21.4']]);

        self::assertSame([], $plan['added']);
        self::assertSame([], $plan['removed']);
        self::assertSame(['SERVER_JARFILE', 'VERSION'], $plan['unchanged']);
        self::assertSame(['SERVER_JARFILE' => 'paper.jar', 'VERSION' => '1.21.4'], $plan['servers'][0]['keep']);
        self::assertSame([], $plan['servers'][0]['add']);
        self::assertSame(0, $plan['invalid_count']);
    }

    public function testChangedDefaultsDoNotOverwriteUserValues(): void
    {
        $current = [$this->variable(1, 'VERSION', 'latest')];
        $target = [$this->variable(0, 'VERSION', '1.21.4', '', ['description' => 'Minecraft version'])];
        $plan = SpellVariableMerge::plan($current, $target, [10 => [1 => '1.20.1']]);

        self::assertSame(['VERSION'], $plan['changed']);
        self::assertSame(['VERSION' => '1.20.1'], $plan['servers'][0]['keep']);
    }

    public function testNewVariablesStartWithTheirDefault(): void
    {
        $current = [$this->variable(1, 'VERSION', 'latest')];
        $target = [$this->variable(0, 'VERSION', 'latest'), $this->variable(0, 'BUILD_NUMBER', 'latest')];
        $plan = SpellVariableMerge::plan($current, $target, [10 => [1 => '1.20.1'], 11 => [1 => '1.21']]);

        self::assertSame(['BUILD_NUMBER'], $plan['added']);
        foreach ($plan['servers'] as $server) {
            self::assertSame(['BUILD_NUMBER' => 'latest'], $server['add']);
        }
        self::assertSame('1.21', $plan['servers'][1]['keep']['VERSION']);
    }

    public function testMissingServerRowFallsBackToDefault(): void
    {
        $current = [$this->variable(1, 'VERSION', 'latest'), $this->variable(2, 'EULA', 'true')];
        $plan = SpellVariableMerge::plan($current, $current, [10 => [1 => '1.20.1']]);

        self::assertSame(['VERSION' => '1.20.1'], $plan['servers'][0]['keep']);
        self::assertSame(['EULA' => 'true'], $plan['servers'][0]['add']);
    }

    public function testRemovedVariablesReportTheValuesServersHad(): void
    {
        $current = [$this->variable(1, 'VERSION', 'latest'), $this->variable(2, 'DL_PATH', '')];
        $target = [$this->variable(0, 'VERSION', 'latest')];
        $plan = SpellVariableMerge::plan($current, $target, [10 => [1 => '1.20.1', 2 => 'https://example.com/a.jar'], 11 => [1 => 'latest']]);

        self::assertSame(['DL_PATH'], $plan['removed']);
        self::assertSame(['DL_PATH' => 'https://example.com/a.jar'], $plan['servers'][0]['removed']);
        self::assertSame([], $plan['servers'][1]['removed']);
    }

    public function testStricterRulesFlagValuesThatNoLongerPass(): void
    {
        $current = [$this->variable(1, 'MAX_PLAYERS', '20', 'required|string'), $this->variable(2, 'MOTD', 'hi', 'required|string')];
        $target = [$this->variable(0, 'MAX_PLAYERS', '20', 'required|integer|max:100'), $this->variable(0, 'MOTD', 'hi', 'required|string')];
        $plan = SpellVariableMerge::plan($current, $target, [
            10 => [1 => '50', 2 => 'x'],
            11 => [1 => 'lots', 2 => 'y'],
            12 => [1 => '500', 2 => 'z'],
        ], [10 => 'A', 11 => 'B', 12 => 'C']);

        self::assertSame(['MAX_PLAYERS'], $plan['rules_changed']);
        self::assertSame([], $plan['servers'][0]['invalid']);
        self::assertSame('MAX_PLAYERS', $plan['servers'][1]['invalid'][0]['env_variable']);
        self::assertSame('lots', $plan['servers'][1]['invalid'][0]['value']);
        self::assertSame('500', $plan['servers'][2]['invalid'][0]['value']);
        self::assertSame('C', $plan['servers'][2]['name']);
        self::assertSame(2, $plan['invalid_count']);
        // The value is still kept: the admin decides what to do with it.
        self::assertSame('lots', $plan['servers'][1]['keep']['MAX_PLAYERS']);
    }

    public function testUnchangedRulesAreNotRevalidated(): void
    {
        $current = [$this->variable(1, 'MAX_PLAYERS', '20', 'required|integer')];
        $plan = SpellVariableMerge::plan($current, $current, [10 => [1 => 'legacy']]);

        self::assertSame(0, $plan['invalid_count']);
    }

    public function testSnapshotDiffIgnoresEncodingAndOrder(): void
    {
        $spell = ['name' => 'Paper', 'docker_images' => '{"Java 21":"ghcr.io/y:java_21"}', 'config_files' => '"{\"server.properties\":{\"parser\":\"properties\"}}"', 'script_is_privileged' => 1];
        $a = SpellSnapshot::fromRows($spell, [$this->variable(1, 'A'), $this->variable(2, 'B')]);
        $b = SpellSnapshot::fromRows(
            ['name' => 'Paper', 'docker_images' => ['Java 21' => 'ghcr.io/y:java_21'], 'config_files' => ['server.properties' => ['parser' => 'properties']], 'script_is_privileged' => true],
            [$this->variable(5, 'B'), $this->variable(4, 'A')]
        );

        self::assertTrue(SpellSnapshot::isEmptyDiff(SpellSnapshot::diff($a, $b)));
        self::assertSame(SpellSnapshot::hash($a), SpellSnapshot::hash($b));
    }

    public function testSnapshotDiffReportsFieldsAndVariables(): void
    {
        $a = SpellSnapshot::fromRows(['startup' => 'java -jar a.jar', 'script_install' => 'echo 1'], [$this->variable(1, 'A'), $this->variable(2, 'B', '', 'string')]);
        $b = SpellSnapshot::fromRows(['startup' => 'java -jar b.jar', 'script_install' => 'echo 1'], [$this->variable(1, 'A'), $this->variable(2, 'B', '', 'integer'), $this->variable(3, 'C')]);
        $diff = SpellSnapshot::diff($a, $b);

        self::assertSame(['startup'], array_column($diff['fields'], 'field'));
        self::assertSame(['C'], array_column($diff['variables']['added'], 'env_variable'));
        self::assertSame('B', $diff['variables']['changed'][0]['env_variable']);
        self::assertSame(['before' => 'string', 'after' => 'integer'], $diff['variables']['changed'][0]['changes']['rules']);
        self::assertSame('startup, 1 variable added, 1 variable changed', SpellSnapshot::summarize($diff));
    }

    public function testUpdateKeepsLocalNameAndStillOfferedDefaultImage(): void
    {
        $current = SpellSnapshot::fromRows([
            'name' => 'My Paper', 'author' => 'me', 'startup' => 'old',
            'docker_images' => ['Java 17' => 'img:17', 'Java 21' => 'img:21'], 'default_docker_image' => 'img:17',
        ], [$this->variable(1, 'A')]);
        $upstream = SpellSnapshot::fromRows([
            'name' => 'Paper', 'author' => 'upstream', 'startup' => 'new',
            'docker_images' => ['Java 17' => 'img:17', 'Java 25' => 'img:25'], 'default_docker_image' => null,
        ], [$this->variable(0, 'A'), $this->variable(0, 'B')]);
        $target = SpellVersionService::targetSnapshot($current, $upstream);

        self::assertSame('My Paper', $target['spell']['name']);
        self::assertSame('me', $target['spell']['author']);
        self::assertSame('new', $target['spell']['startup']);
        self::assertSame('img:17', $target['spell']['default_docker_image']);
        self::assertCount(2, $target['variables']);

        $dropped = SpellVersionService::targetSnapshot(
            SpellSnapshot::fromRows(['docker_images' => ['Java 8' => 'img:8'], 'default_docker_image' => 'img:8'], []),
            SpellSnapshot::fromRows(['docker_images' => ['Java 21' => 'img:21']], [])
        );
        self::assertNull($dropped['spell']['default_docker_image']);
    }

    public function testVariableNamesMatchIgnoringSurroundingSpaces(): void
    {
        $current = [$this->variable(7, ' VERSION', 'latest')];
        $target = [$this->variable(0, 'VERSION', 'latest')];
        $plan = SpellVariableMerge::plan($current, $target, [1 => [7 => 'my-build']], [1 => 'SMP']);

        self::assertSame([], $plan['added']);
        self::assertSame([], $plan['removed']);
        self::assertSame(['VERSION' => 'my-build'], $plan['servers'][0]['keep']);
    }

    public function testInheritanceOnlyEditChangesTheSnapshot(): void
    {
        $a = SpellSnapshot::fromRows(['startup' => 'java', 'config_from' => null], []);
        $b = SpellSnapshot::fromRows(['startup' => 'java', 'config_from' => '4'], []);

        self::assertNotSame(SpellSnapshot::hash($a), SpellSnapshot::hash($b));
        self::assertSame(['config_from'], array_column(SpellSnapshot::diff($a, $b)['fields'], 'field'));
        self::assertSame(4, $b['spell']['config_from']);
    }

    public function testSnapshotsWithoutInheritanceLinksAreNotCompared(): void
    {
        $stored = SpellSnapshot::fromRows(['startup' => 'java', 'config_from' => 4, 'copy_script_from' => 5], []);
        $fromEgg = SpellSnapshot::fromRows(['startup' => 'java'], []);

        self::assertFalse(array_key_exists('config_from', $fromEgg['spell']));
        self::assertTrue(SpellSnapshot::isEmptyDiff(SpellSnapshot::diff($fromEgg, $stored)));
    }

    private function variable(int $id, string $env, string $default = '', string $rules = '', array $extra = []): array
    {
        return $extra + [
            'id' => $id,
            'name' => $env,
            'description' => '',
            'env_variable' => $env,
            'default_value' => $default,
            'user_viewable' => 1,
            'user_editable' => 1,
            'rules' => $rules,
            'field_type' => 'text',
        ];
    }
}
