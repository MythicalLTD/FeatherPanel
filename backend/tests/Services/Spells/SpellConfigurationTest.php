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
use App\Services\Spells\SpellConfiguration;

/**
 * Pure SpellConfiguration edges beyond SpellEggCompatibilityTest smoke cases.
 */
class SpellConfigurationTest extends TestCase
{
    public function testFilesSkipsInvalidEntriesAndAcceptsObjectShapes(): void
    {
        $configs = (object) [
            'ok.properties' => (object) [
                'parser' => 'properties',
                'find' => (object) [
                    'motd' => '{{env.MOTD}}',
                    'address' => (object) ['127.0.0.1' => '{{server.build.default.ip}}'],
                ],
            ],
            'no-find.yml' => ['parser' => 'yaml'],
            'bad-find.yml' => ['find' => 'string'],
        ];

        $files = SpellConfiguration::files($configs, static function (string $value): string {
            return str_replace(
                ['{{env.MOTD}}', '{{server.build.default.ip}}'],
                ['Hello', '0.0.0.0'],
                $value
            );
        });

        $this->assertCount(1, $files);
        $this->assertSame('ok.properties', $files[0]['file']);
        $this->assertSame('properties', $files[0]['parser']);
        $this->assertArrayNotHasKey('find', $files[0]);
        $this->assertSame([
            ['match' => 'motd', 'replace_with' => 'Hello'],
            ['match' => 'address', 'if_value' => '127.0.0.1', 'replace_with' => '0.0.0.0'],
        ], $files[0]['replace']);
    }

    public function testFilesRecursesNestedReplaceValues(): void
    {
        // List values use replaceValue recursion; assoc maps become if_value conditions.
        $files = SpellConfiguration::files([
            'nested.json' => [
                'parser' => 'json',
                'find' => [
                    'ports' => [25565, '{{env.PORT}}'],
                    'meta' => (object) [
                        'prod' => (object) ['label' => '{{env.LABEL}}', 'n' => 2],
                    ],
                ],
            ],
        ], static fn (string $v): string => str_replace(
            ['{{env.LABEL}}', '{{env.PORT}}'],
            ['Prod', '25566'],
            $v
        ));

        $this->assertSame([25565, '25566'], $files[0]['replace'][0]['replace_with']);
        $this->assertSame('meta', $files[0]['replace'][1]['match']);
        $this->assertSame('prod', $files[0]['replace'][1]['if_value']);
        $replaced = $files[0]['replace'][1]['replace_with'];
        $this->assertSame('Prod', $replaced->label);
        $this->assertSame(2, $replaced->n);
    }

    public function testStopAcceptsStructuredPayloadAndDefaults(): void
    {
        $this->assertSame(['type' => 'command', 'value' => 'end'], SpellConfiguration::stop([
            'type' => 'command',
            'value' => 'end',
        ]));
        $this->assertSame(['type' => 'signal', 'value' => 15], SpellConfiguration::stop([
            'type' => 'signal',
            'value' => 15,
        ]));
        $this->assertSame(['type' => 'command', 'value' => 'stop'], SpellConfiguration::stop(null));
        $this->assertSame(['type' => 'command', 'value' => 'stop'], SpellConfiguration::stop(['type' => 'command']));
        $this->assertSame(['type' => 'signal', 'value' => 'TERM'], SpellConfiguration::stop('^term'));
    }

    public function testPlaceholdersResolveServerEnvAndLeaveOthers(): void
    {
        $server = [
            'uuid' => 'abc',
            'memory' => 1024,
            'swap' => 0,
            'io' => 500,
            'cpu' => 200,
            'threads' => null,
            'disk' => 2048,
            'image' => 'java:21',
            'oom_disabled' => true,
            'skip_scripts' => true,
            'suspended' => true,
        ];
        $allocation = ['ip' => '10.0.0.2', 'port' => 25565];
        $env = ['TOKEN' => 'secret', 'NESTED' => 'x'];

        $out = SpellConfiguration::placeholders(
            implode('|', [
                '{{server.uuid}}',
                '{{server.build.memory}}',
                '{{server.build.default.port}}',
                '{{server.build.env.TOKEN}}',
                '{{server.service.skip_scripts}}',
                '{{server.suspended}}',
                '{{env.TOKEN}}',
                '{{env.MISSING}}',
                '{{config.docker.interface}}',
                '{{unknown.key}}',
                '{{server.build.missing}}',
            ]),
            $server,
            $allocation,
            $env
        );

        $this->assertSame(
            'abc|1024|25565|secret|1|1|secret||{{config.docker.network.interface}}|{{unknown.key}}|',
            $out
        );
    }
}
