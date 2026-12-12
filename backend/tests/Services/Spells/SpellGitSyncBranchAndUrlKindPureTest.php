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
use App\Chat\SpellGitRepository;
use App\Services\Spells\SpellGitSync;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Git URL kind / SSH host / branch validation without network or git.
 */
class SpellGitSyncBranchAndUrlKindPureTest extends TestCase
{
    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function urlKindCases(): iterable
    {
        yield 'https' => ['https://github.com/org/repo.git', 'http'];
        yield 'http' => ['http://git.example/repo', 'http'];
        yield 'ssh scheme' => ['ssh://git@github.com/org/repo.git', 'ssh'];
        yield 'scp style' => ['git@github.com:org/repo.git', 'ssh'];
        yield 'file' => ['file:///tmp/repo', 'local'];
        yield 'abs path' => ['/var/git/repo', 'local'];
        yield 'unsupported' => ['git://github.com/org/repo', null];
        yield 'empty' => ['', null];
    }

    #[DataProvider('urlKindCases')]
    public function testUrlKind(string $url, ?string $expected): void
    {
        $this->assertSame($expected, SpellGitSync::urlKind($url));
    }

    public function testSshHostExtraction(): void
    {
        $this->assertSame('github.com', SpellGitSync::sshHost('ssh://git@github.com/org/repo.git'));
        $this->assertSame('github.com', SpellGitSync::sshHost('git@github.com:org/repo.git'));
        $this->assertNull(SpellGitSync::sshHost('https://github.com/org/repo.git'));
        $this->assertNull(SpellGitSync::sshHost('not-a-url'));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function branchCases(): iterable
    {
        yield 'main' => ['main', true];
        yield 'feature slash' => ['feature/x-1', true];
        yield 'empty' => ['', false];
        yield 'leading dash' => ['-bad', false];
        yield 'leading slash' => ['/bad', false];
        yield 'trailing slash' => ['bad/', false];
        yield 'dot lock' => ['branch.lock', false];
        yield 'double dot' => ['a..b', false];
        yield 'double slash' => ['a//b', false];
        yield 'spaces' => ['has space', false];
    }

    #[DataProvider('branchCases')]
    public function testValidBranch(string $branch, bool $ok): void
    {
        $this->assertSame($ok, SpellGitSync::validBranch($branch));
    }

    public function testValidateUrlWithoutHostChecks(): void
    {
        $this->assertNull(SpellGitSync::validateUrl('https://github.com/org/repo.git', SpellGitRepository::AUTH_NONE, false));
        $this->assertSame(
            'Do not put credentials in the URL. Use the authentication fields instead.',
            SpellGitSync::validateUrl('https://user:pass@github.com/org/repo.git', SpellGitRepository::AUTH_NONE, false)
        );
        $this->assertSame(
            'SSH key authentication needs an SSH URL (ssh:// or user@host:path).',
            SpellGitSync::validateUrl('https://github.com/org/repo.git', SpellGitRepository::AUTH_SSH_KEY, false)
        );
        $this->assertSame(
            'HTTP authentication needs an https:// or http:// URL.',
            SpellGitSync::validateUrl('git@github.com:org/repo.git', SpellGitRepository::AUTH_HTTP_TOKEN, false)
        );
        $this->assertNotNull(SpellGitSync::validateUrl('-https://evil', SpellGitRepository::AUTH_NONE, false));
        $this->assertNotNull(SpellGitSync::validateUrl("https://x\n.com/y", SpellGitRepository::AUTH_NONE, false));
    }
}
