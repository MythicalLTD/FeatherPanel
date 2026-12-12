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

use PHPUnit\Framework\TestCase;
use App\Plugins\Dependencies\PhpExtensionDependencies;

class PhpExtensionDependenciesTest extends TestCase
{
    public function testCoreExtensionsAreInstalled(): void
    {
        $this->assertTrue(PhpExtensionDependencies::isInstalled('json'));
        $this->assertTrue(PhpExtensionDependencies::isInstalled('standard'));
    }

    public function testMissingExtensionIsNotInstalled(): void
    {
        $this->assertFalse(PhpExtensionDependencies::isInstalled('definitely_not_a_real_ext_' . uniqid()));
    }

    public function testImplementsDependenciesContract(): void
    {
        $this->assertTrue(
            is_a(PhpExtensionDependencies::class, \App\Plugins\Dependencies\Dependencies::class, true)
        );
    }
}
