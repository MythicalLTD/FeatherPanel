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

namespace App\Tests\Vm;

use App\Chat\VmInstance;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Dedicated isSystem flag checks (SystemServersTest covers conversion paths).
 */
class VmInstanceIsSystemPureTest extends TestCase
{
    /**
     * @return iterable<string, array{?array<string, mixed>, bool}>
     */
    public static function cases(): iterable
    {
        yield 'null' => [null, false];
        yield 'missing' => [[], false];
        yield 'zero' => [['is_system' => 0], false];
        yield 'string zero' => [['is_system' => '0'], false];
        yield 'one' => [['is_system' => 1], true];
        yield 'string one' => [['is_system' => '1'], true];
        yield 'true bool coerces to 1' => [['is_system' => true], true];
        yield 'two is not system' => [['is_system' => 2], false];
    }

    #[DataProvider('cases')]
    public function testIsSystem(?array $instance, bool $expected): void
    {
        $this->assertSame($expected, VmInstance::isSystem($instance));
    }
}
