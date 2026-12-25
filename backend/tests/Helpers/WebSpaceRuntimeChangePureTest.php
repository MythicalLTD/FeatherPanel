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
use App\Helpers\WebSpaceDaemonSync;
use App\Helpers\WebSpaceRuntimeChange;

class WebSpaceRuntimeChangePureTest extends TestCase
{
    private const NODE_20 = ['id' => 1, 'runtime' => 'node', 'startup' => 'node index.js', 'docker_image' => 'node:20', 'document_root' => ''];
    private const NEXT = ['id' => 2, 'runtime' => 'node', 'startup' => 'npm run start', 'docker_image' => 'node:22', 'document_root' => 'dist'];
    private const PHP = ['id' => 3, 'runtime' => 'php', 'startup' => '', 'docker_image' => 'php:8.3', 'document_root' => ''];
    private const LARAVEL = ['id' => 4, 'runtime' => 'php', 'startup' => 'php -S 0.0.0.0:80', 'docker_image' => 'php:8.4', 'document_root' => 'public'];

    public function testSwitchFollowsTheNewPlateAndDropsTheOwnCommand(): void
    {
        $space = ['webplate_id' => 1, 'startup' => 'node own.js', 'document_root' => ''];
        $result = WebSpaceRuntimeChange::apply($space, ['webplate_id' => 2], ['name' => 'x'], self::NODE_20, self::NEXT);

        self::assertNull($result['error']);
        self::assertSame(
            ['name' => 'x', 'webplate_id' => 2, 'image' => 'node:22', 'startup' => null, 'document_root' => 'dist'],
            $result['fields'],
        );
    }

    public function testSwitchKeepsAnOwnDocumentRootAndTakesAnExplicitCommand(): void
    {
        $space = ['webplate_id' => 1, 'startup' => null, 'document_root' => 'web'];
        $result = WebSpaceRuntimeChange::apply($space, ['webplate_id' => 2, 'startup' => ' npm run dev '], [], self::NODE_20, self::NEXT);

        self::assertSame(['webplate_id' => 2, 'image' => 'node:22', 'startup' => 'npm run dev'], $result['fields']);
    }

    public function testSwitchesTheNodeWouldRefuseAreRejected(): void
    {
        $node = ['webplate_id' => 1];
        self::assertSame('RUNTIME_FAMILY_MISMATCH', WebSpaceRuntimeChange::apply($node, ['webplate_id' => 3], [], self::NODE_20, self::PHP)['code']);
        self::assertSame('RUNTIME_FAMILY_MISMATCH', WebSpaceRuntimeChange::apply($node, ['webplate_id' => 5], [], self::NODE_20, ['id' => 5, 'runtime' => 'custom', 'startup' => 'x'])['code']);
        self::assertSame('WEBPLATE_STARTUP_REQUIRED', WebSpaceRuntimeChange::apply(['webplate_id' => 4], ['webplate_id' => 3], [], self::LARAVEL, self::PHP)['code']);
        self::assertNull(WebSpaceRuntimeChange::apply(['webplate_id' => 3], ['webplate_id' => 4], [], self::PHP, self::LARAVEL)['error']);
    }

    public function testStartupCommandRules(): void
    {
        $space = ['webplate_id' => 1, 'startup' => null];
        $apply = static fn (array $space, mixed $startup, array $plate): array => WebSpaceRuntimeChange::apply($space, ['startup' => $startup], [], $plate, null);

        self::assertSame(['startup' => 'node app.js'], $apply($space, ' node app.js ', self::NODE_20)['fields']);
        self::assertSame([], $apply($space, 'node index.js', self::NODE_20)['fields']);
        self::assertSame(['startup' => null], $apply(['webplate_id' => 1, 'startup' => 'node app.js'], '', self::NODE_20)['fields']);
        self::assertSame('WEBSPACE_STARTUP_INVALID', $apply($space, "node a.js\nrm x", self::NODE_20)['code']);
        self::assertSame('WEBSPACE_STARTUP_INVALID', $apply($space, ['a'], self::NODE_20)['code']);
        self::assertSame('WEBSPACE_STARTUP_INVALID', $apply($space, str_repeat('a', 2049), self::NODE_20)['code']);
        self::assertSame('STARTUP_NOT_SUPPORTED', $apply(['webplate_id' => 3], 'apache2', self::PHP)['code']);
    }

    public function testUnchangedValuesAreNotAChange(): void
    {
        $space = ['webplate_id' => 1, 'startup' => null];
        self::assertFalse(WebSpaceRuntimeChange::changesPlate($space, ['webplate_id' => '1']));
        self::assertFalse(WebSpaceRuntimeChange::changesStartup($space, ['startup' => '']));
        self::assertFalse(WebSpaceRuntimeChange::changesStartup($space, ['name' => 'x']));
        self::assertTrue(WebSpaceRuntimeChange::changesStartup($space, ['startup' => 'x']));
    }

    public function testOwnCommandReplacesTheOneOfThePlateForTheRecreateCheck(): void
    {
        $method = new ReflectionMethod(WebSpaceDaemonSync::class, 'withOwnStartup');
        $ref = ['startup' => 'node index.js', 'container_port' => 3000, 'docker_image' => 'node:20'];

        self::assertSame('node app.js', $method->invoke(null, $ref, ['startup' => 'node app.js'])['startup']);
        self::assertSame($ref, $method->invoke(null, $ref, ['startup' => null]));
    }
}
