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

use App\App;
use PHPUnit\Framework\TestCase;
use App\Plugins\Mixins\Reflection\ClassPatcher;
use App\Plugins\Mixins\Reflection\PropertyAccessor;

class PropertyAccessorFixture
{
    use PropertyAccessor;

    /** @var string Accessible only via magic + ClassPatcher */
    private string $label = 'base';
}

class PropertyAccessorPureTest extends TestCase
{
    protected function setUp(): void
    {
        if (!defined('APP_DEBUG')) {
            define('APP_DEBUG', false);
        }
        // overrideProperty logs through App.
        App::getInstance(false, true, true);
    }

    protected function tearDown(): void
    {
        (new ReflectionProperty(ClassPatcher::class, 'reflectionCache'))->setValue(null, []);
        (new ReflectionProperty(ClassPatcher::class, 'methodPatches'))->setValue(null, []);
        (new ReflectionProperty(ClassPatcher::class, 'propertyOverrides'))->setValue(null, []);
        (new ReflectionProperty(ClassPatcher::class, 'classProxies'))->setValue(null, []);
    }

    public function testGetReadsUnderlyingProperty(): void
    {
        $obj = new PropertyAccessorFixture();
        $this->assertSame('base', $obj->label);
    }

    public function testSetRegistersOverrideAndGetSeesIt(): void
    {
        $obj = new PropertyAccessorFixture();
        $obj->label = 'patched';
        $this->assertSame('patched', $obj->label);
        $this->assertSame('patched', ClassPatcher::getPropertyValue($obj, 'label'));
    }

    public function testIssetTrueForExistingAndFalseForMissing(): void
    {
        $obj = new PropertyAccessorFixture();
        $this->assertTrue(isset($obj->label));
        $this->assertFalse(isset($obj->missing_prop));
    }
}
