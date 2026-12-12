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
use App\Plugins\Dependencies\PhpVersionDependencies;

class PhpVersionDependenciesTest extends TestCase
{
    public function testCurrentPhpVersionIsInstalled(): void
    {
        $this->assertTrue(PhpVersionDependencies::isInstalled(PHP_VERSION));
        $this->assertTrue(PhpVersionDependencies::isInstalled('7.0.0'));
    }

    public function testFuturePhpVersionIsNotInstalled(): void
    {
        $this->assertFalse(PhpVersionDependencies::isInstalled('99.0.0'));
    }

    public function testImplementsDependenciesContract(): void
    {
        $this->assertTrue(
            is_a(PhpVersionDependencies::class, \App\Plugins\Dependencies\Dependencies::class, true)
        );
    }
}
