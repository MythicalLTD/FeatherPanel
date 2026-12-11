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
use App\Chat\SpellConfigurationOverride;
use App\Services\Spells\SpellConfigurationResolver;

/**
 * Scope matching and deterministic merge order of spell configurations (no database).
 */
class SpellConfigurationResolverTest extends TestCase
{
    private const CONTEXT = ['realm_id' => 2, 'spell_id' => 7, 'location_id' => 3, 'node_id' => 11];

    public function testEmptyScopesMatchEverythingAndEverySetScopeMustMatch(): void
    {
        $this->assertTrue(SpellConfigurationResolver::matches($this->config(1), self::CONTEXT));
        $this->assertTrue(SpellConfigurationResolver::matches($this->config(1, ['spell_ids' => [7, 8]]), self::CONTEXT));
        $this->assertTrue(SpellConfigurationResolver::matches($this->config(1, ['spell_ids' => [7], 'node_ids' => [11], 'realm_ids' => [2], 'location_ids' => [3]]), self::CONTEXT));
        $this->assertFalse(SpellConfigurationResolver::matches($this->config(1, ['spell_ids' => [7], 'node_ids' => [12]]), self::CONTEXT));
        $this->assertFalse(SpellConfigurationResolver::matches($this->config(1, ['location_ids' => [4]]), self::CONTEXT));
        $this->assertFalse(SpellConfigurationResolver::matches($this->config(1, ['enabled' => false]), self::CONTEXT));
    }

    public function testMatchingIsOrderedByPriorityThenId(): void
    {
        $configs = [
            $this->config(5, ['priority' => 10]),
            $this->config(2, ['priority' => 10]),
            $this->config(9, ['priority' => -1]),
            $this->config(3, ['priority' => 0, 'node_ids' => [99]]),
        ];
        $ids = array_map(static fn ($c) => $c['id'], SpellConfigurationResolver::matching($configs, self::CONTEXT));
        $this->assertSame([9, 2, 5], $ids);
        // Input order never changes the result.
        $ids = array_map(static fn ($c) => $c['id'], SpellConfigurationResolver::matching(array_reverse($configs), self::CONTEXT));
        $this->assertSame([9, 2, 5], $ids);
    }

    public function testNoConfigurationsLeaveTheSpellUntouched(): void
    {
        $spell = $this->spell();
        $result = SpellConfigurationResolver::apply($spell, []);
        $this->assertSame($spell, $result['spell']);
        $this->assertSame([], $result['environment']);
        $this->assertNull($result['startup']);
        $this->assertNull($result['docker_image']);
        $this->assertSame([], $result['applied']);
    }

    public function testOverridesMergeInPriorityOrder(): void
    {
        $low = $this->config(1, [
            'priority' => 0,
            'config_files' => json_decode('{"server.properties":{"find":{"server-port":"{{server.build.default.port}}","motd":"Low"}},"extra.yml":{"parser":"yaml","find":{"a":"1"}}}'),
            'config_startup' => json_decode('{"done":["Low done"]}'),
            'environment_overrides' => json_decode('{"MAX_PLAYERS":"10","REMOVE_ME":"x"}'),
            'startup_override' => 'java -jar low.jar',
            'docker_image_override' => 'ghcr.io/low:1',
            'config_stop' => 'end',
        ]);
        $high = $this->config(2, [
            'priority' => 5,
            'config_files' => json_decode('{"server.properties":{"find":{"motd":"High","enable-query":"true"}},"extra.yml":null}'),
            'config_startup' => json_decode('{"done":["High done"]}'),
            'environment_overrides' => json_decode('{"MAX_PLAYERS":"50","REMOVE_ME":null}'),
            'features_override' => ['eula', 'java_version'],
            'docker_image_override' => 'ghcr.io/high:2',
        ]);
        $result = SpellConfigurationResolver::apply($this->spell(), SpellConfigurationResolver::matching([$high, $low], self::CONTEXT));

        $files = json_decode($result['spell']['config_files'], true);
        $this->assertSame([
            'server.properties' => ['parser' => 'properties', 'find' => ['server-port' => '{{server.build.default.port}}', 'level-name' => 'world', 'motd' => 'High', 'enable-query' => 'true']],
        ], $files);
        // Lists are replaced, not merged by index.
        $this->assertSame(['done' => ['High done'], 'user_interaction' => []], json_decode($result['spell']['config_startup'], true));
        // Untouched fields keep their stored value.
        $this->assertSame($this->spell()['config_logs'], $result['spell']['config_logs']);
        $this->assertSame('end', $result['spell']['config_stop']);
        $this->assertSame('["eula","java_version"]', $result['spell']['features']);
        $this->assertSame(['MAX_PLAYERS' => '50'], $result['environment']);
        $this->assertSame('java -jar low.jar', $result['startup']);
        $this->assertSame('ghcr.io/high:2', $result['docker_image']);
        $this->assertSame([1, 2], array_column($result['applied'], 'id'));
    }

    public function testEmptyObjectsStayObjects(): void
    {
        $merged = SpellConfigurationResolver::mergeJson(json_decode('[]'), json_decode('{"file.json":{"parser":"json","find":{}}}'));
        $this->assertSame('{"file.json":{"parser":"json","find":{}}}', json_encode($merged));
    }

    public function testIdListNormalizes(): void
    {
        $this->assertSame([1, 4, 9], SpellConfigurationOverride::idList('[9,"4",1,4,-2,"x",0]'));
        $this->assertSame([], SpellConfigurationOverride::idList(null));
    }

    /**
     * @return array<string, mixed>
     */
    private function spell(): array
    {
        return [
            'id' => 7,
            'realm_id' => 2,
            'config_files' => '{"server.properties":{"parser":"properties","find":{"server-port":"{{server.build.default.port}}","level-name":"world"}}}',
            'config_startup' => '{"done":["Base done"],"user_interaction":[]}',
            'config_logs' => '{}',
            'config_stop' => 'stop',
            'features' => '["eula"]',
            'startup' => 'java -jar server.jar',
        ];
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private function config(int $id, array $overrides = []): array
    {
        return $overrides + [
            'id' => $id,
            'uuid' => 'cfg-' . $id,
            'name' => 'Config ' . $id,
            'priority' => 0,
            'enabled' => true,
            'realm_ids' => [],
            'spell_ids' => [],
            'location_ids' => [],
            'node_ids' => [],
            'config_files' => null,
            'config_startup' => null,
            'config_logs' => null,
            'config_stop' => null,
            'startup_override' => null,
            'docker_image_override' => null,
            'environment_overrides' => null,
            'features_override' => null,
        ];
    }
}
