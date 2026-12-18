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
use App\Plugins\Mixins\Reflection\MethodInterceptor;

class MethodInterceptorParentFixture
{
    public function greet(string $who): string
    {
        return 'hello ' . $who;
    }

    public static function stamp(string $tag): string
    {
        return 'stamp:' . $tag;
    }
}

class MethodInterceptorChildFixture extends MethodInterceptorParentFixture
{
    use MethodInterceptor;
}

class MethodInterceptorPureTest extends TestCase
{
    protected function tearDown(): void
    {
        (new ReflectionProperty(ClassPatcher::class, 'reflectionCache'))->setValue(null, []);
        (new ReflectionProperty(ClassPatcher::class, 'methodPatches'))->setValue(null, []);
        (new ReflectionProperty(ClassPatcher::class, 'propertyOverrides'))->setValue(null, []);
        (new ReflectionProperty(ClassPatcher::class, 'classProxies'))->setValue(null, []);
    }

    public function testCallRoutesThroughClassPatcherToParent(): void
    {
        $child = new MethodInterceptorChildFixture();
        // Invoke __call directly — inherited public methods skip magic otherwise.
        $this->assertSame('hello world', $child->__call('greet', ['world']));
    }

    public function testCallThrowsForUnknownMethod(): void
    {
        $child = new MethodInterceptorChildFixture();
        $this->expectException(BadMethodCallException::class);
        $this->expectExceptionMessage('does not exist');
        $child->__call('missingMethod', []);
    }

    public function testCallStaticDelegatesToParent(): void
    {
        $this->assertSame(
            'stamp:ok',
            MethodInterceptorChildFixture::__callStatic('stamp', ['ok'])
        );
    }

    public function testCallStaticThrowsForUnknownMethod(): void
    {
        $this->expectException(BadMethodCallException::class);
        $this->expectExceptionMessage('Static method');
        MethodInterceptorChildFixture::__callStatic('missingStatic', []);
    }
}
