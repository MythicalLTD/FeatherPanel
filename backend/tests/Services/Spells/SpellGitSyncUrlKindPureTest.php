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

use App\Services\Spells\SpellGitSync;
use PHPUnit\Framework\TestCase;

class SpellGitSyncUrlKindPureTest extends TestCase
{
    public function testUrlKindDetectsHttpSshAndLocal(): void
    {
        $this->assertSame('http', SpellGitSync::urlKind('https://github.com/org/repo.git'));
        $this->assertSame('http', SpellGitSync::urlKind('http://example.com/r.git'));
        $this->assertSame('ssh', SpellGitSync::urlKind('ssh://git@github.com/org/repo.git'));
        $this->assertSame('ssh', SpellGitSync::urlKind('git@github.com:org/repo.git'));
        $this->assertSame('local', SpellGitSync::urlKind('file:///tmp/repo'));
        $this->assertSame('local', SpellGitSync::urlKind('/var/git/repo'));
        $this->assertNull(SpellGitSync::urlKind('ftp://example.com/repo'));
        $this->assertNull(SpellGitSync::urlKind('not a url'));
    }

    public function testSshHostExtraction(): void
    {
        $this->assertSame('github.com', SpellGitSync::sshHost('ssh://git@github.com/org/repo.git'));
        $this->assertSame('github.com', SpellGitSync::sshHost('git@github.com:org/repo.git'));
        $this->assertNull(SpellGitSync::sshHost('https://github.com/org/repo.git'));
        $this->assertNull(SpellGitSync::sshHost('not-ssh'));
    }

    public function testValidBranchRules(): void
    {
        $this->assertTrue(SpellGitSync::validBranch('main'));
        $this->assertTrue(SpellGitSync::validBranch('feature/foo-1'));
        $this->assertFalse(SpellGitSync::validBranch(''));
        $this->assertFalse(SpellGitSync::validBranch('-bad'));
        $this->assertFalse(SpellGitSync::validBranch('/bad'));
        $this->assertFalse(SpellGitSync::validBranch('bad/'));
        $this->assertFalse(SpellGitSync::validBranch('bad..name'));
        $this->assertFalse(SpellGitSync::validBranch('bad//name'));
        $this->assertFalse(SpellGitSync::validBranch('name.lock'));
    }
}
