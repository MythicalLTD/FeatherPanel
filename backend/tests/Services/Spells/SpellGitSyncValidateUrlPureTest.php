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

use App\Chat\SpellGitRepository;
use App\Services\Spells\SpellGitSync;
use PHPUnit\Framework\TestCase;

class SpellGitSyncValidateUrlPureTest extends TestCase
{
    public function testValidateUrlRejectsMalformedAndCredentialInUrl(): void
    {
        $this->assertNotNull(SpellGitSync::validateUrl('', SpellGitRepository::AUTH_NONE, false));
        $this->assertNotNull(SpellGitSync::validateUrl('-https://evil', SpellGitRepository::AUTH_NONE, false));
        $this->assertNotNull(SpellGitSync::validateUrl("https://x.com/r\ngit", SpellGitRepository::AUTH_NONE, false));
        $this->assertNotNull(SpellGitSync::validateUrl('https://user:pass@github.com/a/b.git', SpellGitRepository::AUTH_HTTP_TOKEN, false));
    }

    public function testValidateUrlAuthTypeMismatch(): void
    {
        $this->assertNotNull(SpellGitSync::validateUrl(
            'https://github.com/a/b.git',
            SpellGitRepository::AUTH_SSH_KEY,
            false
        ));
        $this->assertNotNull(SpellGitSync::validateUrl(
            'git@github.com:a/b.git',
            SpellGitRepository::AUTH_HTTP_TOKEN,
            false
        ));
    }

    public function testValidateUrlAcceptsHttpsWithoutHostCheck(): void
    {
        $this->assertNull(SpellGitSync::validateUrl(
            'https://github.com/org/repo.git',
            SpellGitRepository::AUTH_NONE,
            false
        ));
        $this->assertNull(SpellGitSync::validateUrl(
            'git@github.com:org/repo.git',
            SpellGitRepository::AUTH_SSH_KEY,
            false
        ));
    }
}
