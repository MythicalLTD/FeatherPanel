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

namespace App\Tests\Services\Vm;

use App\Services\Vm\VdsReauth;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Pure method / action-list helpers for VDS reauth (config/HTTP skipped).
 */
class VdsReauthPureTest extends TestCase
{
    public function testModesConstant(): void
    {
        $this->assertSame(['off', 'password', '2fa_or_password'], VdsReauth::MODES);
    }

    public function testParseActions(): void
    {
        $this->assertSame(
            ['reinstall', 'rollback', 'restore'],
            VdsReauth::parseActions('reinstall, rollback ,RESTORE')
        );
        $this->assertSame([], VdsReauth::parseActions(' , , '));
        $this->assertSame(['wipe'], VdsReauth::parseActions('WIPE'));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, ?string}>
     */
    public static function methodCases(): iterable
    {
        yield 'password mode with password' => [
            ['password' => 'hash', 'two_fa_enabled' => 'false'],
            'password',
            'password',
        ];
        yield 'password mode prefers password over 2fa' => [
            ['password' => 'hash', 'two_fa_enabled' => 'true', 'two_fa_key' => 'secret'],
            'password',
            'password',
        ];
        yield 'password mode falls back to 2fa' => [
            ['password' => '', 'two_fa_enabled' => 'true', 'two_fa_key' => 'secret'],
            'password',
            '2fa',
        ];
        yield '2fa_or_password prefers 2fa' => [
            ['password' => 'hash', 'two_fa_enabled' => 'true', 'two_fa_key' => 'secret'],
            '2fa_or_password',
            '2fa',
        ];
        yield '2fa_or_password without 2fa uses password' => [
            ['password' => 'hash', 'two_fa_enabled' => 'false'],
            '2fa_or_password',
            'password',
        ];
        yield 'oauth only' => [
            ['password' => '', 'two_fa_enabled' => 'false'],
            'password',
            null,
        ];
        yield '2fa enabled without key is not 2fa' => [
            ['password' => '', 'two_fa_enabled' => 'true', 'two_fa_key' => ''],
            '2fa_or_password',
            null,
        ];
    }

    /**
     * @param array<string, mixed> $user
     */
    #[DataProvider('methodCases')]
    public function testResolveMethod(array $user, string $mode, ?string $expected): void
    {
        $this->assertSame($expected, VdsReauth::resolveMethod($user, $mode));
    }
}
