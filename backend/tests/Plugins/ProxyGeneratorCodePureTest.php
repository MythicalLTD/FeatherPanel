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
use App\Plugins\Mixins\Reflection\ProxyGenerator;

class ProxyGeneratorTargetFixture
{
    public function echo(string $v): string
    {
        return $v;
    }

    final public function locked(): void
    {
    }
}

/**
 * Exercises private generateProxyCode without eval / App logger.
 */
class ProxyGeneratorCodePureTest extends TestCase
{
    public function testGeneratedCodeExtendsTargetAndUsesTraits(): void
    {
        $code = $this->generate(true, true);
        $this->assertStringContainsString('extends ProxyGeneratorTargetFixture', $code);
        $this->assertStringContainsString('use MethodInterceptor;', $code);
        $this->assertStringContainsString('use PropertyAccessor;', $code);
        $this->assertStringContainsString('parent::__construct(...$args);', $code);
    }

    public function testGeneratedCodeCanOmitTraits(): void
    {
        $code = $this->generate([], []);
        $this->assertStringNotContainsString('use MethodInterceptor;', $code);
        $this->assertStringNotContainsString('use PropertyAccessor;', $code);
    }

    public function testSpecificMethodOverrideIsEmittedAndFinalSkipped(): void
    {
        $code = $this->generate(['echo', 'locked'], false);
        $this->assertStringContainsString('public function echo(string $v): string', $code);
        $this->assertStringContainsString("ClassPatcher::executeMethod(\$this, 'echo'", $code);
        $this->assertStringNotContainsString('function locked', $code);
    }

    private function generate(mixed $methods, mixed $properties): string
    {
        $ref = new ReflectionMethod(ProxyGenerator::class, 'generateProxyCode');
        $ref->setAccessible(true);

        return (string) $ref->invoke(
            null,
            new ReflectionClass(ProxyGeneratorTargetFixture::class),
            'ProxyGeneratorTargetFixtureProxyTest',
            $methods,
            $properties
        );
    }
}
