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

namespace App\Tests\Services\User;

use PHPUnit\Framework\TestCase;
use App\Services\User\UserOverviewService;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Pure counter catalog helpers (no overview DB queries).
 */
class UserOverviewServicePureTest extends TestCase
{
    public function testCounterKeysAreStableAndNonEmpty(): void
    {
        $keys = UserOverviewService::counterKeys();

        $this->assertNotEmpty($keys);
        $this->assertSame($keys, array_values(array_unique($keys)));
        $this->assertContains('servers_owned', $keys);
        $this->assertContains('vds_owned', $keys);
        $this->assertContains('webspaces_owned', $keys);
        $this->assertContains('api_keys', $keys);
        $this->assertContains('data_exports', $keys);
        $this->assertNotContains('sessions', $keys);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function bindTypeCases(): iterable
    {
        yield 'servers owned by id' => ['servers_owned', 'id'];
        yield 'servers subuser by id' => ['servers_subuser', 'id'];
        yield 'vds owned by uuid' => ['vds_owned', 'uuid'];
        yield 'api keys by uuid' => ['api_keys', 'uuid'];
        yield 'ssh keys by id' => ['ssh_keys', 'id'];
        yield 'tickets by uuid' => ['tickets', 'uuid'];
        yield 'notifications by id' => ['notifications_unread', 'id'];
    }

    #[DataProvider('bindTypeCases')]
    public function testCounterBindType(string $key, string $expected): void
    {
        $this->assertSame($expected, UserOverviewService::counterBindType($key));
    }

    public function testCounterBindTypeUnknownKey(): void
    {
        $this->assertNull(UserOverviewService::counterBindType('not_a_counter'));
        $this->assertNull(UserOverviewService::counterBindType(''));
        $this->assertNull(UserOverviewService::counterBindType('sessions'));
    }

    public function testEveryCounterKeyHasBindType(): void
    {
        foreach (UserOverviewService::counterKeys() as $key) {
            $bind = UserOverviewService::counterBindType($key);
            $this->assertContains($bind, ['id', 'uuid'], $key);
        }
    }
}
