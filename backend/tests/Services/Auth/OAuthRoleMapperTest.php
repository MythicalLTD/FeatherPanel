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

namespace App\Tests\Services\Auth;

use PHPUnit\Framework\TestCase;
use App\Services\Auth\OAuthRoleMapper;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Pure tests for claimValues / match only — apply() is intentionally skipped (DB / App).
 */
class OAuthRoleMapperTest extends TestCase
{
    public function testClaimValuesEmptyPathOrMissing(): void
    {
        $this->assertSame([], OAuthRoleMapper::claimValues(['a' => '1'], ''));
        $this->assertSame([], OAuthRoleMapper::claimValues(['a' => '1'], '   '));
        $this->assertSame([], OAuthRoleMapper::claimValues(['a' => '1'], 'missing'));
        $this->assertSame([], OAuthRoleMapper::claimValues(['a' => '1'], 'a.b'));
    }

    public function testClaimValuesPrefersExactDottedKeyOverNestedWalk(): void
    {
        $claims = [
            'realm_access.roles' => 'literal-wins',
            'realm_access' => ['roles' => ['nested']],
        ];
        $this->assertSame(['literal-wins'], OAuthRoleMapper::claimValues($claims, 'realm_access.roles'));
    }

    public function testClaimValuesWalksNestedObjects(): void
    {
        $claims = [
            'realm_access' => [
                'roles' => ['panel-admin', 'viewer'],
            ],
        ];
        $this->assertSame(['panel-admin', 'viewer'], OAuthRoleMapper::claimValues($claims, 'realm_access.roles'));
    }

    public function testClaimValuesWalksListsOfObjects(): void
    {
        $claims = [
            'teams' => [
                ['name' => 'alpha'],
                ['name' => 'beta'],
                ['other' => 'skip'],
            ],
        ];
        $this->assertSame(['alpha', 'beta'], OAuthRoleMapper::claimValues($claims, 'teams.name'));
    }

    /**
     * @return iterable<string, array{mixed, list<string>}>
     */
    public static function flattenCases(): iterable
    {
        yield 'string' => ['admin', ['admin']];
        yield 'empty string ignored' => ['', []];
        yield 'int' => [42, ['42']];
        yield 'float' => [1.5, ['1.5']];
        yield 'bool true' => [true, ['true']];
        yield 'bool false' => [false, ['false']];
        yield 'list of scalars' => [['a', 2, false], ['a', '2', 'false']];
        yield 'assoc array not flattened' => [['role' => 'x'], []];
    }

    #[DataProvider('flattenCases')]
    public function testClaimValuesFlattensScalars(mixed $value, array $expected): void
    {
        $this->assertSame($expected, OAuthRoleMapper::claimValues(['claim' => $value], 'claim'));
    }

    public function testClaimValuesDedupesOnNestedWalkOnly(): void
    {
        // Exact top-level key returns flatten() without unique.
        $this->assertSame(['a', 'a', 'a'], OAuthRoleMapper::claimValues(['g' => ['a', 'a', 'a']], 'g'));
        // Nested walk path applies array_unique.
        $this->assertSame(
            ['a'],
            OAuthRoleMapper::claimValues(['outer' => ['g' => ['a', 'a', 'a']]], 'outer.g')
        );
    }

    public function testClaimValuesRespectsMaxDepth(): void
    {
        $segments = array_fill(0, OAuthRoleMapper::MAX_DEPTH + 1, 'a');
        $path = implode('.', $segments);
        $nested = ['a' => 'leaf'];
        for ($i = 0; $i < OAuthRoleMapper::MAX_DEPTH + 1; ++$i) {
            $nested = ['a' => $nested];
        }
        $this->assertSame([], OAuthRoleMapper::claimValues($nested, $path));
    }

    public function testMatchReturnsFirstEnabledMatchingRule(): void
    {
        $rules = [
            $this->rule(1, 'groups', 'ops', false, 'discord'),
            $this->rule(2, 'groups', 'admins', true, 'discord'),
            $this->rule(3, 'groups', 'admins', true, 'discord'),
        ];
        $matched = OAuthRoleMapper::match('discord', ['groups' => ['admins', 'users']], $rules);
        $this->assertNotNull($matched);
        $this->assertSame(2, $matched['id']);
    }

    public function testMatchWildcardClaimValue(): void
    {
        $rules = [$this->rule(9, 'email', '*', true, 'oidc')];
        $matched = OAuthRoleMapper::match('oidc', ['email' => 'a@b.test'], $rules);
        $this->assertSame(9, $matched['id']);
    }

    public function testMatchProviderStarAndMismatch(): void
    {
        $star = [$this->rule(1, 'role', 'admin', true, '*')];
        $this->assertSame(1, OAuthRoleMapper::match('github', ['role' => 'admin'], $star)['id']);

        $other = [$this->rule(2, 'role', 'admin', true, 'discord')];
        $this->assertNull(OAuthRoleMapper::match('github', ['role' => 'admin'], $other));
    }

    public function testMatchSkipsDisabledEmptyOrNonMatching(): void
    {
        $rules = [
            $this->rule(1, 'groups', 'admins', false, 'discord'),
            $this->rule(2, 'missing', 'x', true, 'discord'),
            $this->rule(3, 'groups', 'other', true, 'discord'),
        ];
        $this->assertNull(OAuthRoleMapper::match('discord', ['groups' => ['admins']], $rules));
    }

    public function testMatchExactClaimValueMustBeInList(): void
    {
        $rules = [$this->rule(1, 'groups', 'panel-admin', true, 'keycloak')];
        $claims = ['groups' => ['panel-admin', 'offline_access']];
        $this->assertSame(1, OAuthRoleMapper::match('keycloak', $claims, $rules)['id']);
        $this->assertNull(OAuthRoleMapper::match('keycloak', ['groups' => ['viewer']], $rules));
    }

    /**
     * @return array<string, mixed>
     */
    private function rule(int $id, string $claimKey, string $claimValue, bool $enabled, string $provider): array
    {
        return [
            'id' => $id,
            'claim_key' => $claimKey,
            'claim_value' => $claimValue,
            'enabled' => $enabled,
            'provider' => $provider,
            'role_id' => 10 + $id,
            'sync_on_login' => true,
        ];
    }
}
