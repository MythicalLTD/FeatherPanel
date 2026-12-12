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

class SpellGitSyncRedactPureTest extends TestCase
{
    public function testRedactReplacesSecretsAndCredentials(): void
    {
        $text = SpellGitSync::redact(
            'clone failed token=supersecrettoken123 https://user:pass@host/repo key=-----BEGIN RSA PRIVATE KEY-----\nabc\n-----END RSA PRIVATE KEY-----',
            ['supersecrettoken123']
        );
        $this->assertStringContainsString('[redacted]', $text);
        $this->assertStringNotContainsString('supersecrettoken123', $text);
        $this->assertStringNotContainsString('user:pass@', $text);
        $this->assertLessThanOrEqual(1000, mb_strlen($text));
    }

    public function testRedactIgnoresShortSecretLines(): void
    {
        $out = SpellGitSync::redact('keep short', ["ab\ncd"]);
        $this->assertSame('keep short', $out);
    }
}
