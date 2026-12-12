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
use App\Plugins\Mixins\Reflection\ClassPatcher;

class ClassPatcherPureFixture
{
    public string $name = 'original';

    public function greet(string $who): string
    {
        return 'hello ' . $who;
    }
}

/**
 * Pure ClassPatcher paths that do not register patches (those need App logger).
 */
class ClassPatcherPureTest extends TestCase
{
    protected function tearDown(): void
    {
        (new ReflectionProperty(ClassPatcher::class, 'reflectionCache'))->setValue(null, []);
        (new ReflectionProperty(ClassPatcher::class, 'methodPatches'))->setValue(null, []);
        (new ReflectionProperty(ClassPatcher::class, 'propertyOverrides'))->setValue(null, []);
        (new ReflectionProperty(ClassPatcher::class, 'classProxies'))->setValue(null, []);
    }

    public function testGetReflectionClassCachesByName(): void
    {
        $a = ClassPatcher::getReflectionClass(ClassPatcherPureFixture::class);
        $b = ClassPatcher::getReflectionClass(ClassPatcherPureFixture::class);
        $this->assertSame($a, $b);
        $this->assertSame(ClassPatcherPureFixture::class, $a->getName());

        $obj = new ClassPatcherPureFixture();
        $c = ClassPatcher::getReflectionClass($obj);
        $this->assertSame($a, $c);
    }

    public function testGetPropertyValueReadsPublicProperty(): void
    {
        $obj = new ClassPatcherPureFixture();
        $this->assertSame('original', ClassPatcher::getPropertyValue($obj, 'name'));
        $obj->name = 'changed';
        $this->assertSame('changed', ClassPatcher::getPropertyValue($obj, 'name'));
    }

    public function testExecuteMethodWithoutPatchesCallsOriginal(): void
    {
        $obj = new ClassPatcherPureFixture();
        $this->assertSame('hello world', ClassPatcher::executeMethod($obj, 'greet', ['world']));
    }

    public function testGetProxyInstanceFallsBackToOriginalClass(): void
    {
        $instance = ClassPatcher::getProxyInstance(ClassPatcherPureFixture::class);
        $this->assertInstanceOf(ClassPatcherPureFixture::class, $instance);
        $this->assertSame('hello x', $instance->greet('x'));
    }
}
