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
use App\Plugins\Dependencies\ComposerDependencies;

class ComposerDependenciesTest extends TestCase
{
    public function testKnownRuntimePackageIsInstalled(): void
    {
        // Prefer a production package — InstalledVersions may omit require-dev roots.
        $this->assertTrue(ComposerDependencies::isInstalled('guzzlehttp/guzzle'));
        $this->assertTrue(ComposerDependencies::isInstalled('symfony/yaml'));
    }

    public function testUnknownPackageIsNotInstalled(): void
    {
        $this->assertFalse(ComposerDependencies::isInstalled('mythicalsystems/does-not-exist-' . uniqid()));
    }

    public function testImplementsDependenciesContract(): void
    {
        $this->assertTrue(
            is_a(ComposerDependencies::class, \App\Plugins\Dependencies\Dependencies::class, true)
        );
    }
}
