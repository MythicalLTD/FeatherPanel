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
use App\Services\Spells\SpellGitImporter;

/**
 * Import mode constants (no DB/git import path).
 */
class SpellGitImporterModeConstantsPureTest extends TestCase
{
    public function testModeConstantsAreDistinct(): void
    {
        $this->assertSame('auto', SpellGitImporter::MODE_AUTO);
        $this->assertSame('create', SpellGitImporter::MODE_CREATE);
        $this->assertNotSame(SpellGitImporter::MODE_AUTO, SpellGitImporter::MODE_CREATE);
    }
}
