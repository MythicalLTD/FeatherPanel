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
use App\Plugins\Dependencies\Dependencies;
use App\Plugins\Dependencies\AppDependencies;
use App\Plugins\Dependencies\ComposerDependencies;
use App\Plugins\Dependencies\PhpVersionDependencies;
use App\Plugins\Dependencies\PhpExtensionDependencies;

class DependenciesContractTest extends TestCase
{
    /**
     * @return list<class-string>
     */
    public static function implementations(): array
    {
        return [
            [AppDependencies::class],
            [ComposerDependencies::class],
            [PhpVersionDependencies::class],
            [PhpExtensionDependencies::class],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('implementations')]
    public function testEachResolverImplementsDependencies(string $class): void
    {
        $this->assertTrue(interface_exists(Dependencies::class));
        $this->assertTrue(is_a($class, Dependencies::class, true), $class);
        $this->assertTrue(method_exists($class, 'isInstalled'));
        $ref = new ReflectionMethod($class, 'isInstalled');
        $this->assertTrue($ref->isStatic());
        $this->assertTrue($ref->isPublic());
        $this->assertSame(1, $ref->getNumberOfParameters());
    }
}
