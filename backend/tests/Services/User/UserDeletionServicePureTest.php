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
use App\Services\User\UserDeletionService;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Pure pending-deletion decisions and mode constants (no DB deletes).
 */
class UserDeletionServicePureTest extends TestCase
{
    public function testModeConstants(): void
    {
        $this->assertSame('instant', UserDeletionService::MODE_INSTANT);
        $this->assertSame('delayed', UserDeletionService::MODE_DELAYED);
        $this->assertSame('after_services', UserDeletionService::MODE_AFTER_SERVICES);
    }

    public function testHasPendingDeletionWhenTimestampPresent(): void
    {
        $this->assertTrue(UserDeletionService::hasPendingDeletion([
            'deletion_requested_at' => '2025-01-15 12:00:00',
        ]));
        $this->assertTrue(UserDeletionService::hasPendingDeletion([
            'deletion_requested_at' => '1',
        ]));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function noPendingCases(): iterable
    {
        yield 'missing key' => [[]];
        yield 'null' => [['deletion_requested_at' => null]];
        yield 'empty string' => [['deletion_requested_at' => '']];
        yield 'false' => [['deletion_requested_at' => false]];
        yield 'zero' => [['deletion_requested_at' => 0]];
    }

    /**
     * @param array<string, mixed> $user
     */
    #[DataProvider('noPendingCases')]
    public function testHasPendingDeletionIsFalseWhenUnset(array $user): void
    {
        $this->assertFalse(UserDeletionService::hasPendingDeletion($user));
    }
}
