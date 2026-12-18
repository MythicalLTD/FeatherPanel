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

use App\Plugins\ObsoleteAddons;
use PHPUnit\Framework\TestCase;

class ObsoleteAddonsTest extends TestCase
{
    public function testIdentifiersMatchConstantList(): void
    {
        $this->assertSame(ObsoleteAddons::IDENTIFIERS, ObsoleteAddons::identifiers());
        $this->assertNotEmpty(ObsoleteAddons::identifiers());
    }

    public function testKnownObsoleteAddonsAreDetected(): void
    {
        foreach (ObsoleteAddons::IDENTIFIERS as $id) {
            $this->assertTrue(ObsoleteAddons::isObsolete($id), $id);
        }
    }

    public function testActiveLookingNamesAreNotObsolete(): void
    {
        $this->assertFalse(ObsoleteAddons::isObsolete(''));
        $this->assertFalse(ObsoleteAddons::isObsolete('myplugin'));
        $this->assertFalse(ObsoleteAddons::isObsolete('Whitelabel')); // case-sensitive
        $this->assertFalse(ObsoleteAddons::isObsolete('yetanotherbadupdate '));
    }
}
