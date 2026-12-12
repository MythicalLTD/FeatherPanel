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

use App\Plugins\PluginEvents;
use PHPUnit\Framework\TestCase;

/**
 * Pure inferPlugin attribution for App\Addons\{id}\… listener callables.
 */
class PluginEventsInferPluginTest extends TestCase
{
    public function testClosureYieldsNull(): void
    {
        $this->assertNull($this->infer(static function (): void {
        }));
    }

    public function testArrayCallableFromAddonNamespace(): void
    {
        if (!class_exists('App\\Addons\\coolplug\\Listeners\\Boot', false)) {
            eval(<<<'PHP'
namespace App\Addons\coolplug\Listeners;
class Boot
{
    public static function handle(): void
    {
    }
}
PHP);
        }
        $listener = ['App\\Addons\\coolplug\\Listeners\\Boot', 'handle'];
        $this->assertSame('coolplug', $this->infer($listener));
    }

    public function testNonAddonClassYieldsNull(): void
    {
        $listener = [self::class, 'noop'];
        $this->assertNull($this->infer($listener));
    }

    public function testInvokableAddonObject(): void
    {
        if (!class_exists('App\\Addons\\invokplug\\Hook', false)) {
            eval('namespace App\\Addons\\invokplug; class Hook { public function __invoke(): void {} }');
        }
        $obj = new \App\Addons\invokplug\Hook();
        $this->assertSame('invokplug', $this->infer($obj));
    }

    public static function noop(): void
    {
    }

    private function infer(callable $listener): ?string
    {
        $ref = new ReflectionMethod(PluginEvents::class, 'inferPlugin');

        return $ref->invoke(null, $listener);
    }
}
