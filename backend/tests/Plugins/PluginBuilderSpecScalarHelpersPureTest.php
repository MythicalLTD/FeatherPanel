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

use ReflectionMethod;
use PHPUnit\Framework\TestCase;
use App\Plugins\Builder\PluginBuilderSpec;

/**
 * Private scalar/list normalizers used while cleaning builder specs.
 */
class PluginBuilderSpecScalarHelpersPureTest extends TestCase
{
    public function testSlugIdentifierSanitizesAndPrefixesDigits(): void
    {
        $m = new ReflectionMethod(PluginBuilderSpec::class, 'slugIdentifier');
        $this->assertSame('hello_world', $m->invoke(null, 'Hello World!'));
        $this->assertSame('p123abc', $m->invoke(null, '123abc'));
        $this->assertSame('', $m->invoke(null, '***'));
        $this->assertSame('', $m->invoke(null, ['nope']));
    }

    public function testOneOfNumOrNullAndScalarString(): void
    {
        $oneOf = new ReflectionMethod(PluginBuilderSpec::class, 'oneOf');
        $this->assertSame('a', $oneOf->invoke(null, 'a', ['a', 'b'], 'x'));
        $this->assertSame('x', $oneOf->invoke(null, 'c', ['a', 'b'], 'x'));
        $this->assertSame('x', $oneOf->invoke(null, 1, ['a', 'b'], 'x'));

        $num = new ReflectionMethod(PluginBuilderSpec::class, 'numOrNull');
        $this->assertNull($num->invoke(null, null));
        $this->assertNull($num->invoke(null, ''));
        $this->assertNull($num->invoke(null, 'nope'));
        $this->assertSame(3, $num->invoke(null, '3'));
        $this->assertSame(1.5, $num->invoke(null, '1.5'));

        $scalar = new ReflectionMethod(PluginBuilderSpec::class, 'scalarString');
        $this->assertSame('true', $scalar->invoke(null, true));
        $this->assertSame('false', $scalar->invoke(null, false));
        $this->assertSame('hi', $scalar->invoke(null, ' hi '));
        $this->assertSame('', $scalar->invoke(null, ['x']));
    }

    public function testStrListDedupesAndCaps(): void
    {
        $m = new ReflectionMethod(PluginBuilderSpec::class, 'strList');
        $this->assertSame([], $m->invoke(null, 'nope', 5));
        $this->assertSame(['a', 'b'], $m->invoke(null, ['a', 'a', ' b ', '', ['x']], 5));
        $this->assertSame(['a', 'b'], $m->invoke(null, ['a', 'b', 'c', 'd'], 2));
    }

    public function testJsonStringEncodesArraysAndTruncates(): void
    {
        $m = new ReflectionMethod(PluginBuilderSpec::class, 'jsonString');
        $this->assertSame('{"a":1}', $m->invoke(null, ['a' => 1]));
        $this->assertSame('hi', $m->invoke(null, ' hi ', 64));
        $this->assertSame('ab', $m->invoke(null, 'abcd', 2));
        $this->assertSame('', $m->invoke(null, new \stdClass()));
    }
}
