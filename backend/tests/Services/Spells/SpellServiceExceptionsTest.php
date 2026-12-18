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
use App\Services\Spells\EggImportException;
use App\Services\Spells\SpellGitSyncException;
use App\Services\Spells\SpellVersionException;

class SpellServiceExceptionsTest extends TestCase
{
    public function testEggImportExceptionDefaultsAndCustomCode(): void
    {
        $prev = new \RuntimeException('io');
        $default = new EggImportException('bad egg');
        $custom = new EggImportException('url failed', 'EGG_FETCH_FAILED', $prev);

        $this->assertInstanceOf(\InvalidArgumentException::class, $default);
        $this->assertSame('INVALID_EGG', $default->getErrorCode());
        $this->assertSame(0, $default->getCode());
        $this->assertSame('EGG_FETCH_FAILED', $custom->getErrorCode());
        $this->assertSame($prev, $custom->getPrevious());
    }

    public function testSpellGitSyncExceptionDefaultsAndStatus(): void
    {
        $prev = new \RuntimeException('git');
        $default = new SpellGitSyncException('sync failed');
        $custom = new SpellGitSyncException('conflict', 'SPELL_GIT_CONFLICT', 409, $prev);

        $this->assertInstanceOf(\RuntimeException::class, $default);
        $this->assertSame('SPELL_GIT_SYNC_FAILED', $default->getErrorCode());
        $this->assertSame(400, $default->getStatus());
        $this->assertSame('SPELL_GIT_CONFLICT', $custom->getErrorCode());
        $this->assertSame(409, $custom->getStatus());
        $this->assertSame($prev, $custom->getPrevious());
    }

    public function testSpellVersionExceptionDefaultsAndStatus(): void
    {
        $prev = new \InvalidArgumentException('diff');
        $default = new SpellVersionException('cannot apply');
        $custom = new SpellVersionException('not found', 'SPELL_REVISION_MISSING', 404, $prev);

        $this->assertInstanceOf(\RuntimeException::class, $default);
        $this->assertSame('SPELL_VERSION_ERROR', $default->getErrorCode());
        $this->assertSame(400, $default->getStatus());
        $this->assertSame('SPELL_REVISION_MISSING', $custom->getErrorCode());
        $this->assertSame(404, $custom->getStatus());
        $this->assertSame($prev, $custom->getPrevious());
    }
}
